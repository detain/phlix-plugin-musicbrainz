<?php

/**
 * MusicBrainz API client.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugin\MusicBrainz;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * MusicBrainz API client for searching artists, releases, and recordings.
 *
 * Implements the MusicBrainz API v2 with rate limiting (1 req/s), user
 * agent configuration, and JSON response handling.
 *
 * SV-4.5: Static per-host concurrency limiting via Swoole Channel semaphore.
 * When running in a Workerman/Swoole coroutine context, concurrent requests
 * to each service host are bounded to prevent overwhelming the server — the
 * limiter map is keyed by the dialled host [S-mb-009], so a cover-art walk
 * never parks the API's exchanges behind CAA/archive.org permits. Falls back
 * to per-instance rate limiting in non-coroutine contexts (CLI, testing).
 *
 * Multi-process law (M-MUSICBRAINZ-10, enforced by S-mb-002): MusicBrainz's
 * ~1 req/s etiquette is per IP, and a resident server runs several worker
 * processes. The shipped plugin therefore wires every API with a
 * {@see SharedRateLedger} — one flock-guarded state file per machine
 * through which every process reserves its pacing slots and honours one
 * rate-limit park window. The slot ledger is keyed by host [S-mb-009 /
 * musicbrainz-009]: musicbrainz.org, coverartarchive.org and archive.org
 * each bill their own bucket, so a multi-hop artwork walk spends the
 * budget of the host it is dialling instead of the API's, and interleaved
 * legs never starve each other. (The park window a 429 opens stays
 * host-wide on purpose: the throttle is a signal against the client's IP,
 * so it holds every further dial whatever host it names.) With N workers
 * contending, the shared per-host token bucket caps the AGGREGATE to the
 * configured rate (each awarded slot of one host lands one delay after
 * the previous one across all processes), and a 429/503 backoff learned
 * by one worker is observed by the rest — the window and the escalation
 * level live in the file, not in one process.
 * The settings layer additionally bounds the API pacing delay between
 * MusicBrainzSettings::MIN_RATE_LIMIT_DELAY_MS (1000 ms — a misconfigured
 * `rate_limit_delay` cannot burst through the client's own layer) and
 * MAX_RATE_LIMIT_DELAY_MS (60000 ms, M-MUSICBRAINZ-39 — the same typo
 * cannot park the pipeline forever). A directly constructed client without
 * a ledger (CLI, tests) keeps the honest per-process pacing the statics
 * below implement, and when the shared file is unreachable every client
 * degrades to that per-process path rather than failing the leg.
 *
 * @package Phlix\Plugin\MusicBrainz
 */
final class MusicBrainzApi
{
    private const BASE_URL = 'https://musicbrainz.org/ws/2';
    private const COVER_ART_ARCHIVE_URL = 'https://coverartarchive.org';

    /** Hard cap for one cover-art response body (M-MUSICBRAINZ-29): 10 MiB. */
    private const MAX_IMAGE_RESPONSE_BYTES = 10 * 1024 * 1024;

    /**
     * Hard cap for one JSON response body — every lookup, search and
     * Cover-Art-Archive listing that flows through requestCached() (MBS-3):
     * 16 MiB. The image leg was byte-budgeted (M-MUSICBRAINZ-29) while the
     * JSON leg buffered and json_decode()d whatever arrived, so a hostile or
     * misbehaving endpoint could balloon a resident worker by sending one
     * enormous body. The budget is deliberately generous — the largest
     * legitimate replies (a many-disc release with `inc=recordings`) are a
     * few MiB — so it only ever trips on pathological responses, and it
     * rides the same transport `maxResponseBytes` fence the image law uses.
     */
    private const MAX_JSON_RESPONSE_BYTES = 16 * 1024 * 1024;

    /**
     * [phlix-musicbrainz-036] Explicit nesting bound on inbound JSON. The
     * default json_decode depth is 512; no real MusicBrainz ws/2 or Cover
     * Art Archive payload nests anywhere near 64 levels, so an explicit
     * bound turns a deeply-nested junk document into a decode refusal
     * (null, caught by the existing invalid-JSON paths) instead of letting
     * the parser walk thousands of frames and hand back an unbounded tree.
     * Measured on this parser, PHP admits documents whose open-frame count
     * is strictly below max_depth, so 64 bounds acceptance at 63 frames —
     * still orders of magnitude above any real payload shape.
     */
    private const JSON_MAX_DEPTH = 64;

    /**
     * [musicbrainz-026] Hard cap on the number of entity rows one decoded
     * list may carry (FUZZ-001/PERF-006): the 16 MiB JSON budget still
     * admits ~10^5 tiny rows and every downstream leg walks the whole list,
     * so the parsed list is bounded at the decode boundary. 1000 is orders
     * of magnitude above any legitimate ws/2 reply (the API itself refuses
     * limit > 100); rows beyond the cap are dropped, and the dropped tail
     * is counted and logged.
     */
    private const MAX_DECODE_ROWS = 1000;

    /**
     * Maximum Location hops fetchImage() will walk for one cover image.
     * Matches the transport's previous auto-follow budget (3) so legit CAA
     * chains keep working while a cycling/unbounded chain is refused at a
     * bound — every hop inside the walk is trust-gated. The live 2026-11-22
     * shape the bound must survive is coverartarchive.org/release/<mbid>/…
     * answering 307 with Location archive.org/download/mbid-<mbid>/… —
     * archive.org is trusted only path-bound to the requested release
     * (phlix-musicbrainz-002), so the second hop passes the same gate.
     */
    private const MAX_IMAGE_REDIRECT_HOPS = 3;

    /**
     * Canonical MusicBrainz entity ID shape (M-MUSICBRAINZ-11): an MBID is
     * always a UUID, so anything else must NEVER be interpolated into a
     * request path — slashes, query marks or fragments in a "supposed" id
     * rewrite the URL we dial. The format gate is the boundary law. The
     * grammar is declared once on the transport (HttpClient::MBID_PATTERN,
     * S-mb-021: the fence needs it to read a release binding) and aliased
     * here, so the API path gate and the transport binding gate can never
     * drift apart on what counts as an MBID.
     */
    public const MBID_PATTERN = HttpClient::MBID_PATTERN;

    /**
     * @var int Maximum concurrent requests per host (bounded limiter).
     *      [S-mb-009] The limiter map is keyed by the dialled host, so
     *      this cap is genuinely per host: a cover-art walk through
     *      coverartarchive.org and archive.org holds permits from those
     *      hosts' channels and never consumes musicbrainz.org's.
     */
    private const MAX_CONCURRENT_PER_HOST = 2;

    /** @var int Cap on exponential backoff escalation (delay * 2^6 = 64x) */
    private const MAX_BACKOFF_LEVEL = 6;

    /** @var int Never park a caller longer than this on a rate-limit signal */
    private const MAX_BACKOFF_MS = 60000;

    /** @var int Conditional-GET (ETag) memo capacity, FIFO-evicted */
    private const ETAG_CACHE_SIZE = 256;

    /**
     * Byte ceiling for one memoized ETag body (M-MUSICBRAINZ-33):
     * the count bound alone let 256 search replies of hundreds of KB each
     * pin tens of MB into a resident worker. A revalidation miss costs one
     * extra exchange; a retained multi-hundred-KB string costs resident
     * memory for the life of the entry — so oversized bodies are served
     * without being stored.
     */
    private const ETAG_MEMO_MAX_BODY_BYTES = 256 * 1024;

    /**
     * Aggregate byte ceiling for the whole ETag memo (MBS-6): the per-body
     * cap times the 256-entry count bound still allowed ~64 MiB of resident
     * bodies. The sum of every byte the memo retains is tracked and
     * FIFO-evicted against this ceiling (a 256 KiB body still fits; 16 of
     * them fill it). musicbrainz-010: the billed sum is bodies AND the
     * header names/values stored alongside them — an entry keeps the whole
     * header array so a 304 can replay the original reply, and those
     * strings sit in the resident worker for the entry's life. Counting
     * bodies alone made this ceiling a body-only fiction a chatty endpoint
     * could exceed by any margin it liked.
     */
    private const ETAG_MEMO_MAX_TOTAL_BYTES = 4 * 1024 * 1024;

    /** @var int Negative (404) memo capacity, FIFO-evicted */
    private const NEGATIVE_CACHE_SIZE = 512;

    /** @var int How long a 404 stays "known absent" (ms) */
    private const NEGATIVE_TTL_MS = 3600000;

    /** @var int Cover-art memo capacity — values are large images */
    private const COVER_MEMO_SIZE = 4;

    /**
     * Byte ceiling for one retained cover rendition (base64 characters,
     * M-MUSICBRAINZ-34): four entries of unbounded originals were a ~53 MB
     * worst case. Renditions above this are served but re-resolved on
     * demand — count AND bytes now bound the memo (4 × 4 MiB worst case).
     */
    private const COVER_MEMO_MAX_ENTRY_BYTES = 4 * 1024 * 1024;

    /**
     * How long a null cover resolution (no art, or the M-MUSICBRAINZ-04
     * failure collapse) stays memoized (M-MUSICBRAINZ-34): the neighbouring
     * 404 memo is TTL-bounded and this one must not be the unbounded
     * sibling — one transient Cover-Art-Archive blip used to fossilize as
     * no-art for the life of the worker. Re-probe cadence matches
     * NEGATIVE_TTL_MS.
     */
    private const COVER_MEMO_NULL_TTL_MS = self::NEGATIVE_TTL_MS;

    /**
     * phlix-musicbrainz-005 [S-musicbrainz-10]: bounded MBID→result memo.
     *
     * The ETag memo makes a rescan header-cheap but never PACING-cheap —
     * requestCached still reserves a 1 req/s slot for every conditional GET,
     * so a metadata rescan re-walked the whole search→release→artist chain
     * and re-paid each slot. This layer sits ABOVE requestCached and answers
     * the keyed entity lookups (getArtist/getRelease/getRecording) and the
     * cover-art listing outright within a bounded window. Successful verdicts
     * ONLY: a null collapse is miss-or-failure (M-MUSICBRAINZ-04) and must
     * never fossilize into a verdict — genuine absences stay owned by the
     * TTL-bounded negative memo at the request layer. Bounds mirror the ETag
     * law's style (count FIFO + per-entry + aggregate byte ceilings); the
     * staleness window matches the negative memo's re-probe cadence, which
     * is the estate's accepted age for "this entity is stable".
     *
     * Scope law (musicbrainz-044): the SEARCH legs (searchArtists/
     * searchReleases/searchRecordings) deliberately BYPASS this memo. An
     * entity lookup is keyed by an immutable MBID, so its verdict is stable
     * for the window; a search verdict is keyed by (endpoint, query, limit)
     * over a corpus MusicBrainz grows hourly, so a retained list fossilizes
     * the ranking — a new release or a corrected alias stays invisible to
     * that query for the full TTL, and the enrichment chain picks its best
     * match from exactly that ordering. The accepted cost is the repeated
     * scan: an identical query inside the window re-dials and re-pays its
     * pacing slot, softened only by the layers below (the ETag memo turns
     * the re-dial into a header-only 304 and the negative memo already
     * short-circuits a 404). Pinned by
     * MusicBrainzApiTest::testSearchLegsDeliberatelyBypassTheResultMemo.
     */
    private const RESULT_MEMO_SIZE = 256;

