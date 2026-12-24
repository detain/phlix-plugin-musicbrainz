<?php

/**
 * HTTP client with a venue-gated transport: the async leg runs only where
 * the event loop can actually wake its cooperative wait; everywhere else —
 * and on every production https leg — a bounded blocking cURL GET is the
 * transport (registered posture: phlix-server
 * docs/dev/BLOCKING_IO_EXCEPTIONS.md, Exception 21).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugin\MusicBrainz;

/**
 * HTTP client for MusicBrainz / Cover Art Archive requests.
 *
 * In the resident Workerman/Webman worker the plugin runs inside, blocking
 * cURL would stall the entire event loop, so requests aim at the canonical
 * non-blocking cooperative-wait pattern documented in phlix-server/CLAUDE.md
 * — the request is dispatched async and the caller waits until a callback
 * fires. But the mere presence of `Workerman\Http\Client` cannot decide that
 * leg [phlix-musicbrainz-001]: the host composer hard-requires workerman, so
 * the class is ALWAYS loaded in a server process, while the cooperative wait
 * only completes on venues whose runtime drives the coroutine wait, and https
 * exchanges stall after the TLS handshake outright under the
 * `Workerman\Events\Swoole` adapter (the estate event-loop TLS law — host
 * idiom phlix-server src/Common/Http/EventLoopTls.php, in-plugin precedent
 * OMDb's own gate, registered posture phlix-server
 * docs/dev/BLOCKING_IO_EXCEPTIONS.md, Exception 21 — this transport's own
 * entry). Selection is therefore venue-gated by
 * {@see self::selectsAsyncTransport()}: the async leg runs only where the
 * wait can actually wake it; https under the Swoole loop reroutes to the
 * bounded blocking cURL fallback (a stall of at most the request timeout on
 * one worker — the accepted posture Exception 21 registers — beating a
 * request that can never complete); and venues that cannot drive the library at all (plain
 * CLI, PHPUnit) take the blocking fallback too. The async leg still buffers
 * one whole response before its size budget fires — the self-admitted
 * residual documented on {@see self::getAsync()} [phlix-musicbrainz-030].
 *
 * API-layer tests inject their own {@see HttpClientInterface} mock;
 * {@see \Phlix\Tests\Unit\Plugin\MusicBrainz\HttpClientTest} drives the
 * blocking cURL fallback for real over a local `php -S` fixture server
 * (tests/Fixture/transport_router.php), and {@see \Phlix\Tests\Unit\Plugin\MusicBrainz\HttpClientAsyncWaitTest}
 * drives the async leg through its test seams plus the venue gate itself —
 * the suite never dials an external host.
 *
 * Trust fence (MBS-2): get() gates every dialed URL for both transports —
 * https, no userinfo, service hosts only — and follows redirects itself,
 * re-gating each hop.
 *
 * TLS posture (MBS-17): both transports assert peer-chain and peer-name
 * verification explicitly (cURL VERIFYPEER/VERIFYHOST=2; the Workerman
 * client gets an `ssl` stream context with verify_peer/verify_peer_name).
 * SNI follows the URL host on both. The trust store itself is the host's
 * (system CA bundle / php.ini openssl.cafile) — that part is deliberately
 * trust-in-host-defaults.
 *
 * Transport hardening (S-mb-008 bundle): the blocking leg installs
 * CURLOPT_NOSIGNAL so libcurl never re-arranges signal dispositions under
 * the resident worker [musicbrainz-013], a bounded CURLOPT_CONNECTTIMEOUT
 * separate from the total transfer timeout [musicbrainz-024], a TLS 1.2
 * floor (CURLOPT_SSLVERSION, mirrored by the async stream context's
 * crypto_method) [musicbrainz-029], a deterministic direct-dial proxy
 * posture — blank CURLOPT_PROXY, since the async leg carries no proxy
 * support either [musicbrainz-030] — and admits the cleartext-HTTP
 * protocol bit ONLY through the loopback-fixture seam [musicbrainz-034].
 * A nonzero curl_errno is decisive [musicbrainz-008]: a transfer that
 * died is the transport-failure shape regardless of the httpCode the wire
 * had already announced, and a partial WRITEFUNCTION buffer never rides
 * back as a complete 200.
 *
 * Connection reuse (S-mb-025 bundle) [musicbrainz-042]: the blocking leg —
 * the leg production actually runs — keeps ONE cURL handle per origin per
 * process instead of dialing a fresh one per exchange, so the TCP+TLS
 * handshake is paid once per origin and the keep-alive law finally governs
 * the transport that carries the traffic (the async memo that pinned it is
 * the structurally-dead arm for production https). The memo is
 * fork-guarded: an entry built under a different pid is discarded, never
 * driven, and the child rebuilds its own handle. The leg also declares
 * gzip (CURLOPT_ENCODING), which ws/2 and the Cover Art Archive serve;
 * libcurl decodes transparently, so the byte budgets keep counting
 * delivered content.
 *
 * @package Phlix\Plugin\MusicBrainz
 */
final class HttpClient implements HttpClientInterface
{
    private int $timeout;

    /**
     * Factory for the async transport. The production default constructs the
     * host-supplied Workerman client; tests may inject a stand-in (the same
     * seam doctrine as {@see MusicBrainzApi::$sleeper}) so the cooperative
     * leg is exercisable without a resident runtime (M-MUSICBRAINZ-35).
     *
     * @var callable(array<string, mixed>): object
     */
    private $asyncClientFactory;

    /**
     * One sleep step of the cooperative wait's non-coroutine leg. The
     * coroutine venue rendezvouses on the Channel pop instead
     * [musicbrainz-027], so this seam drives only the scripted test door;
     * the default is usleep. The deadline math never trusts it — it is
     * measured on the clock seam below.
     *
     * @var callable(int): void
     */
    private $asyncWaitSleeper;

    /**
     * The cooperative wait's monotonic clock in nanoseconds
     * [musicbrainz-065]: production is hrtime(true), and the deadline is
     * measured through this seam so a test can bound the give-up on the
     * loop's own clock reads instead of on wall-clock scheduling headroom
     * (a loaded bench may delay the loop's next iteration arbitrarily —
     * only the clock the loop reads can prove it gave up on the deadline,
     * never too early and never more than one read late).
     *
     * @var callable(): int
     */
    private $asyncWaitClock;

    /**
     * Transport-layer diagnostic emit seam [phlix-musicbrainz-051]: receives
     * (event, scrubbed context) for async error arrivals and
     * success-callback containment. Production defaults to one error_log
     * line per event; tests inject a recorder. The API layer keeps its own
     * per-request warnings — this seam is the transport's cause identity
     * (which exception class actually fired), the piece the generic
     * status===null failure could never carry.
     *
     * @var callable(string, array<string, string>): void
     */
    private $transportLogSink;

    /**
     * True when the async factory was injected explicitly (test seam): the
     * cooperative leg is then selected without a resident Workerman runtime.
     */
    private bool $asyncSeamInjected;

    /**
     * [S-mb-008] Test seam: recorder for the exact option array the blocking
     * leg hands to curl_setopt_array(), so the transport-hardening floor is
     * pinned by captured-options assertions (no local socket can show
     * NOSIGNAL/CONNECTTIMEOUT/SSLVERSION/PROXY on the wire). Production
     * never installs it; see {@see self::setBlockingOptionsSinkForTesting()}.
     *
     * @var (callable(array<int|string, mixed>): void)|null
     */
    private $blockingOptionsSink = null;

    /**
     * Fixture-only posture: also permit cleartext http to a loopback host
     * (the `php -S` transport fixtures). Production never sets it.
     */
    private bool $allowLoopbackHttp;

    /**
     * Memoized async transport client, keyed by timeout (MBS-13). The timeout
     * is fixed per instance, so one client serves every exchange: keep-alive
     * and TLS sessions are reused instead of rebuilding a client (and its
     * connection pool) per request. Per-exchange state lives in the closure
     * record, never on the client, so an abandoned exchange's late callbacks
     * stay inert on the shared client.
     *
     * [musicbrainz-042 / S-mb-025] This memo documented a keep-alive law the
     * production transport did not obey: under the Swoole loop the async arm
     * is structurally dead for https [phlix-musicbrainz-001], so the reuse it
     * offers never carries the traffic. The blocking leg now keeps its own
     * per-origin handle memo ({@see self::$blockingHandles}) and the law holds
     * on the leg that actually dials.
     *
     * @var array<int, object>
     */
    private array $asyncClients = [];

    /**
     * Memoized blocking cURL handles, keyed by dial origin (scheme://host:port)
     * [musicbrainz-042 / S-mb-025]. One handle per origin per process replaces
     * the fresh curl_init() the leg used to pay for every exchange: libcurl
     * keeps its connection cache ON the handle, so a per-call handle threw the
     * whole TCP+TLS handshake away on each request while the keep-alive law
     * above described a leg production never runs.
     *
     * Safe to reuse because getBlocking() re-installs the ENTIRE option map on
     * every dial — including the body callback, which is now installed
     * unconditionally rather than only in budgeted mode. A memoized handle
     * that carried a previous exchange's closure would otherwise swallow (or
     * misdirect) the next exchange's body, which is why RETURNTRANSFER is no
     * longer the unbudgeted sink: the write callback is the one body sink for
     * every dial, so no per-call state can survive on the shared handle.
     *
     * Fork-safe [S-mb-025 acceptance]: each entry is stamped with the pid that
     * built it, and an entry from a different pid is discarded before use — a
     * forked child never drives its parent's handle (the socket and its TLS
     * session belong to the parent), it builds its own.
     *
     * The key space is bounded by the trust fence, not by caller goodwill:
     * every dialable host is musicbrainz.org / coverartarchive.org /
     * archive.org (apex or true subdomain) or, in fixture posture only, a
     * loopback server — so the memo holds a handful of handles, never an
     * unbounded map.
     *
     * @var array<string, array{0: int|false, 1: \CurlHandle}>
     */
    private array $blockingHandles = [];

    /**
     * @param (callable(array<string, mixed>): object)|null $asyncClientFactory
     *   Test seam for the async transport; production passes nothing.
     * @param (callable(int): void)|null $asyncWaitSleeper
     *   Test seam for the cooperative wait sleep; production passes nothing.
     * @param bool $allowLoopbackHttp
     *   Test seam: admit http://127.0.0.1 / localhost / [::1] fixture targets.
     * @param (callable(string, array<string, string>): void)|null $transportLogSink
     *   Test seam for the async transport's diagnostic line
     *   [phlix-musicbrainz-051]; production passes nothing and gets an
     *   error_log write per event.
     * @param (callable(): int)|null $asyncWaitClock
     *   Test seam for the cooperative wait's monotonic clock in ns
     *   [musicbrainz-065]; production passes nothing and reads hrtime.
     */
    public function __construct(
        int $timeout = 15,
        ?callable $asyncClientFactory = null,
        ?callable $asyncWaitSleeper = null,
        bool $allowLoopbackHttp = false,
        ?callable $transportLogSink = null,
        ?callable $asyncWaitClock = null
    ) {
        $this->timeout = $timeout;
        $this->asyncSeamInjected = $asyncClientFactory !== null;
        $this->allowLoopbackHttp = $allowLoopbackHttp;
        $this->transportLogSink = $transportLogSink
            ?? static function (string $event, array $context): void {
                error_log($event . ' ' . (string) json_encode(
                    $context,
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
                ));
            };
        $this->asyncClientFactory = $asyncClientFactory
            ?? static fn (array $config): object => new \Workerman\Http\Client($config);
        $this->asyncWaitSleeper = $asyncWaitSleeper
            ?? static function (int $microseconds): void {
                usleep($microseconds);
            };
        $this->asyncWaitClock = $asyncWaitClock
            ?? static fn (): int => hrtime(true);
    }

    /**
     * Install a recorder for the exact option array the blocking leg hands
     * to curl_setopt_array() [S-mb-008].
     *
     * @internal Host code must NEVER call this. The transport-hardening
     *           floor (NOSIGNAL, CONNECTTIMEOUT, SSLVERSION, the blank
     *           PROXY, the seam-scoped PROTOCOLS) is not observable over a
     *           local `php -S` socket — the wire cannot show that a signal
     *           disposition was left alone or that a proxy was declined —
     *           so the suite pins each by reading back the options the
     *           transport actually installs. Production passes nothing and
     *           the capture leg is skipped entirely.
     *
     * @param (callable(array<int|string, mixed>): void)|null $sink
     *
     * @return void
     */
    public function setBlockingOptionsSinkForTesting(?callable $sink): void
    {
        $this->blockingOptionsSink = $sink;
    }

    /**
     * {@inheritdoc}
     *
     * Pacing law for this walk [S-mb-009 / musicbrainz-028]: the caller
     * (MusicBrainzApi::requestWithLimiting) has already reserved the ONE
     * slot this request pays for, against the host of the INITIAL target;
     * the redirect hops below are exchanges of that single request, not
     * separately paced ones. That is the stated, accepted shape: the
     * MusicBrainz ws/2 JSON paths do not redirect in practice (the finding
     * measured the live service), so the walk's extra dials are a
     * theoretical exposure, while the cover-art walk that DOES chain
     * hosts in production (CAA → archive.org) is paced hop-by-hop in the
     * API layer — see MusicBrainzApi::fetchImage(). A hop that lands on a
     * different host therefore borrows the initial host's slot; the law is
     * stated at both call sites, and the per-host ledgers
     * (SharedRateLedger::reserveSlotMs + MusicBrainzApi's statics) key
     * every reservation by the dialed host.
     *
     * Binding law [S-mb-021 / phlix-musicbrainz-032]: a caller that knows
     * which release this exchange serves passes
     * {@see self::OPTION_ARCHIVE_ORG_MBID}, and the fence then refuses every
     * archive.org target — initial or hop — outside that release's item
     * directory. That is the same identity the cover-art walk enforces
     * hop-by-hop in the API layer, so a JSON-leg auto-follow can no longer
     * be steered onto someone else's item by a compromised upstream reply.
     */
    public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
    {
        if (count($query) > 0) {
            $url .= '?' . http_build_query($query);
        }

        // MBS-2: the host/scheme fence is transport-independent — it gates
        // every URL either transport dials, the initial target and every
        // redirect hop alike. Neither transport auto-follows: each dials
        // with redirects disabled and this loop re-gates each Location.
        // [S-mb-021 / phlix-musicbrainz-032] One binding for the whole walk:
        // a caller that knows WHICH release this exchange is about names it
        // through OPTION_ARCHIVE_ORG_MBID, and every archive.org target
        // below — the initial dial and each re-gated hop alike — must then
        // sit inside that release's own item directory. Absent, the coarse
        // shape law stands (see ARCHIVE_ORG_HOST).
        $archiveOrgMbid = self::archiveOrgBinding($options);

        if (!$this->isAllowedTarget($url, false, $archiveOrgMbid)) {
            return HttpResponse::failure();
        }

        $follow = self::followsRedirects($options);
        $async = $this->selectsAsyncTransport($url);
        $hops = 0;

        while (true) {
            $response = $async
                ? $this->getAsync($url, $headers, $options)
                : $this->getBlocking($url, $headers, $options);

            $status = $response->status;
            if (!$follow || $status === null || $status < 300 || $status >= 400) {
                return $response;
            }

            $location = $response->headers['location'] ?? '';
            if ($location === '' || $hops >= self::MAX_REDIRECT_HOPS) {
                return $response;
            }

            $next = self::resolveLocation($url, $location);
            // Hops are https-only even in fixture posture: a network-supplied
            // Location may never downgrade the exchange. A refused hop hands
            // the completed 3xx back, undialed.
            if ($next === null || !$this->isAllowedTarget($next, true, $archiveOrgMbid)) {
                return $response;
            }

            // [S-mb-020 / musicbrainz-031] Conditional request headers bind
            // to the validator the ORIGIN that issued them handed out: a hop
            // transition dials a different resource, possibly on a different
            // host, so If-None-Match / If-Modified-Since must never ride
            // across — replaying them asks the new target to revalidate
            // bytes it never issued (and leaks the old ETag to whoever the
            // trust set admitted as a hop). Every other header (UA, Accept)
            // legitimately follows the walk. Stripped at EVERY transition,
            // matched case-insensitively because callers may spell either
            // way.
            foreach (array_keys($headers) as $name) {
                if (
                    strcasecmp((string) $name, 'If-None-Match') === 0
                    || strcasecmp((string) $name, 'If-Modified-Since') === 0
                ) {
                    unset($headers[$name]);
                }
            }

            $url = $next;
            $hops++;
        }
    }