    /** @var int Byte ceiling for one retained entity verdict (serialize form) */
    private const RESULT_MEMO_MAX_ENTRY_BYTES = 256 * 1024;

    /** @var int Aggregate byte ceiling for the whole result memo */
    private const RESULT_MEMO_MAX_TOTAL_BYTES = 4 * 1024 * 1024;

    /** @var int How long a retained verdict stays fresh (ms) */
    private const RESULT_MEMO_TTL_MS = self::NEGATIVE_TTL_MS;

    private HttpClientInterface $httpClient;
    private string $userAgent;
    private int $rateLimitDelay;
    private LoggerInterface $logger;

    /** @var callable(int):void Test seam for the pacing/backoff sleep */
    private $sleeper;

    /** @var callable():int Test seam for the monotonic decision clock (S-musicbrainz-19) */
    private $clock;

    /**
     * S-mb-002: cross-process pacing ledger (shared token bucket + shared
     * backoff window through one flock-guarded file). Null means pure
     * per-process pacing — the honest fallback shape a directly constructed
     * client keeps, and what every client degrades to when the shared file
     * is unreachable.
     */
    private ?SharedRateLedger $rateLedger;

    /**
     * phlix-musicbrainz-003: true when no test seam replaced the sleeper,
     * i.e. the production sleeper would raw-usleep a multi-second park
     * outside a coroutine and freeze the whole worker. The refuse guard in
     * applyRateLimiting() binds on this so seam-driven pins (which own their
     * sleeper and harm no wall clock) keep observing parks.
     */
    private bool $usesBlockingDefaultSleeper;

    /**
     * Process-wide monotonic millisecond stamp of the next pacing slot to
     * award, keyed by dialled host (MBS-1, per-host law [S-mb-009 /
     * musicbrainz-009]: the map's keys are the lowercase hosts actually
     * dialed, so a CAA/archive.org leg never bills — or waits on —
     * musicbrainz.org's bucket). Reserved atomically before any sleep
     * yields.
     *
     * @var array<string, int>
     */
    private static array $nextSlotHrMsByHost = [];

    /**
     * Process-wide rate-limit backoff (M-MUSICBRAINZ-08): shared across
     * instances because a 429/503 is issued against the process's IP, not
     * against one client object.
     */
    private static int $backoffLevel = 0;
    private static ?int $backoffUntilHrMs = null;

    /**
     * Process-wide Conditional-GET memo: cache key => ['etag','body','headers']
     * (M-MUSICBRAINZ-09). MusicBrainz answers stable lookups with identical
     * ETags; revalidation turns them into header-only 304s.
     *
     * @var array<string, array{etag: string, body: string, headers: array<string, string>}>
     */
    private static array $etagStore = [];

    /**
     * @var int Sum of retained bytes currently held in $etagStore: every
     *          stored body plus every stored header name and value
     *          (MBS-6, musicbrainz-010)
     */
    private static int $etagStoreBytes = 0;

    /**
     * Process-wide negative memo (404 => "known absent"): cache key => expiry
     * in monotonic ms. A 404 for a given MBID is stable; without this, a
     * missing release behind a search hit was re-fetched on every drain tick.
     *
     * @var array<string, int>
     */
    private static array $negativeCache = [];

    /**
     * Small cover-art memo: release MBID => shaped entry (art base64 or
     * null, plus the expiry of a null verdict). Base64 art is bulky, so the
     * capacity is deliberately tiny (FIFO) and entries past the byte
     * ceiling are never retained (M-MUSICBRAINZ-34).
     *
     * @var array<string, array{art: string|null, expiresAtHrMs: int|null}>
     */
    private static array $coverMemo = [];

    /**
     * Process-wide MBID→result memo (phlix-musicbrainz-005): lookup key
     * (kind|mbid|vocabulary) => verdict entry. 'bytes' is the retained
     * serialized size so the aggregate sum stays exact; 'expiresAtHrMs' is
     * always set — this memo re-arms against its TTL, it never pins a
     * verdict for the life of the worker.
     *
     * @var array<string, array{value: array<array-key, mixed>, bytes: int, expiresAtHrMs: int}>
     */
    private static array $resultMemo = [];

    /** @var int Sum of entry bytes currently held in $resultMemo */
    private static int $resultMemoBytes = 0;

    /**
     * Static per-host request limiters using Swoole Channel semaphores,
     * one channel per dialled host [S-mb-009 / musicbrainz-009]. Prevents
     * overwhelming each service with concurrent requests, and keeps a
     * cover-art walk's permits off the API's budget. Uses static to share
     * across all instances in the process.
     *
     * @var array<string, \Swoole\Coroutine\Channel>
     */
    private static array $limiterChannels = [];

    /**
     * @param string $userAgent Public boundary (M-MUSICBRAINZ-037): raw values
     *                          run the settings law (header-safe, codepoint
     *                          cap, refuse-whole-to-default) through
     *                          MusicBrainzSettings::parseUserAgent — a direct
     *                          call can no longer ship Cc bytes into the
     *                          transport headers any more than persisted
     *                          config could.
     * @param int    $rateLimitDelay Positive values are bounded by the same
     *                          [MIN_RATE_LIMIT_DELAY_MS, MAX_RATE_LIMIT_DELAY_MS]
     *                          settings law; 0 or negative is the caller's
     *                          explicit pacing-disable seam (never an
     *                          admin-reachable value — fromArray maps junk
     *                          and zero to the documented 1100 default).
     */
    public function __construct(
        ?HttpClientInterface $httpClient = null,
        string $userAgent = MusicBrainzSettings::DEFAULT_USER_AGENT,
        int $rateLimitDelay = 1100,
        ?LoggerInterface $logger = null,
        ?callable $sleeper = null,
        ?callable $clock = null,
        ?SharedRateLedger $rateLedger = null
    ) {
        $this->httpClient = $httpClient ?? new HttpClient();
        $this->userAgent = MusicBrainzSettings::parseUserAgent($userAgent);
        $this->rateLimitDelay = MusicBrainzSettings::parseRateLimitDelay($rateLimitDelay, 0);
        $this->logger = $logger ?? new NullLogger();
        // S-mb-002: an explicit ledger is a test seam (two actors, one
        // shared file); production wiring passes the machine-wide default
        // from MusicBrainzPlugin::buildApi(). A directly constructed client
        // keeps pure per-process pacing.
        $this->rateLedger = $rateLedger;
        // Seam used only by tests that must observe a backoff park without
        // burning wall-clock seconds; production always sleeps for real.
        $this->usesBlockingDefaultSleeper = $sleeper === null;
        $this->sleeper = $sleeper ?? static function (int $ms): void {
            if (self::inCoroutineContext()) {
                \Swoole\Coroutine::sleep((float)$ms / 1000);
            } else {
                usleep($ms * 1000);
            }
        };
        // S-musicbrainz-19: the monotonic decision clock joins the sleeper
        // seam so pacing/backoff/TTL pins drive time through the public
        // constructor instead of private-property surgery. Production
        // default is the same hrtime() stamp as before — behavior identical.
        $this->clock = $clock ?? static fn (): int => (int)(hrtime(true) / 1000000);
        // Deliberately NOT calling initLimiterChannel() here: constructing
        // (and pre-filling) a Swoole\Coroutine\Channel is a coroutine-only
        // operation. Instantiating this class outside a coroutine (plain
        // PHPUnit/CLI runs) must not fatal, so channel setup is deferred
        // until the first actual acquireLimiterSlot() call, and only then
        // if we're really inside a coroutine. See inCoroutineContext().
    }

    /**
     * Name of the machine-wide shared pacing file the default ledger uses
     * (S-mb-002): the one state every worker process on this machine
     * contends for. Lives in the system temp dir because the constraint it
     * guards (MusicBrainz's per-IP etiquette) is exactly machine-scoped.
     */
    public const SHARED_STATE_FILENAME = 'phlix-musicbrainz-rate.json';

    /**
     * Environment override for the default ledger's state path
     * (S-mb-002 r1). The path is resolved from the venue, not baked into a
     * hard-coded temp-dir constant, so a test run (or any embedder that
     * must not touch the machine-wide file) points the whole process at
     * scratch through the environment. Unset — the production posture —
     * and the temp-dir default below stands.
     */
    public const RATE_STATE_PATH_ENV = 'PHLIX_MUSICBRAINZ_RATE_STATE';

    /**
     * Path the {@see self::defaultRateLedger()} resolves to, or null to
     * re-resolve it from the venue (see {@see self::resolveDefaultRateStatePath()}).
     * Process-wide so an embedder can point the whole fleet at one file;
     * production wiring never calls this setter.
     */
    private static ?string $defaultLedgerPath = null;

    /**
     * Resolve the machine-wide default ledger: the first call (in any
     * process) stamps the venue-resolved path, and every later default
     * client shares that one file.
     */
    public static function defaultRateLedger(): SharedRateLedger
    {
        if (self::$defaultLedgerPath === null) {
            self::$defaultLedgerPath = self::resolveDefaultRateStatePath();
        }

        return new SharedRateLedger(self::$defaultLedgerPath);
    }

    /**
     * Where the default ledger's state lives: the
     * {@see self::RATE_STATE_PATH_ENV} override when the venue sets one,
     * otherwise the machine-wide temp-dir file. Read on every resolution
     * (and {@see self::clearProcessState()} drops the memo), so a test run
     * that installs a scratch path is never writing the file the resident
     * fleet is pacing against — the machine-wide state is only ever touched
     * by processes that actually serve MusicBrainz.
     */
    private static function resolveDefaultRateStatePath(): string
    {
        $override = getenv(self::RATE_STATE_PATH_ENV);
        if (is_string($override) && $override !== '') {
            return $override;
        }

        return rtrim(sys_get_temp_dir(), '/') . '/' . self::SHARED_STATE_FILENAME;
    }

    /**
     * Pin the default ledger path for this process (test/embedder seam).
     * Null drops the pin so the next resolution re-reads the venue — the
     * {@see self::RATE_STATE_PATH_ENV} override, else the machine-wide
     * temp-dir file (a client built WITHOUT any ledger is how a process
     * opts out of cross-process pacing, not a null path here).
     *
     * @internal — no production consumer may bind on it.
     */
    public static function setDefaultRateLedgerPathForTesting(?string $path): void
    {
        self::$defaultLedgerPath = $path;
    }

    /**
     * Replace this client's pacing ledger after construction (test seam,
     * S-mb-002). Null degrades the client back to per-process pacing.
     *
     * @internal — no production consumer may bind on it; the plugin's own
     *           suite uses it to point two actors at one scratch file.
     */
    public function setRateLedgerForTesting(?SharedRateLedger $ledger): void
    {
        $this->rateLedger = $ledger;
    }

    /**
     * Reset all process-wide pacing/cache state.
     *
     * The backoff window, ETag memo, negative memo, cover memo and result
     * memo are static on purpose (per-IP signal, per-process budget —
     * matching how a resident worker shares one MusicBrainz identity across
     * plugin instances). Tests
     * — and any embedder needing a clean slate after a config change — call
     * this to drop inherited state. The cross-process ledger's state is
     * machine-wide and survives this call on purpose: clearing it here
     * would let one test process rewind the pacing every other worker is
     * honouring; tests drop the file itself via {@see SharedRateLedger::clear()}.
     */
    public static function clearProcessState(): void
    {
        self::$backoffLevel = 0;
        self::$backoffUntilHrMs = null;
        self::$nextSlotHrMsByHost = [];
        self::$etagStore = [];
        self::$etagStoreBytes = 0;
        self::$negativeCache = [];
        self::$coverMemo = [];
        self::$resultMemo = [];
        self::$resultMemoBytes = 0;
        self::$defaultLedgerPath = null;
    }

    /**
     * Read-only snapshot of the process-wide memo/pacing/backoff state for
     * tests (S-musicbrainz-19). @internal — no production consumer may bind
     * on it; every key mirrors a private static exactly as stored.
     *
     * @return array{
     *     negativeCache: array<string, int>,
     *     coverMemo: array<string, array{art: string|null, expiresAtHrMs: int|null}>,
     *     etagStore: array<string, array{etag: string, body: string, headers: array<string, string>}>,
     *     etagStoreBytes: int,
     *     resultMemo: array<string, array{value: array<array-key, mixed>, bytes: int, expiresAtHrMs: int}>,
     *     resultMemoBytes: int,
     *     nextSlotHrMsByHost: array<string, int>,
     *     backoffUntilHrMs: int|null,
     *     backoffLevel: int,
     *     limiterFreeTokensByHost: array<string, int>,
     *     sharedLedgerPath: string|null
     * }
     */
    public static function processStateForTesting(): array
    {
        // [S-mb-009] Pacing/limiter state is keyed by dialled host, so the
        // snapshot exposes both maps per host — a pin that wants the
        // musicbrainz.org bucket indexes it by name.
        $freeTokens = [];
        foreach (self::$limiterChannels as $hostKey => $channel) {
            // The native Swoole stub declares stats() untyped; parse the shape
            // at the boundary instead of casting mixed.
            $stats = $channel->stats();
            if (is_array($stats) && isset($stats['queue_num']) && is_int($stats['queue_num'])) {
                $freeTokens[$hostKey] = $stats['queue_num'];
            }
        }

        return [
            'negativeCache' => self::$negativeCache,
            'coverMemo' => self::$coverMemo,
            'etagStore' => self::$etagStore,
            'etagStoreBytes' => self::$etagStoreBytes,
            'resultMemo' => self::$resultMemo,
            'resultMemoBytes' => self::$resultMemoBytes,
            'nextSlotHrMsByHost' => self::$nextSlotHrMsByHost,
            'backoffUntilHrMs' => self::$backoffUntilHrMs,
            'backoffLevel' => self::$backoffLevel,
            'limiterFreeTokensByHost' => $freeTokens,
            'sharedLedgerPath' => self::$defaultLedgerPath,
        ];
    }

    /**
     * Monotonic milliseconds — immune to wall-clock jumps (NTP, DST, manual
     * setback) which the old microtime-based pacing was exposed to. Routed
     * through the constructor clock seam (S-musicbrainz-19); the production
     * default is the same hrtime() stamp, so behavior is unchanged.
     */
    private function monotonicMs(): int
    {
        return (int) ($this->clock)();
    }

    /**
     * Whether the caller is executing inside a live Swoole coroutine.
     *
     * `Swoole\Coroutine\Channel` (construction, push, and pop) throws
     * `Swoole\Error: API must be called in the coroutine` when touched
     * outside a coroutine context — so this must be checked before doing
     * anything with the channel at all, not just before push()/pop(). This
     * mirrors the guard phlix-server centralizes as
     * `Phlix\Common\Runtime\WorkerContext::inCoroutine()`; this plugin does
     * not depend on phlix-server, so the check is kept local.
     *
     * @since SV-4.5
     */
    private static function inCoroutineContext(): bool
    {
        return class_exists(\Swoole\Coroutine::class) && \Swoole\Coroutine::getCid() > 0;
    }

    /**
     * The pacing/limiter key for a dial target [S-mb-009 /
     * musicbrainz-009]: the lowercase host of the URL actually being
     * dialed, so every exchange bills the budget of the service it
     * touches. parse_url failure or a missing host collapses to the
     * canonical API host (the conservative direction: pace where the
     * traffic already costs, never for free) — the transport refuses
     * unparseable targets before any byte leaves, so this arm is belt-
     * only.
     */
    private static function hostKeyFor(string $url): string
    {
        $parts = parse_url($url);
        $host = is_array($parts) && isset($parts['host']) && is_string($parts['host'])
            ? strtolower($parts['host'])
            : '';

        return $host === '' ? SharedRateLedger::HOST_KEY_FALLBACK : $host;
    }

    /**
     * Lazily initialize the static per-host limiter channel for one host.
     *
     * Only constructs the channel the first time we're actually inside a
     * coroutine. In non-coroutine contexts (CLI, PHPUnit) this is a no-op
     * and the limiter falls back to per-instance rate limiting only
     * (see acquireLimiterSlot()/releaseLimiterSlot()).
     *
     * [S-mb-009] One channel per dialled host in a process-wide map, so
     * the MAX_CONCURRENT_PER_HOST cap is genuinely per host — a cover-art
     * walk holds CAA/archive.org permits, never musicbrainz.org's.
     *
     * @since SV-4.5
     */
    private function initLimiterChannel(string $hostKey): void
    {
        if (!isset(self::$limiterChannels[$hostKey]) && self::inCoroutineContext()) {
            $channel = new \Swoole\Coroutine\Channel(self::MAX_CONCURRENT_PER_HOST);
            // Pre-fill with available slots
            for ($i = 0; $i < self::MAX_CONCURRENT_PER_HOST; $i++) {
                $channel->push(true);
            }
            self::$limiterChannels[$hostKey] = $channel;
        }
    }

    /**
     * Acquire a slot from the static per-host limiter.
     * Blocks (yields to coroutine scheduler) if no slots available.
     *
     * Outside a coroutine there is no scheduler to yield to and the channel
     * is coroutine-only, so this is a no-op and per-instance rate limiting
     * (applyRateLimiting()) is the sole throttle.
     *
     * @since SV-4.5
     */
    private function acquireLimiterSlot(string $hostKey): void
    {
        if (!self::inCoroutineContext()) {
            return;
        }

        $this->initLimiterChannel($hostKey);
        // Read through ?? (never a raw offset): an unset host key must
        // degrade to a no-op rather than emit an undefined-key warning.
        $channel = self::$limiterChannels[$hostKey] ?? null;
        $channel?->pop();
    }

    /**
     * Release a slot back to the static per-host limiter.
     *
     * @since SV-4.5
     */
    private function releaseLimiterSlot(string $hostKey): void
    {
        if (!self::inCoroutineContext()) {
            return;
        }

        $channel = self::$limiterChannels[$hostKey] ?? null;
        $channel?->push(true);
    }

    /**
     * Make an HTTP request with per-host rate limiting and backoff.
     *
     * SV-4.5: Uses static per-host concurrency limiter to prevent
     * overwhelming each service host with concurrent requests.
     * [S-mb-009 / musicbrainz-009]: BOTH layers below are keyed by the
     * host actually being dialed — the pacing reservation bills that
     * host's bucket and the SV-4.5 permit comes from that host's channel
     * — so a cover-art walk through coverartarchive.org / archive.org
     * spends CAA's budget, not musicbrainz.org's.
     *
     * @param string $url Full URL to request
     * @param array<string, string> $headers Request headers
     * @param array<string, mixed> $query Query parameters
     * @param array<string, mixed> $options Transport options (see HttpClientInterface::get)
     *
     * @return HttpResponse The completed (or failed) exchange
     *
     * @since SV-4.5
     */
    private function requestWithLimiting(
        string $url,
        array $headers = [],
        array $query = [],
        array $options = []
    ): HttpResponse {
        // [S-mb-009] One host key for both pacing layers: derived from
        // the URL this call dials, so every leg of a multi-host walk pays
        // the budget of the service it touches.
        $hostKey = self::hostKeyFor($url);

        // [S-musicbrainz-04] / phlix-musicbrainz-003: pace (and park) BEFORE
        // taking a limiter permit. The SV-4.5 permit must bound only the
        // live exchange — holding one across a pacing/backoff sleep strands
        // the other per-host slot and lets parked callers throttle each
        // other. A refused non-coroutine multi-second park throws here,
        // before any permit exists, so no slot can leak.
        $this->applyRateLimiting($hostKey);

        // SV-4.5: Acquire slot from static per-host limiter before making request
        $this->acquireLimiterSlot($hostKey);

        try {
            $response = $this->httpClient->get($url, $headers, $query, $options);

            // M-MUSICBRAINZ-38: a null status IS the shipped transports'
            // shape for "the exchange never completed" (DNS/connect/timeout
            // — neither throws), and the collapse law keeps the return
            // value silent, so this is the one place the outage can become
            // visible. One warning per failed exchange; the context carries
            // the path only — never headers or bodies. A fence refusal from
            // the transport layer (M-MUSICBRAINZ-41) surfaces here too,
            // which is exactly the point: refused targets stop being
            // indistinguishable from genuine misses.
            if ($response->status === null) {
                $this->logger->warning('MusicBrainz: transport failure (request did not complete)', [
                    'target' => Log::logSafe($url),
                ]);
            }

            return $response;
        } finally {
            // SV-4.5: Release slot back to limiter after request completes
            $this->releaseLimiterSlot($hostKey);
        }
    }