    private const MAX_REDIRECT_HOPS = 3;

    /**
     * [phlix-musicbrainz-035] Count bound on the blocking leg's header
     * collection. The HEADERFUNCTION used to store every distinct lowercased
     * name without limit, so a hostile endpoint could push thousands of
     * distinct header lines into the resident process. Real MusicBrainz /
     * Cover Art Archive / archive.org replies carry well under 20 names, so
     * 64 is generous headroom that only pathological exchanges can reach.
     * Overflow REFUSES the whole exchange (transport-failure shape) rather
     * than silently truncating: a dropped retry-after, etag or location
     * would degrade the pacing and conditional-get laws to theater, and the
     * API layer consumes names beyond the async leg's fixed four (the
     * transport surfaces content-type to callers, pinned by
     * HttpClientTest::testGetWithHeaders), so a whitelist would be a
     * behavior break while a count cap is not. The async leg needs no
     * equivalent bound — it already extracts a fixed four names.
     */
    private const MAX_RESPONSE_HEADERS = 64;

    /**
     * [musicbrainz-010] Length bound on ONE stored header value on the
     * blocking leg. The 035 law capped the SET of names (64) but left each
     * value trim-only and unbounded, so a single trust-set-listed endpoint
     * could hand the resident process one gigantic string per name — and
     * every distinct name the API layer memoizes with an ETag keeps that
     * string alive for the entry's life. Real MusicBrainz / Cover Art
     * Archive / archive.org values (ETags, retry-after, content-type,
     * rate-limit headers) are tens of bytes; 8 KiB is generous headroom that
     * only pathological exchanges reach. Like the name cap, overflow
     * REFUSES the whole exchange rather than silently truncating: a clipped
     * ETag would poison conditional-GET replay and a clipped retry-after
     * would mis-pace, and the memo's byte accounting cannot bill what the
     * transport never bounded.
     */
    private const MAX_RESPONSE_HEADER_VALUE_BYTES = 8192;

    /**
     * [musicbrainz-024] Bound on the CONNECT phase of a blocking-leg dial,
     * in seconds, separate from the total CURLOPT_TIMEOUT. A dual-stack
     * host with a black-holed AAAA (or SYN-silent IPv4) used to burn the
     * whole 15 s transfer budget per attempt, and the redirect walk (≤3)
     * plus the image walk (≤5) multiply that term per item. 5 s is generous
     * for any real MusicBrainz / Cover Art Archive / archive.org peer.
     */
    private const CONNECT_TIMEOUT_SECONDS = 5;