    /**
     * Single funnel for every GET the API layer performs.
     *
     * Adds the two memo layers the transport contract now makes possible:
     *  - Conditional GET: a stored ETag is resent as If-None-Match and a 304
     *    is served from the stored body (MusicBrainz answers stable lookups
     *    with byte-identical ETags, so this turns repeat traffic into
     *    header-only exchanges).
     *  - Negative memo: a 404 short-circuits re-fetches of the same
     *    (missing) resource for NEGATIVE_TTL_MS. Transport failures are NOT
     *    negatives — a DNS blip must not fossilize into "does not exist".
     *
     * Both stores are process-wide (bounded, FIFO) so every plugin instance
     * shares one MusicBrainz budget. Rate-limit observation happens here too.
     *
     * Every exchange through this funnel carries the MAX_JSON_RESPONSE_BYTES
     * transport budget (MBS-3, mirroring the image-budget law): a size abort
     * is refused and logged once, and a body that arrives over the budget
     * anyway (a transport that ignored the option) is refused by the same
     * belt before it can be decoded or memoized.
     *
     * Loudness (phlix-musicbrainz-007): every completed error answer the
     * server actually sent (status >= 400, the 404 miss excepted) leaves
     * exactly one warning here — status plus the scrubbed target, nothing
     * else — while the caller-facing collapse stays byte-identical. A
     * permanent 400/401/403/500 no longer reads as silence: the singular-
     * genre incident (M-MUSICBRAINZ-11) is exactly the class that hid.
     *
     * [S-mb-021 / phlix-musicbrainz-032] A caller that knows which release
     * this exchange is about passes $archiveOrgMbid: the transport fence
     * then admits archive.org targets (auto-followed hops included) only
     * inside that release's item directory, so a compromised upstream reply
     * can no longer steer a JSON-leg hop onto another release's bytes.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed> $query
     * @param string|null $archiveOrgMbid Release MBID the archive.org leg binds to
     */
    private function requestCached(
        string $url,
        array $headers = [],
        array $query = [],
        ?string $archiveOrgMbid = null
    ): HttpResponse {
        $key = $url . (count($query) > 0 ? '?' . http_build_query($query) : '');

        $expiresAt = self::$negativeCache[$key] ?? null;
        if ($expiresAt !== null) {
            if ($expiresAt > $this->monotonicMs()) {
                return new HttpResponse(404, null);
            }
            unset(self::$negativeCache[$key]);
        }

        $conditionalHeaders = $headers;
        $stored = self::$etagStore[$key] ?? null;
        if ($stored !== null && !self::isReplayableEtag($stored['etag'])) {
            // MBS-18 header-custody law, second path: a memoized ETag is
            // upstream-supplied bytes about to be re-emitted as an outbound
            // request header. It is re-gated here, at replay, so no route
            // into the memo can smuggle CR/LF or other control bytes onto
            // the wire. A poisoned entry is rejected AND dropped — its body
            // cannot be revalidated, so the exchange degrades to a plain
            // unconditional GET (and a 304 can never be served from it).
            self::etagForget($key);
            $stored = null;
        }
        if ($stored !== null) {
            $conditionalHeaders['If-None-Match'] = $stored['etag'];
        }

        $options = ['maxResponseBytes' => self::MAX_JSON_RESPONSE_BYTES];
        if ($archiveOrgMbid !== null) {
            // The transport re-gates every hop of its own walk; the binding
            // travels with the exchange so the fence applies the identity
            // law, not just the coarse /download/mbid-* shape law.
            $options[HttpClient::OPTION_ARCHIVE_ORG_MBID] = $archiveOrgMbid;
        }

        $response = $this->requestWithLimiting(
            $url,
            $conditionalHeaders,
            $query,
            $options
        );
        $this->observeRateSignals($response);

        if ($response->isTooLarge()) {
            $this->logger->warning('MusicBrainz: refused oversized JSON response (transport size abort)', [
                'target' => Log::logSafe($url),
                'cap' => self::MAX_JSON_RESPONSE_BYTES,
            ]);

            return $response;
        }

        // MBS-3 belt: the transport already enforces the budget; this covers
        // transports that deliver an over-budget body anyway. Refused BEFORE
        // the ETag memo and before any caller json_decode()s it.
        if ($response->body !== null && strlen($response->body) > self::MAX_JSON_RESPONSE_BYTES) {
            $this->logger->warning('MusicBrainz: refused oversized JSON body (delivered over budget)', [
                'target' => Log::logSafe($url),
                'bytes' => strlen($response->body),
                'cap' => self::MAX_JSON_RESPONSE_BYTES,
            ]);

            return HttpResponse::contentTooLarge();
        }

        if ($response->notModified() && $stored !== null) {
            return new HttpResponse(200, $stored['body'], $stored['headers']);
        }

        if ($response->notFound()) {
            if (count(self::$negativeCache) >= self::NEGATIVE_CACHE_SIZE) {
                unset(self::$negativeCache[array_key_first(self::$negativeCache)]);
            }
            self::$negativeCache[$key] = $this->monotonicMs() + self::NEGATIVE_TTL_MS;

            return $response;
        }

        $etag = $response->etag();
        // M-MUSICBRAINZ-33: the byte ceiling is tested BEFORE the count
        // eviction, so an over-ceiling body cannot evict a useful entry
        // merely to then refuse storing itself.
        if (
            $response->ok()
            && $response->body !== null
            && $etag !== null
            && strlen($response->body) <= self::ETAG_MEMO_MAX_BODY_BYTES
        ) {
            $bytes = self::etagEntryBytes($response->body, $response->headers);
            self::etagForget($key);
            while (
                self::$etagStore !== []
                && (count(self::$etagStore) >= self::ETAG_CACHE_SIZE
                    || self::$etagStoreBytes + $bytes > self::ETAG_MEMO_MAX_TOTAL_BYTES)
            ) {
                self::etagForget((string)array_key_first(self::$etagStore));
            }
            self::$etagStore[$key] = ['etag' => $etag, 'body' => $response->body, 'headers' => $response->headers];
            self::$etagStoreBytes += $bytes;
        }

        // phlix-musicbrainz-007: the legs above already spoke (size
        // refusals) or established their silence (304 revalidation, the
        // negative-memoized 404 miss — M-MUSICBRAINZ-04's genuine-absent
        // shape). Anything else reaching this funnel with a COMPLETED
        // error status — 400/401/403/429/500/503 — used to collapse into
        // total silence: the singular-genre incident (M-MUSICBRAINZ-11)
        // answered 400 on every lookup and read as "found nothing"
        // forever. One warning per failed exchange, status and scrubbed
        // path only, never headers or bodies; the return value stays
        // byte-identical, so callers keep the collapse contract.
        $failedStatus = $response->status;
        if ($failedStatus !== null && $failedStatus >= 400) {
            $this->logger->warning('MusicBrainz: HTTP failure (completed error status)', [
                'status' => $failedStatus,
                'target' => Log::logSafe($url),
            ]);
        }

        return $response;
    }

    /** Drop one ETag memo entry, keeping the aggregate byte sum exact (MBS-6). */
    private static function etagForget(string $key): void
    {
        $entry = self::$etagStore[$key] ?? null;
        if ($entry !== null) {
            self::$etagStoreBytes -= self::etagEntryBytes($entry['body'], $entry['headers']);
            unset(self::$etagStore[$key]);
        }
    }

    /**
     * Bytes one ETag memo entry retains: its body plus every stored header
     * name and value (musicbrainz-010). The store holds the response header
     * array so a revalidated 304 can be answered with the original headers,
     * and those strings are resident for the entry's life — so they are
     * billed into $etagStoreBytes and evicted against the aggregate ceiling
     * exactly like the body. Both the add and the forget side call this, so
     * the tracked sum can never drift from what is really held.
     *
     * @param array<string, string> $headers
     */
    private static function etagEntryBytes(string $body, array $headers): int
    {
        $bytes = strlen($body);
        foreach ($headers as $name => $value) {
            $bytes += strlen($name) + strlen($value);
        }

        return $bytes;
    }

    /**
     * Read one MBID→result memo entry, dropping it when stale
     * (phlix-musicbrainz-005).
     *
     * @return array<array-key, mixed>|null
     */
    private function resultMemoRead(string $key): ?array
    {
        $entry = self::$resultMemo[$key] ?? null;
        if ($entry === null) {
            return null;
        }

        if ($entry['expiresAtHrMs'] <= $this->monotonicMs()) {
            self::resultMemoForget($key);

            return null;
        }

        return $entry['value'];
    }

    /**
     * Retain a SUCCESSFUL entity verdict under the ETag-style bounds: the
     * per-entry byte ceiling is tested BEFORE any eviction so an oversized
     * value is served-not-retained and never evicts healthy entries
     * (M-MUSICBRAINZ-33 discipline), then the store is FIFO-drained until
     * the prospective entry fits the count and aggregate byte bounds
     * (phlix-musicbrainz-005).
     *
     * @param array<array-key, mixed> $value
     */
    private function resultMemoStore(string $key, array $value): void
    {
        $bytes = strlen(serialize($value));
        if ($bytes > self::RESULT_MEMO_MAX_ENTRY_BYTES) {
            return;
        }

        self::resultMemoForget($key);
        while (
            self::$resultMemo !== []
            && (count(self::$resultMemo) >= self::RESULT_MEMO_SIZE
                || self::$resultMemoBytes + $bytes > self::RESULT_MEMO_MAX_TOTAL_BYTES)
        ) {
            self::resultMemoForget((string)array_key_first(self::$resultMemo));
        }

        self::$resultMemo[$key] = [
            'value' => $value,
            'bytes' => $bytes,
            'expiresAtHrMs' => $this->monotonicMs() + self::RESULT_MEMO_TTL_MS,
        ];
        self::$resultMemoBytes += $bytes;
    }

    /** Drop one result-memo entry, keeping the aggregate byte sum exact. */
    private static function resultMemoForget(string $key): void
    {
        if (isset(self::$resultMemo[$key])) {
            self::$resultMemoBytes -= self::$resultMemo[$key]['bytes'];
            unset(self::$resultMemo[$key]);
        }
    }

    /**
     * Feed the exchange into the process-wide exponential backoff.
     *
     * A 429/503 raises the escalation level (bounded), and the caller-facing
     * park window becomes max(delay * 2^level, Retry-After) capped at
     * MAX_BACKOFF_MS.
     *
     * Only a genuine 200 WITH a delivered body resets the climb: the service
     * answered the thing we asked for, un-throttled. Every other completed
     * status — a 304 revalidation, a 404 miss, a 4xx that is not 429, a 5xx
     * that is not 503, a 200 that carried no body — is NEUTRAL
     * (phlix-musicbrainz-007): it proves the server is talking, not that it
     * stopped throttling us, and the old blanket reset dropped a live park
     * window straight back to base delay mid-climb.
     *
     * Transport-synthetic shapes carry no signal from the server at all and
     * are likewise neutral: status === null (DNS/connect/timeout, fence
     * refusal — the MBS-12 law) and the 413 isTooLarge abort, which OUR
     * byte budget generates, not MusicBrainz. Treating that abort as server
     * approval was the asymmetry this closes. A 429 -> timeout -> 429
     * sequence keeps climbing instead of restarting at level 1, and an open
     * park window is still honoured by the next request.
     */
    private function observeRateSignals(HttpResponse $response): void
    {
        if ($response->status === null || $response->isTooLarge()) {
            return;
        }

        if ($response->isRateLimited()) {
            // S-mb-002: with a ledger the escalation ladder is shared —
            // climb from the machine-wide level, so a second worker's 429
            // widens the FIRST worker's window instead of starting its own
            // climb from zero. An unreachable ledger reports null and the
            // per-process level keeps the pre-S-mb-002 behavior.
            $sharedLevel = $this->rateLedger?->backoffLevel();
            self::$backoffLevel = min(($sharedLevel ?? self::$backoffLevel) + 1, self::MAX_BACKOFF_LEVEL);

            $escalatedMs = $this->rateLimitDelay * (2 ** self::$backoffLevel);
            $retryAfter = $response->retryAfterSeconds();
            $parkMs = min(
                self::MAX_BACKOFF_MS,
                $retryAfter !== null ? max($escalatedMs, $retryAfter * 1000) : $escalatedMs
            );

            self::$backoffUntilHrMs = $this->monotonicMs() + $parkMs;

            // The window itself is shared through the ledger: every other
            // process honours it at its next reservation (the ledger only
            // ever widens it, so a smaller late signal from one worker can
            // never shorten another's park).
            $this->rateLedger?->noteRateLimitedMs($parkMs, self::MAX_BACKOFF_LEVEL, $this->monotonicMs());

            return;
        }

        if ($response->status === 200 && $response->body !== null) {
            self::$backoffLevel = 0;
            self::$backoffUntilHrMs = null;
            // A genuine success clears the machine-wide window too — every
            // worker shares one MusicBrainz identity, so one worker's proof
            // the service stopped throttling releases the rest.
            $this->rateLedger?->noteSuccess();
        }
    }

    /**
     * Search for artists by name.
     *
     * @param string $query Artist name to search for
     * @param int $limit Maximum number of results (1-100)
     *
     * @return list<array<array-key, mixed>> Artist results (empty = none)
     */
    public function searchArtists(string $query, int $limit = 25): array
    {
        $response = $this->get('/artist', [
            'query' => $query,
            'limit' => max(1, min($limit, 100)),
            'fmt' => 'json',
        ]);

        return $this->decodeRows($response['artists'] ?? null);
    }

    /**
     * Search for releases (albums) by query.
     *
     * @param string $query Search query (artist, album, barcode, etc.)
     * @param int $limit Maximum number of results (1-100)
     *
     * @return list<array<array-key, mixed>> Release results (empty = none)
     */
    public function searchReleases(string $query, int $limit = 25): array
    {
        $response = $this->get('/release', [
            'query' => $query,
            'limit' => max(1, min($limit, 100)),
            'fmt' => 'json',
        ]);

        return $this->decodeRows($response['releases'] ?? null);
    }

    /**
     * Search for recordings (tracks) by query.
     *
     * @param string $query Track name, artist, isrc, etc.
     * @param int $limit Maximum number of results (1-100)
     *
     * @return list<array<array-key, mixed>> Recording results (empty = none)
     */
    public function searchRecordings(string $query, int $limit = 25): array
    {
        $response = $this->get('/recording', [
            'query' => $query,
            'limit' => max(1, min($limit, 100)),
            'fmt' => 'json',
        ]);

        return $this->decodeRows($response['recordings'] ?? null);
    }

    /**
     * Get detailed artist information by MusicBrainz ID.
     *
     * @param string $mbid MusicBrainz artist ID
     * @param array<string> $inc Additional includes (aliases, tags, genres, etc.)
     *
     * @return array<array-key, mixed>|null Artist details, or null when the
     *   artist does not exist OR the lookup failed (non-2xx, invalid JSON,
     *   transport error) — indistinguishable from a miss at this boundary
     *   (M-MUSICBRAINZ-04). The log tells them apart, each failed exchange
     *   leaving exactly one warning: transport failures and completed HTTP
     *   error answers (the 404 miss excepted) at the funnel; invalid JSON
     *   at the decode site in get(), where an ok 2xx body that will not
     *   parse speaks once after the funnel has already returned quietly
     *   (phlix-musicbrainz-007). A body whose top-level `id` is not the
     *   requested MBID is treated as one more failed exchange — declined,
     *   never memoized (musicbrainz-038).
     *
     * @since 0.4.0 the default include vocabulary is live-verified: ws/2
     * rejects `genre` (singular) with HTTP 400 "genre is not a valid inc
     * parameter for the artist resource." — the plural `genres` is the only
     * spelling that answers, and the singular form silently zeroed every
     * artist lookup (M-MUSICBRAINZ-11). A successful verdict is
     * retained by the bounded result memo (phlix-musicbrainz-005); a null
     * verdict is never stored and re-pays the lookup.
     */
    public function getArtist(string $mbid, array $inc = ['aliases', 'tags', 'genres']): ?array
    {
        if (!$this->acceptMbid('artist', $mbid)) {
            return null;
        }

        $memoKey = 'artist|' . $mbid . '|' . implode('+', $inc);
        $memo = $this->resultMemoRead($memoKey);
        if ($memo !== null) {
            return $memo;
        }

        $response = $this->get("/artist/{$mbid}", [
            'fmt' => 'json',
            'inc' => implode('+', $inc),
        ]);

        if (!self::hasMatchingEntityId($response, $mbid)) {
            return null;
        }

        $this->resultMemoStore($memoKey, $response);

        return $response;
    }

    /**
     * Get detailed release (album) information by MusicBrainz ID.
     *
     * Enrichment-leg economy (phlix-musicbrainz-014): the shipped default
     * used to carry ['recordings', 'artist-rels', 'release-rels'] — a
     * vocabulary the sole production caller
     * ({@see MetadataEnricher::fetchAlbumData()}) never reads. Everything it
     * extracts (title, date, country, barcode, label-info, artist-credit,
     * media[].format, asin) lives in the BASE ws/2 release shape, while
     * `inc=recordings` embeds the release's full tracklist — multi-megabyte
     * bodies burning the JSON byte budget and churning the shared response
     * memo for nobody. The default is now the base lookup, and an empty
     * include vocabulary ships no `inc` key at all; callers that genuinely
     * want the extras pass them explicitly. The result memo keys the FINAL
     * leg set, so a different vocabulary is a different verdict (S-09 law).
     *
     * @param string $mbid MusicBrainz release ID
     * @param array<string> $inc Additional includes (recordings, artist-rels, etc.)
     *
     * @return array<array-key, mixed>|null Release details, or null when the
     *   release does not exist OR the lookup failed (non-2xx, invalid JSON,
     *   transport error) — indistinguishable at this boundary
     *   (M-MUSICBRAINZ-04); transport/JSON failures are logged. A successful
     *   verdict is retained by the bounded result memo (phlix-musicbrainz-005);
     *   a null verdict is never stored and re-pays the lookup. A body whose
     *   top-level `id` is not the requested MBID is declined, never memoized
     *   (musicbrainz-038).
     */
    public function getRelease(string $mbid, array $inc = []): ?array
    {
        if (!$this->acceptMbid('release', $mbid)) {
            return null;
        }

        $query = ['fmt' => 'json'];
        $vocabulary = implode('+', $inc);
        if ($vocabulary !== '') {
            $query['inc'] = $vocabulary;
        }

        $memoKey = 'release|' . $mbid . '|' . $vocabulary;
        $memo = $this->resultMemoRead($memoKey);
        if ($memo !== null) {
            return $memo;
        }

        $response = $this->get("/release/{$mbid}", $query);

        if (!self::hasMatchingEntityId($response, $mbid)) {
            return null;
        }

        $this->resultMemoStore($memoKey, $response);

        return $response;
    }

    /**
     * Get detailed recording information by MusicBrainz ID.
     *
     * Fetch-surface economy (musicbrainz-041): the shipped default used to
     * carry ['artist-rels', 'releases'] — a vocabulary nothing in the plugin
     * reads, exactly the shape getRelease had before phlix-musicbrainz-014
     * narrowed it. `inc=releases` embeds the recording's full release roster
     * and `inc=artist-rels` its relation set, so default payloads routinely
     * serialize past RESULT_MEMO_MAX_ENTRY_BYTES: the result memo DECLINES
     * retention while the fetch cost still stands, and every default lookup
     * pays a slot for a roster nobody asks for. The default is now the BASE
     * ws/2 recording shape, and an empty include vocabulary ships no `inc`
     * key at all; a caller that genuinely wants the extras passes them
     * explicitly. The result memo keys the FINAL leg set, so a different
     * vocabulary is a different verdict (S-09 law).
     *
     * @param string $mbid MusicBrainz recording ID
     * @param array<string> $inc Additional includes (artist-rels, releases, etc.)
     *
     * @return array<array-key, mixed>|null Recording details, or null when the
     *   recording does not exist OR the lookup failed (non-2xx, invalid
     *   JSON, transport error) — indistinguishable at this boundary
     *   (M-MUSICBRAINZ-04); transport/JSON failures are logged. A successful
     *   verdict is retained by the bounded result memo (phlix-musicbrainz-005);
     *   a null verdict is never stored and re-pays the lookup. A body whose
     *   top-level `id` is not the requested MBID is declined, never memoized
     *   (musicbrainz-038).
     */
    public function getRecording(string $mbid, array $inc = []): ?array
    {
        if (!$this->acceptMbid('recording', $mbid)) {
            return null;
        }

        $query = ['fmt' => 'json'];
        $vocabulary = implode('+', $inc);
        if ($vocabulary !== '') {
            $query['inc'] = $vocabulary;
        }

        $memoKey = 'recording|' . $mbid . '|' . $vocabulary;
        $memo = $this->resultMemoRead($memoKey);
        if ($memo !== null) {
            return $memo;
        }

        $response = $this->get("/recording/{$mbid}", $query);

        if (!self::hasMatchingEntityId($response, $mbid)) {
            return null;
        }

        $this->resultMemoStore($memoKey, $response);

        return $response;
    }