    /**
     * Resolve a Location against the current URL: absolute, protocol-relative
     * or path-absolute. Anything else (path-relative, unparseable) is null.
     *
     * [S-mb-020 / musicbrainz-033] ONE Location grammar for both redirect
     * walks: the JSON walk in get() above AND the API layer's cover-art walk
     * (MusicBrainzApi::nextImageHop) fold through this resolver, so scheme
     * handling is declared exactly once. The scheme arm admits any absolute
     * URL here — including file: and other non-network schemes — because
     * scheme policy is each caller's fence, not the resolver's: the walk
     * above re-gates every hop through isAllowedTarget(), the cover-art walk
     * through isSafeCoverArtUrl(), and both refuse a file: hop (pinned by
     * testFileUrlIsRejectedByProtocolPinning and
     * MusicBrainzApiImageRedirectWalkTest::testFileSchemeRedirectIsRefused).
     * A relative Location can never be dialed raw: unresolvable shapes
     * return null and the caller hands the 3xx back undialed.
     */
    public static function resolveLocation(string $base, string $location): ?string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location) === 1) {
            return $location;
        }

        $parts = parse_url($base);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        if (str_starts_with($location, '//')) {
            return $parts['scheme'] . ':' . $location;
        }

        if (str_starts_with($location, '/')) {
            $port = isset($parts['port']) ? ':' . $parts['port'] : '';

            return $parts['scheme'] . '://' . $parts['host'] . $port . $location;
        }

        return null;
    }

    /**
     * Event-loop adapter class name that the estate TLS stall is pinned to.
     * A plain string [M-OMDB-13 law]: the class is never loaded here, and no
     * workerman dependency enters this plugin's composer graph.
     */
    private const SWOOLE_EVENT_LOOP_CLASS = 'Workerman\Events\Swoole';

    /**
     * Which transport leg get() takes [phlix-musicbrainz-001].
     *
     * The async leg is selected only when it can actually deliver, or when a
     * test forces it through the factory seam. The host hard-requires
     * workerman/http-client, so class existence alone was always true inside
     * a server process — and the old unqualified selection then burned the
     * cooperative wait's full timeout+1s on venues whose sleep tick never
     * yields to the loop, never reaching the blocking fallback.
     */
    private function selectsAsyncTransport(string $url): bool
    {
        if ($this->asyncSeamInjected) {
            // Test-only door (M-MUSICBRAINZ-35): the seam exists to drive the
            // cooperative leg on a bare CI bench; the scripted transport
            // resolves synchronously, so the venue law is moot there.
            return true;
        }

        return class_exists(\Workerman\Http\Client::class)
            && $this->cooperativeWaitCompletes($url);
    }

    /**
     * Whether the cooperative wait can complete on the current venue: the
     * wait suspends on the Channel pop [musicbrainz-027], which only wakes
     * where the runtime drives coroutines — the coroutine-carrying Swoole
     * venue (the wait path's own comment below states the same contract) —
     * and not at all for https exchanges under that adapter, which die in
     * the TLS handshake stall and reroute to the bounded blocking leg.
     */
    private function cooperativeWaitCompletes(string $url): bool
    {
        return self::inCoroutineContext()
            && self::eventLoopClass() === self::SWOOLE_EVENT_LOOP_CLASS
            && !$this->requiresBlockingCurl($url);
    }

    /**
     * In-plugin restatement of the host idiom
     * {@see \Phlix\Common\Http\EventLoopTls::requiresBlockingCurl()} (host
     * source is a READ-ONLY reference for plugins): an https target under the
     * Swoole event-loop adapter must take blocking cURL — client-side TLS
     * stalls after the handshake there (estate event-loop TLS law, [PG-194];
     * registered bounded-stall posture). Detection stays a string compare —
     * the class is never loaded and ext-swoole is never required [M-OMDB-13].
     */
    private function requiresBlockingCurl(string $url): bool
    {
        if (stripos($url, 'https://') !== 0) {
            return false;
        }

        return self::eventLoopClass() === self::SWOOLE_EVENT_LOOP_CLASS;
    }

    /**
     * The resident worker's event-loop adapter, as a normalised string — or
     * '' when no Workerman runtime is present (bare CLI, PHPUnit). A leading
     * backslash (`\Workerman\Events\Swoole`) names the same class; strip it so
     * the comparison cannot be silently bypassed.
     */
    private static function eventLoopClass(): string
    {
        if (!class_exists(\Workerman\Worker::class)) {
            return '';
        }

        return ltrim((string) \Workerman\Worker::$eventLoopClass, '\\');
    }

    /**
     * Whether the caller executes inside a live Swoole coroutine — the only
     * venue whose runtime hooks the wait spin's usleep. Mirrors the check
     * phlix-server centralizes as `Phlix\Common\Runtime\WorkerContext::inCoroutine()`;
     * this plugin does not depend on phlix-server, so it stays local (same
     * idiom as {@see MusicBrainzApi::inCoroutineContext()}, guarded for the
     * extension being absent).
     */
    private static function inCoroutineContext(): bool
    {
        return class_exists(\Swoole\Coroutine::class) && \Swoole\Coroutine::getCid() > 0;
    }

    /**
     * Non-blocking GET via workerman/http-client with a cooperative wait.
     *
     * Redirect fence: `allow_redirects => ['max' => 0]` always asks the
     * library to hand the 3xx itself to the success callback; get() then
     * walks the chain hop by hop, re-gating every Location, unless the
     * caller disabled following (`followRedirects => false`). The library has no
     * body-size option, so an async `maxResponseBytes` budget is enforced
     * from the Content-Length hint first and from the converted body length
     * second — a hostile endpoint can still make the library buffer one
     * response before the refusal fires (the blocking fallback aborts
     * mid-transfer).
     *
     * Callback containment [phlix-musicbrainz-051]: every leg of both async
     * callbacks — the budget check, the body/PSR-7 conversion, the response
     * construction, and an error arrival — is run under a guard. A throw
     * never escapes into the library's dispatch context (whose containment of
     * a userland throw is not contractually clear): the exchange completes
     * exactly once as the classified transport-failure shape, and the cause
     * identity (class + message, through the shared Log fence) is emitted on
     * the transport's own diagnostic line, which the generic
     * status===null reading at the API layer can never carry. Late arrivals
     * on an exchange the caller already gave up on (M-MUSICBRAINZ-35) stay
     * fully inert, logging leg included.
     *
     * Host fence (M-MUSICBRAINZ-41, hoisted by MBS-2): enforced in get()
     * for BOTH transports — see {@see self::isAllowedTarget()}. A refused
     * target returns the transport-failure shape WITHOUT dialing; the API
     * layer's loud transport warning (M-MUSICBRAINZ-38) makes refusals
     * visible rather than silently indistinguishable from a miss.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed> $options
     */
    private function getAsync(string $url, array $headers, array $options): HttpResponse
    {
        $maxResponseBytes = self::responseBudget($options);

        /**
         * One atomic exchange record: completion flag, response value, and
         * the abandonment flag late callbacks check (M-MUSICBRAINZ-35).
         *
         * @var array{done: bool, abandoned: bool, response: HttpResponse} $state
         */
        $state = ['done' => false, 'abandoned' => false, 'response' => HttpResponse::failure()];

        // Redirects are never followed inside the library: get() re-gates
        // every hop, so the library hands each 3xx back (max => 0).
        $request = [
            'method' => 'GET',
            'headers' => $headers,
            'allow_redirects' => ['max' => 0],
        ];

        /** @var \Workerman\Http\Client $client */
        $client = $this->asyncClients[$this->timeout] ??= ($this->asyncClientFactory)([
            'timeout' => $this->timeout,
            // MBS-17: explicit TLS posture on the async transport too.
            'context' => [
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                    'allow_self_signed' => false,
                    // [musicbrainz-029] TLS floor mirrored from the blocking
                    // leg's CURLOPT_SSLVERSION: client-side crypto_method is
                    // a MINIMUM, so TLS 1.3 stays admissible and nothing
                    // below 1.2 is.
                    'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
                ],
            ],
        ]);
        // [musicbrainz-027]: in the admissible venue the rendezvous is a
        // capacity-1 coroutine channel — constructed only inside a live
        // coroutine (Channel's whole API is coroutine-only, SV-0.4) and only
        // where the class actually exists: ext-swoole is absent on CI benches,
        // where the bootstrap's venue double aliases Swoole\Coroutine alone,
        // so the scripted seam drives the sleeper leg below instead.
        $channel = self::inCoroutineContext() && class_exists(\Swoole\Coroutine\Channel::class)
            ? new \Swoole\Coroutine\Channel(1)
            : null;

        $client->request($url, $request + [
            'success' => function ($response) use (&$state, $channel, $maxResponseBytes, $url): void {
                if ($state['abandoned'] || $state['done']) {
                    // Late arrival on an exchange whose caller already gave
                    // up (M-MUSICBRAINZ-35), or that the other callback
                    // already completed [phlix-musicbrainz-051]: inert by
                    // law — never resurrect, never complete twice.
                    unset($response);

                    return;
                }

                try {
                    $status = (int)$response->getStatusCode();
                    $body = ($status >= 200 && $status < 400) ? (string)$response->getBody() : null;
                    $headers = [];
                    foreach (['etag', 'retry-after', 'location', 'content-length'] as $name) {
                        $value = (string)$response->getHeaderLine($name);
                        if ($value !== '') {
                            $headers[$name] = $value;
                        }
                    }

                    $declared = $headers['content-length'] ?? null;
                    if ($maxResponseBytes > 0 && self::overBudget($declared, $body, $maxResponseBytes)) {
                        $state['response'] = HttpResponse::contentTooLarge();
                        $state['done'] = true;
                        $this->signalWait($channel);

                        return;
                    }

                    $state['response'] = new HttpResponse($status, $body, $headers);
                    $state['done'] = true;
                } catch (\Throwable $cause) {
                    // [phlix-musicbrainz-051]: a throw from any conversion
                    // leg used to escape into the library's dispatch
                    // context. It is now contained at the completion seam:
                    // the exchange lands on the shared transport-failure
                    // shape — the same status===null contract the blocking
                    // leg already keeps — and the cause identity surfaces
                    // on the transport's diagnostic line instead of
                    // vanishing.
                    $state['response'] = HttpResponse::failure();
                    $state['done'] = true;
                    $this->reportTransportEvent('MusicBrainz: async success callback threw', $url, $cause);
                }

                $this->signalWait($channel);
            },
            'error' => function ($exception) use (&$state, $channel, $url): void {
                if ($state['abandoned'] || $state['done']) {
                    // Same inertness law as the success leg: a late or
                    // duplicate arrival on a completed exchange changes
                    // nothing, and logs nothing — the caller's own
                    // transport-failure warning already carries the event.
                    unset($exception);

                    return;
                }

                $state['response'] = HttpResponse::failure();
                $state['done'] = true;

                // [phlix-musicbrainz-051]: the transport knows WHICH failure
                // fired (DNS, TLS, reset, timeout — the class is its
                // identity); the generic status===null reading at the API
                // layer cannot recover it. Classify and log instead of
                // dropping the cause.
                $cause = $exception instanceof \Throwable
                    ? $exception
                    : new \RuntimeException('async error callback received a non-throwable cause');
                $this->reportTransportEvent('MusicBrainz: async transport error', $url, $cause);
                $this->signalWait($channel);
            },
        ]);

        // Cooperative wait (M-MUSICBRAINZ-35) — the deadline is ABSOLUTE on
        // the monotonic clock seam the API layer's pacing already uses:
        // counting iterations at a nominal 1 ms made the real wait a function
        // of sleep/wakeup latency — it could run far longer than timeout + 1s
        // in a busy worker (or return early where usleep returns instantly).
        // [musicbrainz-065]: the reads go through the seam so the give-up can
        // be bounded on what the loop itself sees, not on wall-clock
        // scheduling headroom.
        $deadlineNs = ($this->asyncWaitClock)() + ($this->timeout + 1) * 1000000000;

        if ($channel !== null) {
            // [musicbrainz-027] the estate idiom (server AGENTS
            // no-busy-poll law, canonical shape in
            // phlix-server src/Media/Metadata/MetadataHttpClient.php): the
            // completion callbacks push onto the capacity-1 channel and
            // pop() SUSPENDS this coroutine until a push or the deadline —
            // the wait yields to the scheduler instead of hammering it with
            // 1 ms sleeps. The channel is deliberately never closed: an
            // arrival that settles after the pop expired lands on the
            // abandoned exchange's inert callbacks (the $state['abandoned']
            // gate above) and, in the race window between pop's expiry and
            // the abandonment below, on a channel nobody reads — dropped
            // silently, costing nothing.
            $remainingNs = $deadlineNs - ($this->asyncWaitClock)();
            if ($state['done'] === false && $remainingNs > 0) {
                $channel->pop((float) ($remainingNs / 1000000000));
            }
        } else {
            // Non-coroutine leg: reachable only through the scripted test
            // seam door (M-MUSICBRAINZ-35) — the venue gate in
            // {@see self::selectsAsyncTransport()} holds every production
            // dispatch out of here, and a Channel pop outside a coroutine is
            // a false timeout (SV-0.4), so the sleeper seam is what the bench
            // drives the deadline through. The dead-in-production status of
            // this arm is exactly the scope musicbrainz-027 records.
            while ($state['done'] === false && ($this->asyncWaitClock)() < $deadlineNs) {
                ($this->asyncWaitSleeper)(1000);
            }
        }

        if ($state['done'] === false) {
            // Give up on the exchange. The library owns the connection and
            // reaps it when the transfer ends — http-client exposes no
            // per-request cancel — so making the callbacks inert is the
            // full extent of the cancellation; the response value the
            // caller receives is the initial failure either way.
            $state['abandoned'] = true;
        }

        return $state['response'];
    }

    /**
     * Wake the cooperative wait [musicbrainz-027]: one push on the
     * exchange's capacity-1 channel, after the state is already committed —
     * a woken pop always observes the completed exchange. The completion
     * legs are mutually exclusive (the $state['done'] / $state['abandoned']
     * gates above), so the channel is fed at most once per exchange and the
     * push can never block a dispatch context. The emit is best-effort by
     * the same law as {@see self::reportTransportEvent()}: a signal that
     * cannot land (a venue where the push is not coroutine-valid) must never
     * escape into the library's dispatch, and costs at most the pop's own
     * deadline — the response value is already stored when the push is
     * attempted, so the wait simply runs out on the clock instead of losing
     * the exchange.
     */
    private function signalWait(?\Swoole\Coroutine\Channel $channel): void
    {
        if ($channel === null) {
            return;
        }

        try {
            $channel->push(true);
        } catch (\Throwable $signal) {
            unset($signal);
        }
    }

    /**
     * The async transport's diagnostic line [phlix-musicbrainz-051]: one
     * event, the scrubbed dial target, and the cause identity (exception
     * class + message) — every untrusted fragment through the shared Log
     * fence (S-musicbrainz-12) exactly as the API layer's own log sites do.
     * The emit is best-effort by law: the sink is a seam (production writes
     * error_log; a host log path can fail), and a sink throw must never
     * re-open the completion seam this call sits behind — the exchange is
     * already classified and completed when the emit is attempted.
     */
    private function reportTransportEvent(string $event, string $url, \Throwable $cause): void
    {
        $sink = $this->transportLogSink;
        try {
            $sink($event, [
                'target' => Log::logSafe($url),
                'cause' => Log::logSafe(get_class($cause)),
                'error' => Log::logSafe($cause->getMessage()),
            ]);
        } catch (\Throwable $diagnostic) {
            unset($diagnostic);
        }
    }

    /**
     * The blocking transport's diagnostic line [musicbrainz-008]: the same
     * shape as {@see self::reportTransportEvent()} — one event, the scrubbed
     * dial target, and the cause identity — except the blocking cause is a
     * cURL error number and its message rather than a Throwable. Best-effort
     * by the same law: a sink throw never re-opens an exchange this call
     * sits behind; the failure shape is already decided.
     */
    private function reportBlockingTransportError(string $url, int $errno, string $error): void
    {
        $sink = $this->transportLogSink;
        try {
            $sink('MusicBrainz: blocking transport error', [
                'target' => Log::logSafe($url),
                'cause' => Log::logSafe('curl_errno:' . $errno),
                'error' => Log::logSafe($error),
            ]);
        } catch (\Throwable $diagnostic) {
            unset($diagnostic);
        }
    }

    /**
     * Size-budget reading for the async leg: a numeric Content-Length past
     * the budget refuses before the body is even converted, and the converted
     * length is the belt when the hint is absent or lying.
     */
    private static function overBudget(?string $declared, ?string $body, int $budget): bool
    {
        if ($declared !== null && ctype_digit($declared) && (int)$declared > $budget) {
            return true;
        }

        return $body !== null && strlen($body) > $budget;
    }

    /**
     * Fence-option readers (the option bag is mixed by contract): only an
     * explicit false disables auto-follow, and only a positive int sets a
     * byte budget — anything else reads as the default posture. Parsed, not
     * cast.
     *
     * @param array<string, mixed> $options
     */
    private static function followsRedirects(array $options): bool
    {
        return ($options['followRedirects'] ?? true) !== false;
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function responseBudget(array $options): int
    {
        $budget = $options['maxResponseBytes'] ?? 0;

        return is_int($budget) && $budget > 0 ? $budget : 0;
    }

    /**
     * The transport trust set (M-MUSICBRAINZ-41, MBS-2): the two services
     * this plugin speaks to. Subdomains are inside the trust (Cover Art
     * Archive serves images from cover subdomains — the redirect-walk suite
     * pins such a hop as legit); lookalike suffixes are not. The third leg,
     * archive.org, is path-bound and lives beside these consts.
     *
     * @var list<string>
     */
    private const ALLOWED_HOSTS = ['musicbrainz.org', 'coverartarchive.org'];

    /**
     * The path-bound trust leg (phlix-musicbrainz-002): archive.org became a
     * required hop the moment Cover Art Archive started answering its
     * release redirects (and listing image/thumbnails values) with
     * archive.org item URLs — refusing the host outright made cover fetch
     * fail 100% on the live service. The transport therefore admits https
     * archive.org (and subdomains, from any data node) ONLY on the mbid
     * item-download shape below. The transport has no idea WHICH release
     * was asked for, so by default this leg carries the coarse shape law:
     * nothing outside /download/mbid-* is dialable on archive.org, so a
     * confused or poisoned hop can never turn the transport into a
     * general-purpose archive.org fetcher, and lookalike suffixes stay
     * outside the trust. The promise is over the path the socket will
     * name, so dot segments are vetoed on this leg outright (see
     * {@see self::pathIsLiteral()}): a foldable path would match the
     * shape text while dialing something outside it. A caller that DOES
     * know can tighten it: pass
     * {@see self::OPTION_ARCHIVE_ORG_MBID} and the shape law becomes an
     * identity law — the item directory must name that release — which is
     * what the API layer's cover-art gate (MusicBrainzApi::isSafeCoverArtUrl)
     * already enforces on the image walk (phlix-musicbrainz-032).
     */
    private const ARCHIVE_ORG_HOST = 'archive.org';

    /**
     * Transport option [phlix-musicbrainz-032]: the release MBID an
     * archive.org leg must be bound to. When present and well-formed, every
     * archive.org target the fence admits has to sit inside
     * `/download/mbid-<that-mbid>/` — a compromised Cover Art Archive reply
     * can then steer a hop only to the item of the release actually asked
     * for, never to another release's bytes. A malformed value binds
     * NOTHING: the coarse shape law stands, because the option is a
     * tightening, not a second gate the caller has to pass to be served.
     * The value is case-folded like the rest of the leg (MBIDs are
     * hexadecimal and archive.org item slugs are case-folded).
     */
    public const OPTION_ARCHIVE_ORG_MBID = 'archiveOrgReleaseMbid';

    /**
     * Lowercase path prefix of the archive.org leg (see ARCHIVE_ORG_HOST):
     * the item download tree under which Cover Art Archive stores its
     * mbid-<uuid> release items.
     */
    private const ARCHIVE_ORG_DOWNLOAD_PREFIX = '/download/mbid-';

    /**
     * Canonical MusicBrainz entity ID shape (M-MUSICBRAINZ-11): an MBID is
     * always a UUID, so anything else must never be built into an item
     * prefix. Declared on the transport because a release binding is only
     * load-bearing once the fence can tell a real MBID from junk
     * ([S-mb-021 / phlix-musicbrainz-032], see OPTION_ARCHIVE_ORG_MBID);
     * MusicBrainzApi::MBID_PATTERN IS this const, so the API path gate and
     * the transport binding gate read one grammar.
     */
    public const MBID_PATTERN =
        '#^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$#i';

    /**
     * Canonical DNS spelling law (S-musicbrainz-11): the character class
     * [a-z0-9._-] with alphanumeric edges and no empty labels. Rejects the
     * authority-terminator family (backslash, `@`, `%`, space, control
     * bytes, non-ASCII) and the dot-garbage shapes BEFORE any suffix
     * comparison — parse_url hands back the raw authority text, and
     * WHATWG/curl terminate it at characters like a backslash, so
     * `evil.com\.coverartarchive.org` would otherwise suffix-match a
     * trusted domain while the socket dials the attacker's host
     * (phlix-musicbrainz-012).
     */
    public static function isCanonicalHostname(string $host): bool
    {
        if ($host === '' || str_contains($host, '..')) {
            return false;
        }

        return preg_match('/\A[a-z0-9](?:[a-z0-9._-]*[a-z0-9])?\z/', $host) === 1;
    }

    /**
     * The authority half of the fence law, shared by BOTH host fences
     * (S-musicbrainz-11, phlix-musicbrainz-012/033/034): https only, no
     * userinfo in any position, the port pinned to the default — absent or
     * exactly 443, never a smuggled alternate like :25 — and the host a
     * canonically spelled DNS name (lowercase after folding). This
     * transport's isAllowedTarget() and the API layer's cover-art gate
     * (MusicBrainzApi::isSafeCoverArtUrl) both run through here, so the
     * two fences cannot drift apart on authority shape.
     *
     * @param array<string, int|string> $parts parse_url() output of a dial target
     */
    public static function isPinnedHttpsAuthority(array $parts): bool
    {
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        if (($parts['scheme'] ?? '') !== 'https') {
            return false;
        }

        if (($parts['port'] ?? 443) !== 443) {
            return false;
        }

        return self::isCanonicalHostname(strtolower((string)($parts['host'] ?? '')));
    }

    /**
     * Exact host or a TRUE subdomain of one trusted domain: the suffix arm
     * carries its own dot, so containment lookalikes like
     * `coverartarchive.org.evil.example` fail, and non-canonical hosts
     * never reach this comparison at all (the caller must run
     * {@see self::isPinnedHttpsAuthority()} first).
     */
    public static function hostMatchesTrustedDomain(string $host, string $trusted): bool
    {
        return $host === $trusted || str_ends_with($host, '.' . $trusted);
    }

    /**
     * Parse a dial target into "may we touch the network for this": a
     * pinned https authority — no userinfo in any position, port 443
     * present-or-absent, canonically spelled host (see
     * {@see self::isPinnedHttpsAuthority()}) — whose host sits exactly on
     * the trust set or as a true subdomain of it — archive.org excepted,
     * which is admitted only on its mbid item-download shape (see
     * ARCHIVE_ORG_HOST). An unparseable URL is illegal — refuse. In the
     * fixture posture ($allowLoopbackHttp, never production) an initial
     * (non-hop) target may additionally be http to a loopback host.
     *
     * @param string|null $archiveOrgMbid Release MBID the archive.org leg is
     *   bound to (see OPTION_ARCHIVE_ORG_MBID); null leaves the coarse shape
     *   law in force.
     */
    private function isAllowedTarget(string $url, bool $isHop, ?string $archiveOrgMbid = null): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $scheme = $parts['scheme'] ?? '';
        $host = strtolower($parts['host'] ?? '');
        if ($host === '') {
            return false;
        }

        if (
            !$isHop
            && $this->allowLoopbackHttp
            && in_array($scheme, ['http', 'https'], true)
            && in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true)
        ) {
            return true;
        }

        if ($scheme !== 'https') {
            return false;
        }

        // S-musicbrainz-11 (phlix-musicbrainz-012/033): the canonical
        // authority pin runs BEFORE the trust-set comparison — the raw
        // suffix test alone let backslash-authority smuggles and off-port
        // dials through. The API-side cover-art gate composes the very
        // same law, so the two fences answer alike on every probe.
        if (!self::isPinnedHttpsAuthority($parts)) {
            return false;
        }

        foreach (self::ALLOWED_HOSTS as $allowed) {
            if (self::hostMatchesTrustedDomain($host, $allowed)) {
                return true;
            }
        }

        if (self::hostMatchesTrustedDomain($host, self::ARCHIVE_ORG_HOST)) {
            $path = strtolower((string)($parts['path'] ?? ''));

            // [S-mb-021 / phlix-musicbrainz-032] The dot-segment veto binds
            // BOTH arms below: a path carrying a dot segment is one string
            // to the fence and a DIFFERENT one on the wire once libcurl
            // folds the segment out (see {@see self::pathIsLiteral()}), so
            // no prefix test can hold for it — neither the coarse promise
            // ("nothing outside /download/mbid-* is dialable on archive.org")
            // nor the identity promise below survives the fold.
            if (!self::pathIsLiteral($path)) {
                return false;
            }

            // [S-mb-021 / phlix-musicbrainz-032] A supplied binding turns the
            // coarse shape law into an identity law: the hop may name any
            // item of THIS release, and no other release's. Without a
            // binding the transport cannot know whose item is legitimate, so
            // the shape law stands — and the API layer's cover-art gate
            // still binds every image hop exactly.
            if ($archiveOrgMbid !== null) {
                return self::pathIsArchiveOrgItemOf($path, $archiveOrgMbid);
            }

            return str_starts_with($path, self::ARCHIVE_ORG_DOWNLOAD_PREFIX);
        }

        return false;
    }

    /**
     * The archive.org item-directory law, declared ONCE for both fences
     * (phlix-musicbrainz-032): a lowercased parse_url path is an item of
     * $releaseMbid only when it begins with
     * `/download/mbid-<releaseMbid>/` AND carries no dot segment (see
     * {@see self::pathIsLiteral()}). A malformed MBID matches nothing —
     * no prefix is ever built out of a junk identifier.
     * `MusicBrainzApi::isArchiveOrgItemOf()` composes this same predicate,
     * so the transport fence and the cover-art gate cannot drift apart on
     * the leg that decides whose bytes may be dialed.
     *
     * @param string $lowercasePath lowercased path component of the target
     * @param string $releaseMbid   the release the leg must belong to
     */
    public static function pathIsArchiveOrgItemOf(string $lowercasePath, string $releaseMbid): bool
    {
        if (preg_match(self::MBID_PATTERN, $releaseMbid) !== 1) {
            return false;
        }

        if (!self::pathIsLiteral($lowercasePath)) {
            return false;
        }

        $itemPrefix = self::ARCHIVE_ORG_DOWNLOAD_PREFIX . strtolower($releaseMbid) . '/';

        return str_starts_with($lowercasePath, $itemPrefix);
    }

    /**
     * The dot-segment veto on the archive.org legs [S-mb-021 / r1-major]:
     * a lowercased path is legal for any prefix test only when no segment
     * of it is `.` or `..`, spelled raw or percent-folded (`%2e`, `%2f`).
     * libcurl removes dot segments from the URL path before the request
     * line goes out (no CURLOPT_PATH_AS_IS is installed anywhere in src/),
     * and a receiving server may decode `%2e`/`%2f` and fold again — so a
     * path that still carries a dot segment after parse_url names the
     * fence one resource while the socket dials ANOTHER:
     * `/download/mbid-<bound>/../mbid-<foreign>/x` matched the bound item
     * prefix as raw text and was received by the server as
     * `/download/mbid-<foreign>/x`. No prefix comparison can hold over a
     * foldable string, so the foldable shapes are refused at the fence
     * itself — that makes the fenced string and the dialed resource
     * identical, the same guarantee CURLOPT_PATH_AS_IS would give, taken
     * once at the predicate both walks fold onto instead of at the socket
     * of one leg.
     *
     * @param string $lowercasePath lowercased path component of the target
     */
    public static function pathIsLiteral(string $lowercasePath): bool
    {
        // Fold the two percent-encodings a receiving server decodes back
        // into the characters that make a segment foldable. Callers pass
        // the path already lowercased, which covers %2E/%2F spellings.
        $decoded = str_replace(['%2e', '%2f'], ['.', '/'], $lowercasePath);

        foreach (explode('/', $decoded) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * Read the optional release binding out of the transport option bag
     * (OPTION_ARCHIVE_ORG_MBID). Only a well-formed MBID string binds: any
     * other value — absent, junk, wrong type — yields null and leaves the
     * coarse shape law in force. The option can only ever TIGHTEN the
     * fence, never open it.
     *
     * @param array<string, mixed> $options
     */
    private static function archiveOrgBinding(array $options): ?string
    {
        $mbid = $options[self::OPTION_ARCHIVE_ORG_MBID] ?? null;

        return is_string($mbid) && preg_match(self::MBID_PATTERN, $mbid) === 1
            ? $mbid
            : null;
    }

    /**
     * Blocking cURL GET — the transport on every production leg.
     *
     * NOT a CLI/test-only arm [phlix-musicbrainz-001/-005]: under the
     * production venue (https + `Workerman\Events\Swoole`) the async arm is
     * structurally dead (EventLoopTls TLS law, Exception 2's reason), so
     * this leg carries 100% of enrichment traffic; plain CLI / PHPUnit
     * venues take it too, for the different reason that no loop there can
     * drive the async wait. Its stall is the registered accepted posture:
     * phlix-server docs/dev/BLOCKING_IO_EXCEPTIONS.md Exception 21 (bound:
     * `CURLOPT_TIMEOUT`, the constructor default 15 s, measured firing).
     *
     * Carries the HTTP status and the rate-limiting/conditional-headers
     * upstream; bodies are returned only for 2xx-3xx exchanges.
     *
     * The handle is memoized per origin for the life of the process
     * [musicbrainz-042 / S-mb-025] — see {@see self::$blockingHandles} for why
     * that is safe to reuse and how the fork shape is guarded — and every
     * exchange declares gzip through CURLOPT_ENCODING. Because the memo
     * survives one call, the whole option map (body callback included) is
     * re-installed on each dial: nothing per-exchange may live on the handle
     * between calls.
     *
     * A nonzero curl_errno after the transfer is decisive [musicbrainz-008]:
     * the exchange never completed whatever status the wire had already
     * announced, so it yields the transport-failure shape — with the cause
     * on the transport's own diagnostic line, symmetric with the async leg
     * [phlix-musicbrainz-051] — never a status-carrying response, and never
     * a partially delivered WRITEFUNCTION buffer as a complete 200.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed> $options
     */
    private function getBlocking(string $url, array $headers, array $options): HttpResponse
    {
        // Fail-loud guard at the transport boundary: an empty URL is never a
        // legal request, and the early exit also pins the non-empty-string
        // shape curl_setopt_array's option-map contract requires (no baseline
        // entry for it, M-MUSICBRAINZ-21).
        if ($url === '') {
            return HttpResponse::failure();
        }

        // [musicbrainz-042 / S-mb-025] The handle comes from the per-origin
        // memo, not from a fresh curl_init(): libcurl's connection cache lives
        // on the handle, so reusing it is what makes the keep-alive and
        // TLS-session reuse the async memo has always documented real on the
        // leg production actually dials. An unparseable URL has no origin to
        // key on and is refused here, before any socket work.
        $origin = self::originKey($url);
        if ($origin === null) {
            return HttpResponse::failure();
        }

        $ch = $this->memoBlockingHandle($origin);
        if ($ch === null) {
            return HttpResponse::failure();
        }

        /** @var array<string, string> $responseHeaders */
        $responseHeaders = [];
        // [phlix-musicbrainz-035] + [musicbrainz-010] Set when the exchange
        // tried to carry more distinct header names than the boundary cap
        // admits, or a single value longer than the per-value cap admits;
        // checked after the transfer, where it refuses the response outright.
        $headerOverflow = false;
        // A blank User-Agent would violate the MusicBrainz etiquette contract
        // AND curl_setopt_array's non-empty-string option shape; the
        // single-source identity below keeps the request legal
        // (M-MUSICBRAINZ-09/19/21). The UA is removed from the custom-header
        // map because curl sends explicit header lines INSTEAD of
        // CURLOPT_USERAGENT — an empty "User-Agent:" line would win on the
        // wire and the fallback would be a lie (proved by
        // MusicBrainzUserAgentTest against a live local socket).
        $userAgent = $headers['User-Agent'] ?? '';
        if ($userAgent === '') {
            $userAgent = MusicBrainzSettings::DEFAULT_USER_AGENT;
        }
        unset($headers['User-Agent']);

        $maxResponseBytes = self::responseBudget($options);

        $body = '';
        $tooLarge = false;
        $curlOptions = [
            CURLOPT_URL => $url,
            // [musicbrainz-042 / S-mb-025] No CURLOPT_RETURNTRANSFER: the
            // write callback below is the body sink for EVERY dial, budgeted
            // or not. That is what makes a memoized handle safe to reuse — the
            // alternative left the unbudgeted leg reading its body out of
            // curl_exec()'s return value, so a stale callback installed by a
            // previous budgeted exchange would silently steal the next
            // exchange's bytes.
            CURLOPT_TIMEOUT => $this->timeout,
            // [musicbrainz-013] Without this, libcurl installs SIGALRM-based
            // DNS/alarm timeouts: a resident Workerman/Swoole worker owns its
            // signal dispositions and the transfer must not re-arrange them
            // underneath it. All timeouts here stay alarm-free. (The stub
            // types this option as bool; true is curl's 1.)
            CURLOPT_NOSIGNAL => true,
            // [musicbrainz-024] The connect phase gets its own bound — see
            // the constant's docblock.
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            // Never let a URL (or a redirect chain) cross into file://,
            // gopher:// or any other protocol handler libcurl offers beyond
            // HTTP(S), and pin REDIRECT targets to HTTPS outright: a
            // network-supplied Location may not downgrade a secured exchange
            // to plain http (the cover-art walk re-gates hops itself; every
            // other caller rides this floor too). [musicbrainz-034] The
            // cleartext-HTTP bit is seam-scoped: it exists ONLY for the
            // loopback `php -S` fixtures ($allowLoopbackHttp, never set in
            // production), so the protocol set the transport actually
            // installs matches the trust fence one layer up instead of
            // admitting the very scheme the security story forbids.
            CURLOPT_PROTOCOLS => $this->allowLoopbackHttp
                ? CURLPROTO_HTTPS | CURLPROTO_HTTP
                : CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            // get() follows hop by hop and re-gates each Location (MBS-2).
            CURLOPT_FOLLOWLOCATION => false,
            // MBS-17: assert the TLS posture explicitly instead of leaning
            // on host php.ini / libcurl defaults — verify the chain and the
            // certificate name (SNI is derived from the URL host by libcurl).
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // [musicbrainz-029] TLS 1.2 floor: the constant is a MINIMUM in
            // libcurl semantics ("TLS 1.2 or later"), so the maximum stays
            // at the platform default and TLS 1.3 is still negotiable.
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
            // [musicbrainz-030] Deterministic proxy posture: the async leg
            // has no proxy support at all, so a blocking leg that silently
            // inherited http_proxy/https_proxy from the environment would
            // make the dial path venue-dependent. Both legs now always dial
            // direct — the blank string is libcurl's explicit "no proxy,
            // ignore the environment".
            CURLOPT_PROXY => '',
            CURLOPT_HTTPHEADER => $this->buildHeaders($headers),
            CURLOPT_USERAGENT => $userAgent,
            // [musicbrainz-042 / S-mb-025] Ask for the compression ws/2 and
            // the Cover Art Archive already serve: the JSON payloads are
            // repetitive text and album art is a bitmap, so the win is
            // bandwidth and time-to-first-byte, not correctness. libcurl
            // sends "Accept-Encoding: gzip" and decodes transparently, so
            // every byte budget in this file keeps counting DELIVERED content
            // — the wire length never reaches the accounting. Without this
            // option libcurl advertises NOTHING (measured: no Accept-Encoding
            // line reaches the server at all), which is how a transport that
            // never declines to decode still declined to be offered a
            // compressed body.
            CURLOPT_ENCODING => 'gzip',
            CURLOPT_HEADERFUNCTION => static function (
                $handle,
                string $header
            ) use (
                &$responseHeaders,
                &$headerOverflow
            ): int {
                $line = trim($header);
                if ($line !== '' && str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $lower = strtolower(trim($name));
                    $value = trim($value);
                    // [phlix-musicbrainz-035] Boundary cap on inbound volume:
                    // a repeated name still overwrites in place (bounded by
                    // the name set), but a NEW name past the cap marks the
                    // exchange refused instead of growing the resident map.
                    // [musicbrainz-010] The same refusal law now bounds one
                    // value's length: an over-cap value is never stored (not
                    // even clipped) and condemns the exchange.
                    $known = array_key_exists($lower, $responseHeaders);
                    if (strlen($value) > self::MAX_RESPONSE_HEADER_VALUE_BYTES) {
                        $headerOverflow = true;
                    } elseif ($known || count($responseHeaders) < self::MAX_RESPONSE_HEADERS) {
                        $responseHeaders[$lower] = $value;
                    } else {
                        $headerOverflow = true;
                    }
                }

                return strlen($header);
            },
        ];

        // The body sink, installed on EVERY dial [S-mb-025]: a memoized handle
        // must never carry the previous exchange's callback into the next one,
        // so there is exactly one place a body is written and it is re-bound
        // per call. With a byte budget the accumulation is capped — the chunk
        // that would cross it aborts the transfer outright (returning a short
        // count is curl's WRITEFUNCTION abort); without one the callback is a
        // plain accumulator, which is what RETURNTRANSFER used to do.
        $curlOptions[CURLOPT_WRITEFUNCTION] = static function (
            $handle,
            string $chunk
        ) use (
            &$body,
            &$tooLarge,
            $maxResponseBytes
        ): int {
            if ($maxResponseBytes > 0 && strlen($body) + strlen($chunk) > $maxResponseBytes) {
                $tooLarge = true;

                return 0;
            }

            $body .= $chunk;

            return strlen($chunk);
        };

        if ($this->blockingOptionsSink !== null) {
            // [S-mb-008] Test seam: capture the exact option array handed to
            // curl_setopt_array() — the hardening floor is pinned by reading
            // back what the transport installs, not by wire behavior that
            // cannot observe it.
            ($this->blockingOptionsSink)($curlOptions);
        }

        curl_setopt_array($ch, $curlOptions);

        $completed = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);

        // [S-mb-025 r2] Detach the accumulator from the memoized handle on
        // EVERY post-exec path, before any branch returns: the write callback
        // installed above captures &$body by reference and libcurl keeps it on
        // the handle until the next dial re-installs one, so without this the
        // last exchange's body stayed resident in the worker for the life of
        // the client — one gigantic string per origin, uncounted by the memo
        // accounting this file governs (the hazard :402 and :1441 name for
        // headers, now measured on the body leg). The response is built from
        // $delivered, which copy-on-write SHARES the string with $body only
        // until this rebinding: resetting $body to '' releases the big string
        // as soon as the caller drops the response, and the closure still
        // parked on the handle points at an empty slot.
        $delivered = $body;
        $body = '';

        if ($tooLarge) {
            // Our own abort left the socket mid-transfer: the connection is
            // not a known-good one to hand the next exchange.
            $this->forgetBlockingHandle($origin);

            return HttpResponse::contentTooLarge();
        }

        if ($errno !== 0) {
            // [musicbrainz-008] A nonzero curl_errno means the exchange
            // NEVER COMPLETED — whatever httpCode the wire had already
            // announced. Before this law, a transfer that died after the
            // status line surfaced as HttpResponse(200, null) whose ok()
            // reads TRUE (silent per-item loss, no log line), and in
            // WRITEFUNCTION mode the partially delivered buffer rode back
            // as a complete 200 (a truncated cover persisted as if intact).
            // The deliberate budget abort above is exempt: that refusal is
            // our own, already classified as contentTooLarge. Everything
            // else dies here, as the transport-failure shape, with the
            // cause identity on the transport's diagnostic line — the
            // symmetric posture the async leg keeps [phlix-musicbrainz-051].
            //
            // [S-mb-025] The memo entry goes with it: a handle whose transfer
            // died has an unknown connection state, and the whole point of the
            // reuse is to keep GOOD handshakes, not to launder a broken one.
            // The next dial builds a fresh handle.
            $this->forgetBlockingHandle($origin);
            $this->reportBlockingTransportError($url, $errno, (string) curl_error($ch));

            return HttpResponse::failure();
        }

        if ($headerOverflow) {
            // [phlix-musicbrainz-035] + [musicbrainz-010] An endpoint that
            // tried to carry more distinct header names than the boundary
            // cap admits, or a value past the per-value cap, is refused
            // whole, in the transport-failure shape: a silently truncated
            // header set could drop retry-after, etag or location and turn
            // the pacing and conditional-get laws into theater, and an
            // unbounded value would let one reply inflate the resident
            // process past every memo accounting above it.
            return HttpResponse::failure();
        }

        // The body is the accumulator, never curl_exec()'s return value
        // [S-mb-025]: the write callback is installed on every dial, so a
        // completed transfer returns true here and the bytes live in
        // $delivered — the detached snapshot of the accumulator taken above,
        // not $body itself, which the memoized handle's parked callback still
        // references. $completed staying anything else is a transfer that did
        // not deliver the shape we asked for — the same refusal the old
        // `!is_string()` guard made when RETURNTRANSFER was the unbudgeted
        // sink.
        if ($completed !== true || $httpCode >= 400) {
            return new HttpResponse($httpCode > 0 ? $httpCode : null, null, $responseHeaders);
        }

        return new HttpResponse($httpCode, $delivered, $responseHeaders);
    }

    /**
     * The memo key for a dial: its origin (scheme://host:port, host
     * lower-cased) [musicbrainz-042 / S-mb-025].
     *
     * Keep-alive is an ORIGIN law — libcurl never reuses a connection across
     * hosts or ports — so the origin is exactly the right granularity, and
     * nothing coarser is safe: two URLs that share a path on different hosts
     * must not share a handle. A URL with no host (or an unparseable one) has
     * no origin to key on and no legal dial either; the caller refuses it.
     * The path and query are deliberately absent from the key: they change per
     * request and are re-set on the handle every call.
     */
    private static function originKey(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return null;
        }

        $scheme = $parts['scheme'] ?? null;
        $host = $parts['host'] ?? null;
        if (!is_string($scheme) || $scheme === '' || !is_string($host) || $host === '') {
            return null;
        }

        $port = $parts['port'] ?? null;

        return strtolower($scheme) . '://' . strtolower($host)
            . (is_int($port) ? ':' . $port : '');
    }

    /**
     * Take the memoized handle for an origin, building one when the memo has
     * no live entry [musicbrainz-042 / S-mb-025].
     *
     * Fork law: an entry stamped with a pid other than the caller's is
     * discarded before use, never driven. A forked child inherits the PARENT's
     * socket — writing to it interleaves two processes' HTTP on one
     * connection, and the TLS session belongs to the parent's libcurl state —
     * so the child's first dial rebuilds its own handle. The discarded entry
     * is dropped, and dropping the last reference IS the release: PHP 8 frees
     * a CurlHandle when its last reference goes (the repo retired
     * `curl_close()` as a no-op in `1fd6beb`), so the child releases ONLY its
     * own reference — the parent's descriptor is a dup of the same open file
     * description and keeps the parent's connection alive regardless.
     */
    private function memoBlockingHandle(string $origin): ?\CurlHandle
    {
        $pid = getmypid();
        $entry = $this->blockingHandles[$origin] ?? null;

        if ($entry !== null) {
            if ($entry[0] === $pid) {
                return $entry[1];
            }

            unset($this->blockingHandles[$origin]);
        }

        $handle = curl_init();
        if ($handle === false) {
            return null;
        }

        $this->blockingHandles[$origin] = [$pid, $handle];

        return $handle;
    }

    /**
     * Drop an origin's memoized handle after a transfer that left the
     * connection's state unknown [S-mb-025]. The next dial rebuilds.
     */
    private function forgetBlockingHandle(string $origin): void
    {
        unset($this->blockingHandles[$origin]);
    }

    /**
     * Build headers array for cURL.
     *
     * [S-mb-020 / musicbrainz-039] CRLF belt: a header name or value
     * carrying CR/LF is the header-injection primitive — libcurl passes
     * CURLOPT_HTTPHEADER lines to the socket nearly verbatim, so one
     * embedded "\r\n" forges an extra request line or splits the response.
     * The conditional-replay path already re-gates memoized ETags
     * (MBS-18), but that law guards ONE route into the header set; this
     * guards the wire itself, so NO caller — API layer, plugin config, or
     * a future one — can smuggle a line break past the transport. Refusal
     * is loud (throw), not silent: a header that cannot be sent is a
     * programming error at the boundary, and dropping it quietly would
     * turn a probe into a missing-ETag bug. The message names no header
     * content: the offending value is exactly the bytes we refuse to
     * reproduce anywhere.
     *
     * @param array<string, string> $headers
     *
     * @return array<int, string>
     *
     * @throws \RuntimeException if any name or value contains CR or LF
     */
    private function buildHeaders(array $headers): array
    {
        $result = [];
        foreach ($headers as $key => $value) {
            if (preg_match('/[\r\n]/', (string) $key) === 1 || preg_match('/[\r\n]/', $value) === 1) {
                throw new \RuntimeException(
                    'MusicBrainz transport: header name or value contains a CR/LF byte; refusing to send.'
                );
            }

            $result[] = "{$key}: {$value}";
        }

        return $result;
    }
}