    /**
     * Get album cover art from Cover Art Archive.
     *
     * @param string $releaseMbid MusicBrainz release ID
     *
     * @return list<array<array-key, mixed>>|null List of images, or null
     *   when the release has no art OR the fetch failed (non-2xx, invalid
     *   JSON, transport error) — indistinguishable at this boundary
     *   (M-MUSICBRAINZ-04); only transport errors are logged here. A
     *   NON-EMPTY listing is retained by the bounded result memo
     *   (phlix-musicbrainz-005); an empty or failed verdict is never stored
     *   — genuine absences ride the request-layer negative memo instead.
     */
    public function getCoverArt(string $releaseMbid): ?array
    {
        if (!$this->acceptMbid('cover-art-release', $releaseMbid)) {
            return null;
        }

        $memoKey = 'cover-art|' . $releaseMbid;
        $memo = $this->resultMemoRead($memoKey);
        if ($memo !== null) {
            // Re-parse through the row boundary: the memo pool is shared
            // with entity verdicts, and the typed law lives in one place.
            return $this->decodeRows($memo);
        }

        try {
            // [S-mb-021 / phlix-musicbrainz-032] This listing leg AUTO-FOLLOWS
            // inside the transport, and the live CAA shape is a redirect onto
            // archive.org — so the release binding travels with the exchange:
            // a poisoned listing can steer the hop only to THIS release's
            // item directory, never to another release's bytes.
            $response = $this->requestCached(
                self::COVER_ART_ARCHIVE_URL . "/release/{$releaseMbid}",
                ['User-Agent' => $this->userAgent],
                [],
                $releaseMbid
            );

            if (!$response->ok() || $response->body === null) {
                return null;
            }

            $data = json_decode($response->body, true, self::JSON_MAX_DEPTH);
            if (!is_array($data)) {
                return null;
            }

            if (!is_array($data['images'] ?? null)) {
                return null;
            }

            $images = $this->decodeRows($data['images']);
            if ($images !== []) {
                $this->resultMemoStore($memoKey, $images);
            }

            return $images;
        } catch (MusicBrainzParkRefusal $refusal) {
            // phlix-musicbrainz-014: same retryable-decline law as the JSON
            // funnel — a refused park must reach the drain for requeue, not
            // fossilize as the indistinguishable null collapse.
            throw $refusal;
        } catch (\Throwable $e) {
            $this->logger->warning('MusicBrainz: failed to fetch cover art', [
                'release_mbid' => $releaseMbid,
                // phlix-musicbrainz-031: exception messages can carry
                // upstream URL/response fragments — same fence as every
                // other untrusted log value.
                'error' => Log::logSafe($e->getMessage()),
            ]);

            return null;
        }
    }

    /**
     * Whether a release has cover art, answered from the Cover Art Archive
     * LISTING alone — zero image-byte requests.
     *
     * Enrichment-leg economy (phlix-musicbrainz-015): the enrichment path
     * used to reach this answer through {@see getFrontCover()} and keep only
     * whether the result was non-null — but reaching it dialed a rendition
     * through the paced 1 req/s limiter and buffered up to 10 MiB of image
     * bytes that were base64-encoded solely so a null/non-null test could
     * survive to persistence, which stores a boolean marker either way. The
     * listing below is the presence answer itself: any image row (front or
     * Primary) means art exists, and the row check costs the one request the
     * path already needs. Listings ride the ETag memo and the negative cache
     * at the request layer, so steady-state presence costs no fresh HTTP at
     * all.
     *
     * A fetch failure collapses to false (the M-MUSICBRAINZ-04 indistinguish-
     * able-null shape, same as the blob path's null): the persisted marker is
     * monotone (see {@see MusicBrainzPlugin::persist()}), so a transient miss
     * can never erase a previously-seen true.
     *
     * @param string $releaseMbid MusicBrainz release ID
     *
     * @return bool true when the release has at least one cover-art row.
     */
    public function hasCoverArt(string $releaseMbid): bool
    {
        // MBS-5 law, same as getFrontCover(): the shape gate refuses at the
        // entry — a format refusal is never a network verdict.
        if (!$this->acceptMbid('cover-art-release', $releaseMbid)) {
            return false;
        }

        $images = $this->getCoverArt($releaseMbid);

        return $images !== null && $images !== [];
    }

    /**
     * Get the primary front cover image for a release.
     *
     * Results are memoized per release MBID in a deliberately tiny FIFO
     * window with byte- and time-bounded entries (M-MUSICBRAINZ-34): a
     * successful rendition that fits the entry ceiling stays until evicted,
     * and a null verdict ("no art", or the failure collapse) stays only for
     * the null-TTL window so one archive blip cannot fossilize as no-art for
     * the life of a resident worker. Re-resolving cover art on every
     * enrichment of items from one album was pure waste; the memo stops it
     * for every entry worth keeping. A rendition over the byte ceiling is
     * served, not retained: it reaches its caller but never a slot, so the
     * next call re-resolves it rather than crowd kept art out.
     *
     * @param string $releaseMbid MusicBrainz release ID
     *
     * @return string|null Base64-encoded image data, or null when the
     *   release has no art, the archive fetch failed (see
     *   {@see getCoverArt()}, M-MUSICBRAINZ-04), the image URL was
     *   refused by the host allowlist, or the release MBID failed the
     *   shape gate (MBS-5: refused before the memo is touched).
     */
    public function getFrontCover(string $releaseMbid): ?string
    {
        // MBS-5: the MBID shape gate runs at the ENTRY, before the memo is
        // read or written. Gated only downstream (inside getCoverArt()), a
        // junk key still resolved to null and was then memoized under the
        // raw value — a stream of malformed ids would churn the 4-slot FIFO
        // and evict real art. A format refusal is never a memo verdict.
        if (!$this->acceptMbid('cover-art-release', $releaseMbid)) {
            return null;
        }

        $entry = self::$coverMemo[$releaseMbid] ?? null;
        if ($entry !== null) {
            if ($entry['expiresAtHrMs'] === null || $entry['expiresAtHrMs'] > $this->monotonicMs()) {
                return $entry['art'];
            }

            unset(self::$coverMemo[$releaseMbid]);
        }

        $resolved = $this->resolveFrontCover($releaseMbid);

        if ($resolved === null) {
            if (count(self::$coverMemo) >= self::COVER_MEMO_SIZE) {
                unset(self::$coverMemo[array_key_first(self::$coverMemo)]);
            }
            self::$coverMemo[$releaseMbid] = [
                'art' => null,
                'expiresAtHrMs' => $this->monotonicMs() + self::COVER_MEMO_NULL_TTL_MS,
            ];

            return null;
        }

        if (strlen($resolved) > self::COVER_MEMO_MAX_ENTRY_BYTES) {
            // Served, not retained — and tested BEFORE eviction so a blob
            // it will not even keep cannot cull a useful entry.
            return $resolved;
        }

        if (count(self::$coverMemo) >= self::COVER_MEMO_SIZE) {
            unset(self::$coverMemo[array_key_first(self::$coverMemo)]);
        }
        self::$coverMemo[$releaseMbid] = ['art' => $resolved, 'expiresAtHrMs' => null];

        return $resolved;
    }

    private function resolveFrontCover(string $releaseMbid): ?string
    {
        $images = $this->getCoverArt($releaseMbid);
        if ($images === null || $images === []) {
            return null;
        }

        foreach ($images as $image) {
            if (($image['front'] ?? false) === true) {
                return $this->fetchImage(self::coverArtSource($image), $releaseMbid);
            }
        }

        // Fallback to first image with type "Primary"
        foreach ($images as $image) {
            $types = is_array($image['types'] ?? null) ? $image['types'] : [];
            if (in_array('Primary', $types, true)) {
                return $this->fetchImage(self::coverArtSource($image), $releaseMbid);
            }
        }

        return $this->fetchImage(self::coverArtSource($images[0]), $releaseMbid);
    }

    /**
     * Pick the rendition to dial from one Cover Art Archive row (M-29): the
     * CAA ships a full-size original plus thumbnails (small ~250px,
     * large ~500px). This blob is held base64 in memory per fetch and today
     * only feeds a presence marker, so the smallest sufficient rendition
     * wins: thumbnails.large, then thumbnails.small, then the original.
     * Every candidate still passes the isSafeCoverArtUrl() allowlist gate
     * inside fetchImage() — the URL comes from the network and stays
     * untrusted.
     *
     * @param array<array-key, mixed> $image
     */
    private static function coverArtSource(array $image): mixed
    {
        $thumbnails = is_array($image['thumbnails'] ?? null) ? $image['thumbnails'] : [];
        foreach (['large', 'small'] as $size) {
            $url = $thumbnails[$size] ?? null;
            if (is_string($url) && $url !== '') {
                return $url;
            }
        }

        return $image['image'] ?? '';
    }

    /**
     * Fetch an image and return as base64.
     *
     * The candidate URL arrives from the Cover Art Archive RESPONSE BODY —
     * untrusted remote data — and every `Location` a server answers with is
     * remote data too. The trust law: EVERY URL actually dialed for image
     * bytes must pass isSafeCoverArtUrl() before the request. That is
     * impossible through an auto-following transport (only the first hop
     * would ever be gated — a legitimate listing could 302 to an internal
     * address and the bytes would flow back silently), so image legs dial
     * with the fence options `followRedirects => false` plus the
     * `maxResponseBytes` budget and this method walks the chain itself:
     * resolve the Location (absolute, protocol-relative or path-absolute),
     * re-run the trust gate on it, refuse and log any hop that leaves the
     * cover-art trust set or downgrades the scheme, and bound the chain to
     * MAX_IMAGE_REDIRECT_HOPS so a cycling chain dies at the bound.
     *
     * The trust set is coverartarchive.org (and subdomains) OR archive.org
     * (and subdomains) path-bound to this release — the live CAA shape is a
     * 307 from coverartarchive.org straight onto archive.org/download/
     * mbid-<mbid>/…, so the $releaseMbid is threaded to every gate to keep
     * that second hop bound to the item it was requested for
     * (phlix-musicbrainz-002). The gate is not a bare suffix test: like the
     * transport's own fence it demands a pinned https authority — no
     * userinfo, port 443 present-or-absent, canonically spelled host —
     * before the trust set is consulted (S-musicbrainz-11), so the API and
     * transport answers agree on every probe shape.
     *
     * Pacing law [S-mb-009 / musicbrainz-028]: every hop of this walk is a
     * paced exchange — each leg goes through requestWithLimiting(), which
     * reserves a slot from the bucket of the host it is dialing (CAA hops
     * pay CAA's budget, archive.org hops pay archive.org's, never the
     * musicbrainz.org API budget; see {@see self::applyRateLimiting()}).
     * This is the API-layer walk; the transport's own shared JSON walk in
     * HttpClient::get() states its contrasting law there.
     *
     * @param mixed  $url         Image URL candidate
     * @param string $releaseMbid Gated release MBID the archive.org leg binds to
     *
     * @return string|null Base64-encoded image or null
     */
    private function fetchImage(mixed $url, string $releaseMbid): ?string
    {
        if (!is_string($url) || $url === '') {
            return null;
        }

        $options = [
            'followRedirects' => false,
            'maxResponseBytes' => self::MAX_IMAGE_RESPONSE_BYTES,
        ];
        $current = $url;
        $hops = 0;

        while (true) {
            if (!self::isSafeCoverArtUrl($current, $releaseMbid)) {
                $this->logger->warning('MusicBrainz: refused image URL outside the cover-art trust set', [
                    'url' => Log::logSafe($current),
                ]);

                return null;
            }

            try {
                // Images are intentionally NOT etag-memoized (bulk); the cover
                // memo above already dedupes per release. Rate signals still
                // feed the shared backoff window.
                $response = $this->requestWithLimiting($current, ['User-Agent' => $this->userAgent], [], $options);
                $this->observeRateSignals($response);
            } catch (\Throwable $e) {
                $this->logger->warning('MusicBrainz: failed to fetch image', [
                    'url' => Log::logSafe($current),
                    // phlix-musicbrainz-031: the URL next to this field is
                    // fenced; the transport's exception text was not — a
                    // PSR-7 error can embed the Location it failed on.
                    'error' => Log::logSafe($e->getMessage()),
                ]);

                return null;
            }

            if ($response->isTooLarge()) {
                // MBS-24: the transport refused the exchange (declared length or
                // streamed bytes past the budget) — no body was ever delivered.
                // Wording mirrors the JSON pair so the two refusal legs stay
                // distinguishable in a log sink.
                $this->logger->warning('MusicBrainz: refused oversized cover image response (transport size abort)', [
                    'url' => Log::logSafe($current),
                    'cap' => self::MAX_IMAGE_RESPONSE_BYTES,
                ]);

                return null;
            }

            $status = $response->status;
            if ($status !== null && $status >= 300 && $status < 400) {
                $next = $this->nextImageHop($response, $current, $hops, $releaseMbid);
                if ($next === null) {
                    return null;
                }

                $current = $next;
                $hops++;

                continue;
            }

            if (!$response->ok() || $response->body === null) {
                return null;
            }

            // M-29: hard byte cap BEFORE the base64 copy — a hostile or
            // misconfigured endpoint on an allowlisted host must never be
            // able to balloon a resident worker's memory. The transport
            // already enforces the same budget; this belt covers transports
            // that deliver an over-budget body anyway.
            if (strlen($response->body) > self::MAX_IMAGE_RESPONSE_BYTES) {
                $this->logger->warning('MusicBrainz: refused oversized cover image body (delivered over budget)', [
                    'url' => Log::logSafe($current),
                    'bytes' => strlen($response->body),
                    'cap' => self::MAX_IMAGE_RESPONSE_BYTES,
                ]);

                return null;
            }

            return base64_encode($response->body);
        }
    }

    /**
     * Resolve and gate the next hop of a cover-art redirect chain.
     *
     * Returns the validated absolute target to dial, or null to refuse the
     * chain (over-long chain, missing/unparseable Location, or a target the
     * cover-art trust gate rejects — each refusal leaves its own log line).
     * The $releaseMbid keeps an archive.org hop bound to the requested
     * release, mirroring the live 307 shape of phlix-musicbrainz-002.
     */
    private function nextImageHop(
        HttpResponse $response,
        string $current,
        int $hops,
        string $releaseMbid
    ): ?string {
        if ($hops >= self::MAX_IMAGE_REDIRECT_HOPS) {
            $this->logger->warning('MusicBrainz: refused cover image redirect chain beyond hop limit', [
                'url' => Log::logSafe($current),
                'limit' => self::MAX_IMAGE_REDIRECT_HOPS,
            ]);

            return null;
        }

        $location = trim($response->headers['location'] ?? '');
        // [S-mb-020 / musicbrainz-033] The transport's shared resolver:
        // scheme handling is declared once in HttpClient::resolveLocation()
        // and both redirect walks fold onto it, so the grammar cannot drift.
        // An absolute-but-hostile scheme (file:, data:, …) passes the
        // resolver and dies at the trust gate below, exactly as the JSON
        // walk's hop dies at the transport fence.
        $target = $location === '' ? null : HttpClient::resolveLocation($current, $location);

        if ($target === null || !self::isSafeCoverArtUrl($target, $releaseMbid)) {
            $this->logger->warning('MusicBrainz: refused image redirect outside the cover-art trust set', [
                'from' => Log::logSafe($current),
                'to' => Log::logSafe($location),
            ]);

            return null;
        }

        return $target;
    }

    /**
     * True only for pinned-https authorities inside the cover-art trust
     * set: the Cover Art Archive domain itself or a subdomain of it (exact
     * or true-subdomain host match), OR archive.org (or a subdomain) whose
     * path lies inside the requested release's own item directory.
     *
     * The authority shape is law, not style (S-musicbrainz-11): the gate
     * runs through HttpClient::isPinnedHttpsAuthority() — the very law the
     * transport's own fence composes — so no userinfo smuggle
     * (`https://x@coverartarchive.org/`), no off-port dial
     * (`:25`-style alternate ports), and no non-canonical host
     * (`evil.com\.coverartarchive.org`, empty labels) passes either fence;
     * parse_url hands back raw authority text and WHATWG/curl terminate it
     * at a backslash, so the canonical check must precede any suffix test
     * (phlix-musicbrainz-012/033/034).
     *
     * archive.org joins the trust set only because the live CAA shape is a
     * 307 from coverartarchive.org onto archive.org/download/mbid-<mbid>/…
     * and listing image/thumbnails values name archive.org item URLs from
     * the start (phlix-musicbrainz-002: trusting CAA alone broke
     * fetch_album_art on the live service). The path must begin with
     * `/download/mbid-<requested-release-mbid>/`, so a poisoned or
     * confused listing can only ever deliver bytes from the item of the
     * release actually asked for — foreign paths, other releases' items,
     * and lookalikes such as `archive.org.evil.example` all fail, and so do
     * dot-segment paths (`/download/mbid-<bound>/../mbid-<foreign>/x`),
     * which the shared predicate vetoes because libcurl folds those
     * segments out and the wire would name the foreign item (r1-major,
     * phlix-musicbrainz-032). Matching
     * is case-insensitive: MBIDs are hexadecimal and archive.org item
     * slugs are conventionally case-folded.
     */
    private static function isSafeCoverArtUrl(string $url, string $releaseMbid): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !HttpClient::isPinnedHttpsAuthority($parts)) {
            return false;
        }

        $host = strtolower((string)($parts['host'] ?? ''));

        if (HttpClient::hostMatchesTrustedDomain($host, 'coverartarchive.org')) {
            return true;
        }

        $path = isset($parts['path']) ? (string) $parts['path'] : null;

        return self::isArchiveOrgItemOf($host, $path, $releaseMbid);
    }

    /**
     * The archive.org leg of the cover-art trust gate: true only when the
     * host is archive.org or one of its subdomains (item bytes may be
     * served from any data node) AND the path is inside the requested
     * release's item directory `/download/mbid-<releaseMbid>/`. The
     * directory law itself is HttpClient::pathIsArchiveOrgItemOf() — the
     * very predicate the transport fence composes for a bound exchange —
     * so the two fences cannot drift apart on whose item may be dialed
     * (phlix-musicbrainz-032). The MBID_PATTERN belt inside it keeps this
     * helper from ever building a prefix out of a malformed identifier —
     * callers only pass acceptMbid-gated MBIDs today, so the belt is
     * defence-in-depth, not live routing.
     */
    private static function isArchiveOrgItemOf(?string $host, ?string $path, string $releaseMbid): bool
    {
        if ($host === null || $path === null) {
            return false;
        }

        if (!HttpClient::hostMatchesTrustedDomain($host, 'archive.org')) {
            return false;
        }

        return HttpClient::pathIsArchiveOrgItemOf(strtolower($path), $releaseMbid);
    }

    /**
     * Replay gate for a memoized ETag (MBS-18): the same header-safety idiom
     * the settings boundary applies to the User-Agent — no C0/C1 control or
     * DEL characters, and malformed UTF-8 (a preg failure) counts as unsafe,
     * because what cannot be decoded cannot be inspected and must not reach
     * a transport header. An empty value is not replayable either.
     */
    private static function isReplayableEtag(string $etag): bool
    {
        return $etag !== '' && preg_match('/\p{Cc}/u', $etag) === 0;
    }

    /**
     * Narrow a json_decode(..., true) result to an array: an array passes
     * through unchanged, any other shape (scalar, null) collapses to [].
     * No per-key filtering happens here — assoc decode already yields only
     * string|int keys, so the array is returned as-is; row and field shape
     * policing is the job of decodeRows() and the downstream parsers.
     *
     * @return array<array-key, mixed>
     */
    private static function decodeObject(mixed $decoded): array
    {
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Parse a JSON list of entity rows into a trusted list; anything that is
     * not an array of objects drops row-by-row (hostile shapes degrade, they
     * never flow into persistence).
     *
     * musicbrainz-026: the accepted list is additionally capped at
     * MAX_DECODE_ROWS — the byte budget bounds the document, this bounds
     * the row multiplicity every downstream leg walks (selectBestRecording
     * scrubs the whole list per leg). Rows beyond the cap are dropped and
     * the dropped tail is counted and logged once.
     *
     * @return list<array<array-key, mixed>>
     */
    private function decodeRows(mixed $rows): array
    {
        if (!is_array($rows)) {
            return [];
        }

        $list = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $list[] = $row;
            }
        }

        if (count($list) > self::MAX_DECODE_ROWS) {
            $dropped = count($list) - self::MAX_DECODE_ROWS;
            $list = array_slice($list, 0, self::MAX_DECODE_ROWS);
            $this->logger->warning('MusicBrainz: refused oversized row list (decode row cap)', [
                'cap' => self::MAX_DECODE_ROWS,
                'dropped_rows' => $dropped,
            ]);
        }

        return $list;
    }

    /**
     * A resource response is only trusted when its top-level `id` IS the
     * requested MBID — the M-MUSICBRAINZ-18 non-empty-string existence law
     * sharpened to equality (musicbrainz-038): a wrong-entity body (a
     * compromised hop or an upstream error answering with someone else's
     * document) must never be memoized under the requested key nor served
     * to callers; it collapses to null like any other failed exchange
     * (M-MUSICBRAINZ-04). The comparison is case-insensitive because
     * MBID_PATTERN admits both spellings of the same UUID while ws/2
     * answers in canonical lowercase.
     *
     * @param array<array-key, mixed> $response
     */
    private static function hasMatchingEntityId(array $response, string $mbid): bool
    {
        $id = $response['id'] ?? null;

        return is_string($id) && strcasecmp($id, $mbid) === 0;
    }

    /**
     * MBID shape gate (M-MUSICBRAINZ-11): only canonical UUID entity ids may
     * ever be interpolated into a request path. A value carrying `/`, `?`,
     * `#` or any other non-MBID character would rewrite the URL (path escape
     * / query override), so it is refused with a loud log and the transport
     * is NEVER dialed.
     */
    private function acceptMbid(string $kind, string $mbid): bool
    {
        if (preg_match(self::MBID_PATTERN, $mbid) === 1) {
            return true;
        }

        $this->logger->warning('MusicBrainz: refused malformed MBID (transport not dialed)', [
            'kind' => $kind,
            // M-MUSICBRAINZ-40: scrubbed, and kept at this site's own 96-
            // codepoint bound (a valid MBID is 36; the refusal echo is
            // diagnostic context, not a place to replay hostile payloads).
            'mbid' => Log::logSafe($mbid, 96),
        ]);

        return false;
    }

    /**
     * Perform a GET request to the MusicBrainz API.
     *
     * @param string $path API path (e.g., /artist, /release)
     * @param array<string, mixed> $query Query parameters
     *
     * @return array<array-key, mixed> JSON payload as a decoded object;
     *   empty array on any failure (see M-MUSICBRAINZ-04 collapse law).
     */
    private function get(string $path, array $query = []): array
    {
        $url = self::BASE_URL . $path;
        $query['fmt'] = $query['fmt'] ?? 'json';

        try {
            $response = $this->requestCached(
                $url,
                ['User-Agent' => $this->userAgent],
                $query
            );

            // Collapse law (M-MUSICBRAINZ-04): every non-success answer
            // reads as [] — byte-identically before and after the funnel
            // learned to speak (phlix-musicbrainz-007). Transport
            // failures and completed error statuses each leave exactly
            // one warning at requestCached; nothing is logged twice on
            // this path.
            if (!$response->ok() || $response->body === null) {
                return [];
            }

            $data = json_decode($response->body, true, self::JSON_MAX_DEPTH);
            if (!is_array($data)) {
                $this->logger->warning('MusicBrainz: invalid JSON response', [
                    'path' => $path,
                ]);

                return [];
            }

            return self::decodeObject($data);
        } catch (MusicBrainzParkRefusal $refusal) {
            // phlix-musicbrainz-014: the retryable decline is the ONE
            // rate-limit outcome the collapse law must not swallow — the
            // window "stays open, caller should retry later", and the drain
            // honours that with a bounded head-requeue instead of consuming
            // the item into an indistinguishable empty result.
            throw $refusal;
        } catch (\Throwable $e) {
            $this->logger->warning('MusicBrainz: API request failed', [
                'path' => $path,
                // phlix-musicbrainz-031: fence the exception text like the
                // funnel's target/path fields already are.
                'error' => Log::logSafe($e->getMessage()),
            ]);

            return [];
        }
    }

    /**
     * Apply rate limiting to respect MusicBrainz's 1 req/s limit, plus the
     * backoff window a 429/503 opened (M-MUSICBRAINZ-08).
     *
     * [S-mb-009 / musicbrainz-009] The slot ledger is keyed by host: the
     * $hostKey names the service the caller is about to dial, and the
     * reservation bills THAT bucket — on the shared path through the
     * ledger's per-host map, on the per-process path through
     * self::$nextSlotHrMsByHost. A multi-hop artwork walk therefore spends
     * coverartarchive.org's / archive.org's budget instead of
     * musicbrainz.org's, and interleaved API and image legs never starve
     * each other. The backoff window and escalation level stay host-wide
     * on purpose: a 429/503 is a signal against the client's IP, so a
     * throttle learned from any service parks every further dial — the
     * conservative direction.
     *
     * S-mb-002: when a {@see SharedRateLedger} is wired, the slot
     * reservation happens THERE — in one flock-guarded read-modify-write —
     * so the bucket caps the AGGREGATE across every process sharing the
     * file, and a park window opened by any worker is honoured by all of
     * them. Coroutines reserve through the file exactly like processes do:
     * no lock is ever held across a sleep (the transaction closes its
     * handle before returning), so there is no worker-thread pinning to
     * avoid. The per-process statics therefore serve only the two honest
     * fallbacks: a client built with no ledger, and one whose shared file
     * is unreachable — both pace exactly as before.
     *
     * Uses a monotonic clock (hrtime) so a wall-clock adjustment can neither
     * double the pacing nor skip it. Blocking sleep in non-coroutine context,
     * yield in Swoole coroutine context; the seam constructor parameter lets
     * tests observe a park without burning seconds.
     *
     * phlix-musicbrainz-003: a serial non-coroutine caller's pacing park can
     * never exceed one rateLimitDelay (each caller waits its own slot to
     * completion before issuing the next request), so any longer wait under
     * the production sleeper is an open backoff/Retry-After window — exactly
     * the multi-second worker freeze this finding names. Those exchanges are
     * REFUSED (fail fast with the typed {@see MusicBrainzParkRefusal}, which
     * the JSON funnel rethrows rather than collapsing — phlix-musicbrainz-014
     * makes the refusal a RETRYABLE decline the drain honours with a bounded
     * head-requeue) instead of raw-uslept, and a thrown refusal consumes no
     * slot on either path. A
     * refusal the caller CAN honour — a coroutine yield, or a seam-driven
     * park — ends in a dial, so it bills its slot up front: on the shared
     * path inside the same transaction (the ledger's $billRefusal arm), and
     * on the per-process path by the pre-sleep advance below. Without that
     * billing, every actor parked behind one window would wake at its edge
     * and co-fire unbilled (S-mb-002 r1). The caller-facing throw happens
     * before any lock is held across the sleep.
     */
    private function applyRateLimiting(string $hostKey): void
    {
        $now = $this->monotonicMs();

        // S-mb-002, shared path: reserve this host's slot across every
        // process on this machine. The ledger never throws for an I/O
        // reason, so 'unavailable' falls through to the per-process bucket
        // below — degraded pacing, never a hard leg failure. A refusal is
        // thrown only when the blocking production sleeper would freeze
        // the worker outside a coroutine; everywhere else it is honoured
        // by parking to the window edge and dialing, so the reservation is
        // told to bill the refused slot (see the 003 law above).
        if ($this->rateLedger !== null) {
            $honoursRefusal = !($this->usesBlockingDefaultSleeper && !self::inCoroutineContext());

            $outcome = $this->rateLedger->reserveSlotMs(
                $this->rateLimitDelay,
                $now,
                $this->rateLimitDelay,
                $honoursRefusal,
                $hostKey
            );
            if ($outcome['status'] === 'reserved') {
                if ($outcome['waitMs'] > 0) {
                    ($this->sleeper)($outcome['waitMs']);
                }

                return;
            }

            if ($outcome['status'] === 'refused') {
                if (!$honoursRefusal) {
                    // phlix-musicbrainz-014: a refusal is a RETRYABLE
                    // decline, not a failed exchange — it carries the typed
                    // shape so the drain can honour "retry later" with a
                    // bounded head-requeue instead of consuming the item.
                    throw new MusicBrainzParkRefusal(sprintf(
                        'MusicBrainz: backoff park of %dms refused outside coroutine context;'
                        . ' window stays open, caller should retry later',
                        $outcome['waitMs']
                    ));
                }

                // Coroutine (or seam-driven) caller: honour the shared
                // window by yielding through the sleeper. The refusal was
                // billed inside the reservation, so this park's dial owns
                // its slot and the next actor stacks one delay behind it.
                if ($outcome['waitMs'] > 0) {
                    ($this->sleeper)($outcome['waitMs']);
                }

                return;
            }

            // 'unavailable' — the shared file could not be transacted;
            // degrade to the per-process bucket below, never hard-fail.
        }

        // Reserve the slot BEFORE yielding (MBS-1): read-and-advance of
        // this host's process-wide next-award stamp has no yield point
        // between them, so overlapping coroutines each claim a distinct
        // slot and stack rateLimitDelay apart instead of all observing the
        // same stale last-dispatch stamp and co-firing after one sleep.
        // [S-mb-009] The stamp is per host: musicbrainz.org's bucket never
        // waits on a cover-art walk's reservations and vice versa.
        $nextForHost = self::$nextSlotHrMsByHost[$hostKey] ?? null;
        $slot = max($now, $nextForHost ?? $now);

        if (self::$backoffUntilHrMs !== null && self::$backoffUntilHrMs > $slot) {
            $slot = self::$backoffUntilHrMs;
        }

        $waitMs = $slot - $now;

        // [S-musicbrainz-04]: refuse a park beyond slot-normal pacing rather
        // than freezing the worker with raw usleep outside a coroutine. The
        // check is keyed on the production sleeper, so test-owned seams keep
        // observing parks; it runs before the reservation advance, so a
        // refused exchange defers rather than consumes a slot.
        if (
            $waitMs > $this->rateLimitDelay
            && $this->usesBlockingDefaultSleeper
            && !self::inCoroutineContext()
        ) {
            // phlix-musicbrainz-014: typed retryable-decline shape (see the
            // shared-ledger arm above) — the window stays open and the item
            // must be retried, not collapsed away.
            throw new MusicBrainzParkRefusal(sprintf(
                'MusicBrainz: backoff park of %dms refused outside coroutine context;'
                . ' window stays open, caller should retry later',
                $waitMs
            ));
        }

        self::$nextSlotHrMsByHost[$hostKey] = $slot + $this->rateLimitDelay;

        if ($waitMs > 0) {
            ($this->sleeper)($waitMs);
        }
    }
}
