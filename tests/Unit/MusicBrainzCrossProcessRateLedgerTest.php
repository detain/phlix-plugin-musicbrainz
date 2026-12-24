<?php

/**
 * Cross-process rate limiting (S-mb-002 / M-MUSICBRAINZ-10): the shared
 * token bucket caps the AGGREGATE rate across contending actors, a 429
 * park learned by one worker is observed by the rest, and the class
 * docblock states the enforced venue law — pinned through a real lock
 * file in scratch, including a real second OS process.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use Phlix\Plugin\MusicBrainz\HttpClient;
use Phlix\Plugin\MusicBrainz\HttpClientInterface;
use Phlix\Plugin\MusicBrainz\HttpResponse;
use Phlix\Plugin\MusicBrainz\MusicBrainzApi;
use Phlix\Plugin\MusicBrainz\MusicBrainzPlugin;
use Phlix\Plugin\MusicBrainz\SharedRateLedger;
use PHPUnit\Framework\TestCase;

final class MusicBrainzCrossProcessRateLedgerTest extends TestCase
{
    private const VALID_UA = 'PhlixTest/1.0 (https://example.com/contact)';

    /** Fake monotonic millisecond clock shared by every actor in one test. */
    public int $now = 1000000;

    /** @var list<int> sleeper-seam capture (also advances $now: the park elapses) */
    public array $slept = [];

    /** @var list<string> dial capture */
    public array $dialed = [];

    private string $scratchDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        MusicBrainzApi::clearProcessState();
        $this->now = 1000000;
        $this->slept = [];
        $this->dialed = [];
        $this->scratchDir = sys_get_temp_dir() . '/mb-smb002-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->scratchDir, 0o700, true), 'scratch dir for the lock fixtures');
    }

    protected function tearDown(): void
    {
        MusicBrainzApi::setDefaultRateLedgerPathForTesting(null);
        MusicBrainzApi::clearProcessState();
        foreach (glob($this->scratchDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->scratchDir);
        parent::tearDown();
    }

    private function ledger(string $name = 'rate.json'): SharedRateLedger
    {
        return new SharedRateLedger($this->scratchDir . '/' . $name);
    }

    /**
     * One contending actor: a real MusicBrainzApi paced through the given
     * ledger (null = per-process fallback), driven by the shared fake clock.
     * The sleeper seam ADVANCES that clock by the parked milliseconds, so
     * the actors model real elapsed pacing instead of co-firing.
     *
     * Pass $advanceClock = false for the true-simultaneity shape: every
     * actor then reserves at the SAME wall instant (nothing the sleeper
     * yields moves the shared clock), which is exactly what the billed-
     * refusal law must survive — parked actors must stack, not co-fire.
     *
     * @param \Closure(int $dialIndex): HttpResponse $responder
     */
    private function actor(?SharedRateLedger $ledger, int $delayMs, \Closure $responder, bool $advanceClock = true): MusicBrainzApi
    {
        $test = $this;
        $client = new class ($responder, $test) implements HttpClientInterface {
            public function __construct(private \Closure $responder, private MusicBrainzCrossProcessRateLedgerTest $test)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->test->dialed[] = $url;

                return ($this->responder)(count($this->test->dialed));
            }
        };

        return new MusicBrainzApi(
            $client,
            self::VALID_UA,
            $delayMs,
            null,
            function (int $ms) use ($test, $advanceClock): void {
                $test->slept[] = $ms;
                if ($advanceClock) {
                    $test->now += $ms;
                }
            },
            static fn (): int => $test->now,
            $ledger
        );
    }

    /** @return \Closure(int): HttpResponse */
    private static function alwaysOk(): \Closure
    {
        return static fn (int $n): HttpResponse => HttpResponse::fromBody('{"artists":[]}');
    }

    /**
     * [S-mb-009] The next-slot stamp of ONE host's shared bucket, read
     * through the state snapshot.
     */
    private static function bucketMs(SharedRateLedger $ledger, string $host): int
    {
        $state = $ledger->stateForTesting();

        return $state['buckets'][$host]['nextSlotMs'] ?? 0;
    }

    /**
     * Seed the state file in the per-host bucket shape (the S-mb-009
     * successor of the old single-stamp seeding these pins used).
     */
    private function seedBuckets(
        SharedRateLedger $ledger,
        string $host,
        int $nextSlotMs,
        int $backoffUntilMs,
        int $backoffLevel
    ): void {
        file_put_contents(
            $ledger->statePath(),
            (string) json_encode([
                'buckets' => [$host => ['nextSlotMs' => $nextSlotMs]],
                'backoffUntilMs' => $backoffUntilMs,
                'backoffLevel' => $backoffLevel,
            ])
        );
    }

    // ---------------------------------------------------------------------
    // Acceptance arm 1: with N processes contending, the shared bucket caps
    // the aggregate to the configured rate.
    // ---------------------------------------------------------------------

    public function testSharedBucketCapsTwoActorsToOneSlotPerDelay(): void
    {
        $ledger = $this->ledger();
        $actorA = $this->actor($ledger, 1000, self::alwaysOk());
        $actorB = $this->actor($ledger, 1000, self::alwaysOk());

        $actorA->searchArtists('one');
        self::assertSame([], $this->slept, 'The first award cannot wait on itself.');
        self::assertSame(1001000, self::bucketMs($ledger, 'musicbrainz.org'));

        // B must stack one full delay behind A's award — across actors.
        $actorB->searchArtists('two');
        self::assertSame([1000], $this->slept, 'Second actor pays the shared slot spacing.');
        self::assertSame(1002000, self::bucketMs($ledger, 'musicbrainz.org'));

        // A's next request stacks behind B's, not behind its own last one.
        $actorA->searchArtists('three');
        self::assertSame([1000, 1000], $this->slept);
        self::assertCount(3, $this->dialed, 'Every actor still gets its exchange — capped, not starved.');
        self::assertSame(1003000, self::bucketMs($ledger, 'musicbrainz.org'));
    }

    public function testLedgerlessActorKeepsThePerProcessBucket(): void
    {
        // Honest fallback law: no ledger (or an unreachable file) paces
        // exactly as before, per-process — never a hard leg failure.
        $actor = $this->actor(null, 1000, self::alwaysOk());
        $actor->searchArtists('one');
        $actor->searchArtists('two');
        self::assertSame([1000], $this->slept, 'Per-process spacing still applies without a file.');
        self::assertFileDoesNotExist($this->scratchDir . '/rate.json', 'No file, no shared state.');
    }

    public function testUnreachableLedgerFileDegradesToPerProcessPacing(): void
    {
        // Parent directory does not exist: every transaction reports
        // unavailable, and the client falls through to its statics.
        $broken = new SharedRateLedger($this->scratchDir . '/nope/deep/rate.json');
        self::assertNull($broken->stateForTesting());
        self::assertSame('unavailable', $broken->reserveSlotMs(1000, 0, 1000)['status']);
        self::assertFalse($broken->noteRateLimitedMs(1000, 6, 0));

        $actor = $this->actor($broken, 1000, self::alwaysOk());
        $actor->searchArtists('one');
        $actor->searchArtists('two');
        self::assertSame([1000], $this->slept, 'Degraded pacing, not a thrown leg.');
    }

    // ---------------------------------------------------------------------
    // Acceptance arm 2: a 429 backoff learned by one worker is observed
    // by the rest.
    // ---------------------------------------------------------------------

    public function testParkWindowLearnedByOneActorIsHonouredByTheOther(): void
    {
        $ledger = $this->ledger();
        // Actor A's first dial is the 429 (Retry-After 5s governs: level-1
        // escalation of a 1000ms delay is 2000ms, the hint wins).
        $actorA = $this->actor($ledger, 1000, static fn (int $n): HttpResponse => $n === 1
            ? new HttpResponse(429, null, ['retry-after' => '5'])
            : HttpResponse::fromBody('{"artists":[]}'));
        $actorB = $this->actor($ledger, 1000, self::alwaysOk());

        $actorA->searchArtists('throttled');
        self::assertSame([], $this->slept, 'The throttled exchange itself does not park.');
        $state = $ledger->stateForTesting();
        self::assertSame(1005000, $state['backoffUntilMs'], 'The park window is in the SHARED file.');
        self::assertSame(1, $state['backoffLevel']);

        // B never saw the 429 — only the file — and still honours the window.
        $actorB->searchArtists('after');
        self::assertSame([5000], $this->slept, 'B parks out A\'s window before dialing.');
        self::assertCount(2, $this->dialed);
        self::assertGreaterThanOrEqual(1005000, $this->now);

        // B's genuine 200-with-body clears the machine-wide window.
        self::assertSame(0, $ledger->backoffLevel() ?? -1, 'Success releases every worker.');
        self::assertNull($ledger->stateForTesting()['backoffUntilMs']);
    }

    public function testEscalationLadderIsSharedAcrossActors(): void
    {
        $ledger = $this->ledger();
        $throttled = static fn (int $n): HttpResponse => new HttpResponse(429, null);

        $actorA = $this->actor($ledger, 1000, $throttled);
        $actorB = $this->actor($ledger, 1000, $throttled);

        $actorA->searchArtists('a1');
        self::assertSame(1, $ledger->backoffLevel());
        self::assertSame(1002000, $ledger->stateForTesting()['backoffUntilMs'], 'level 1 => delay*2^1');

        // B's reservation reads the window (refused -> seam parks through
        // it), then B's own 429 climbs from the SHARED level, not its own
        // zero: level 2 => park 4000 from now 1002000 => window 1006000.
        $actorB->searchArtists('b1');
        self::assertSame([2000], $this->slept, 'B honours A\'s window before its own exchange.');
        self::assertSame(2, $ledger->backoffLevel(), 'B continued the shared climb.');
        self::assertSame(1006000, $ledger->stateForTesting()['backoffUntilMs']);
    }

    public function testRefusedReservationConsumesNothing(): void
    {
        $ledger = $this->ledger();
        self::assertSame('reserved', $ledger->reserveSlotMs(1000, 1000000, 1000)['status']);
        $ledger->noteRateLimitedMs(5000, 6, 1000000);

        $refused = $ledger->reserveSlotMs(1000, 1000000, 1000);
        self::assertSame('refused', $refused['status']);
        self::assertSame(5000, $refused['waitMs']);
        self::assertSame(
            1001000,
            self::bucketMs($ledger, 'musicbrainz.org'),
            'A refusal defers rather than burns a slot (phlix-musicbrainz-003 law).'
        );

        $ledger->noteSuccess();
        $after = $ledger->reserveSlotMs(1000, 1000000, 1000);
        self::assertSame('reserved', $after['status']);
        self::assertSame(1000, $after['waitMs'], 'Only the bucket spacing remains.');
    }

    public function testHonouredRefusalBillsTheSlotSoParkedActorsStack(): void
    {
        // S-mb-002 r1: a refusal the caller HONOURS (parks to the window
        // edge and dials there) is a consumed request. $billRefusal makes
        // the refusal bill its slot inside the same transaction, so each
        // further parked actor is pushed one delay later instead of
        // co-firing with the first at the edge.
        $ledger = $this->ledger();
        self::seedBuckets($ledger, 'musicbrainz.org', 1001000, 1005000, 1);

        // Three workers ask at the SAME wall instant, each able to honour a
        // 4000 ms park (maxWait covers it only via the bill arm: the window
        // edge lies beyond maxWait, so all three are refused — and billed).
        $a = $ledger->reserveSlotMs(1000, 1001000, 1000, true);
        self::assertSame('refused', $a['status']);
        self::assertSame(4000, $a['waitMs']);
        self::assertSame(1006000, self::bucketMs($ledger, 'musicbrainz.org'), 'A\'s park-then-dial owns the slot at the edge.');

        $b = $ledger->reserveSlotMs(1000, 1001000, 1000, true);
        self::assertSame('refused', $b['status']);
        self::assertSame(5000, $b['waitMs'], 'B stacks one delay behind A, not at the same edge.');

        $c = $ledger->reserveSlotMs(1000, 1001000, 1000, true);
        self::assertSame('refused', $c['status']);
        self::assertSame(6000, $c['waitMs']);

        // The window itself is never shortened by the billing.
        self::assertSame(1005000, $ledger->stateForTesting()['backoffUntilMs']);
    }

    public function testThrownRefusalStillConsumesNothingOnTheSharedPath(): void
    {
        // The phlix-musicbrainz-003 deferral law survives the billing arm:
        // the ledger-level default (billRefusal = false) writes no state,
        // and the API-level throw below is the only refusal shape that
        // reaches a non-honouring caller.
        $ledger = $this->ledger();
        $ledger->reserveSlotMs(1000, 1000000, 1000);
        $ledger->noteRateLimitedMs(5000, 6, 1000000);
        $before = $ledger->stateForTesting();

        $refused = $ledger->reserveSlotMs(1000, 1000000, 1000, false);
        self::assertSame('refused', $refused['status']);
        self::assertSame($before, $ledger->stateForTesting(), 'A deferral burns nothing.');
    }

    public function testParkedApiActorsBehindOneWindowStackInsteadOfCoFiring(): void
    {
        // The end-to-end shape of the r1 finding: after a 429 opened a
        // window, every actor parked behind it dials at the window edge —
        // with the clock seam NOT advanced by the sleeper, so all
        // reservations truly happen at the same wall instant. Pre-fix,
        // A/B/C each slept the same 4000 ms and dialed unbilled; now each
        // honoured refusal bills, so the sleeps differ and the aggregate
        // stays one slot per delay.
        $ledger = $this->ledger();
        self::seedBuckets($ledger, 'musicbrainz.org', 1001000, 1005000, 1);
        // Both actors reserve at the window's earliest legal instant.
        $this->now = 1001000;

        $actorA = $this->actor($ledger, 1000, self::alwaysOk(), false);
        $actorB = $this->actor($ledger, 1000, self::alwaysOk(), false);

        $actorA->searchArtists('a');
        $actorB->searchArtists('b');

        self::assertSame([4000, 5000], $this->slept, 'B parks one full delay further than A, not the same 4000.');
        self::assertCount(2, $this->dialed, 'Both actors still exchange — capped, not starved.');
        self::assertGreaterThanOrEqual(
            1007000,
            self::bucketMs($ledger, 'musicbrainz.org'),
            'Both dialled slots are billed into the shared bucket.'
        );
    }

    public function testLedgerlessParkedActorsStillBillTheirPark(): void
    {
        // The pre-existing intra-process law the shared path had to match:
        // a seam-honoured refusal on the statics advances the next-slot
        // stamp BEFORE the sleep, so a second same-instant caller stacks.
        $actorA = $this->actor(null, 1000, self::alwaysOk(), false);
        $actorB = $this->actor(null, 1000, self::alwaysOk(), false);

        // Open a per-process window (no ledger): 429 from A's first leg.
        $throttled = $this->actor(null, 1000, static fn (int $n): HttpResponse => new HttpResponse(429, null), false);
        $throttled->searchArtists('throttle');

        $actorA->searchArtists('a');
        $actorB->searchArtists('b');

        self::assertSame([2000, 3000], array_slice($this->slept, -2), 'Statics stack: each honoured park bills its slot.');
    }

    // ---------------------------------------------------------------------
    // S-mb-009 / musicbrainz-009: the slot ledger is keyed by host, so an
    // interleaved mb.org + CAA walk never starves either leg.
    // ---------------------------------------------------------------------

    public function testInterleavedMbAndCaaLegsDoNotStarveEachOtherLedgerless(): void
    {
        // Per-process statics: the musicbrainz.org pacing must not be
        // charged for the cover-art legs (and vice versa). On the old
        // single shared bucket this same walk paid TWO parks (the listing
        // and the image each stacked behind the previous dial); with
        // per-host buckets only the image leg waits, one delay on CAA's
        // own budget, and the API's stamp is untouched by the walk.
        $mbid = 'f1409172-1d05-42d5-83ea-f703bb3beedb';
        $listing = 'https://coverartarchive.org/release/' . $mbid;
        $image = $listing . '/image.bin';

        $actor = $this->coverWalkActor(null, $listing, $image);

        $actor->searchArtists('one');
        self::assertSame(base64_encode('PNG'), $actor->getFrontCover($mbid), 'The walk still delivers the art.');

        self::assertSame(
            [1000],
            $this->slept,
            'One park total: the CAA image hop pays CAA spacing; the mb.org leg never waits on the walk and the walk never waits on mb.org.'
        );

        $slots = MusicBrainzApi::processStateForTesting()['nextSlotHrMsByHost'];
        self::assertSame(1001000, $slots['musicbrainz.org'], 'The API host billed only its own dial.');
        self::assertSame(1002000, $slots['coverartarchive.org'], 'Both cover legs billed the CAA host bucket.');
        self::assertArrayNotHasKey('archive.org', $slots, 'A host never dialed never bills.');
    }

    public function testSharedLedgerKeepsPerHostBucketsIndependent(): void
    {
        // The shared file carries the same law across processes: CAA
        // reservations never wait on musicbrainz.org's stamp.
        $mbid = 'f1409172-1d05-42d5-83ea-f703bb3beedb';
        $listing = 'https://coverartarchive.org/release/' . $mbid;
        $image = $listing . '/image.bin';

        $ledger = $this->ledger();
        $actor = $this->coverWalkActor($ledger, $listing, $image);

        $actor->searchArtists('one');
        self::assertSame(base64_encode('PNG'), $actor->getFrontCover($mbid));

        self::assertSame(
            [1000],
            $this->slept,
            'Two hosts, two shared buckets: the API dial and the CAA listing co-start at zero wait; only the second CAA hop stacks.'
        );

        $state = $ledger->stateForTesting();
        self::assertSame(1001000, $state['buckets']['musicbrainz.org']['nextSlotMs']);
        self::assertSame(1002000, $state['buckets']['coverartarchive.org']['nextSlotMs']);
    }

    /**
     * An actor whose transport scripts the acceptance walk: one
     * musicbrainz.org search dial, then the cover-art chain (CAA listing
     * -> CAA image), paced through the shared fake clock + advancing
     * sleeper like every other actor here.
     */
    private function coverWalkActor(?SharedRateLedger $ledger, string $listing, string $image): MusicBrainzApi
    {
        $test = $this;
        $client = new class ($listing, $image) implements HttpClientInterface {
            public function __construct(private string $listing, private string $image)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                if ($url === $this->listing) {
                    return HttpResponse::fromBody((string) json_encode([
                        'images' => [['front' => true, 'image' => $this->image]],
                    ]));
                }

                if ($url === $this->image) {
                    return HttpResponse::fromBody('PNG');
                }

                return HttpResponse::fromBody('{"artists":[]}');
            }
        };

        return new MusicBrainzApi(
            $client,
            self::VALID_UA,
            1000,
            null,
            function (int $ms) use ($test): void {
                $test->slept[] = $ms;
                $test->now += $ms;
            },
            static fn (): int => $test->now,
            $ledger
        );
    }

    public function testPerHostWordingIsLiterallyTrueAtThePacingSites(): void
    {
        // [S-mb-009 / musicbrainz-009] The consts and the pacing docblock
        // claimed "per host" while the ledgers were process-wide single
        // buckets. The law now matches the wording — pinned where the
        // claim lives.
        $permits = (new \ReflectionClass(MusicBrainzApi::class))
            ->getReflectionConstant('MAX_CONCURRENT_PER_HOST');
        self::assertIsObject($permits);
        $doc = (string) $permits->getDocComment();
        self::assertStringContainsString('keyed by the dialled host', $doc);

        $limiterProp = (new \ReflectionClass(MusicBrainzApi::class))->getProperty('limiterChannels');
        self::assertTrue($limiterProp->isStatic(), 'The limiter map stays process-wide.');
        $limiterDoc = (string) $limiterProp->getDocComment();
        self::assertStringContainsString('one channel per dialled host', $limiterDoc);

        $apiDoc = (string) (new \ReflectionClass(MusicBrainzApi::class))->getDocComment();
        self::assertStringContainsString('keyed by host', $apiDoc);

        $paceDoc = (string) (new \ReflectionMethod(MusicBrainzApi::class, 'applyRateLimiting'))->getDocComment();
        self::assertStringContainsString('keyed by host', $paceDoc);

        $walkDoc = (string) (new \ReflectionMethod(HttpClient::class, 'get'))->getDocComment();
        self::assertStringContainsString('Pacing law for this walk', $walkDoc, 'musicbrainz-028: the JSON walk law is stated at its call site.');

        $imageDoc = (string) (new \ReflectionMethod(MusicBrainzApi::class, 'fetchImage'))->getDocComment();
        self::assertStringContainsString('Pacing law', $imageDoc, 'musicbrainz-028: the image walk law is stated at its call site.');
    }

    // ---------------------------------------------------------------------
    // Acceptance arm 1b: a REAL second OS process contends for the SAME
    // lock file — the election/bucket law is cross-process, not in-thread.
    // ---------------------------------------------------------------------

    public function testReservationBlocksWhileAPeerProcessHoldsTheFlock(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for the real two-process pin');
        }

        $statePath = $this->scratchDir . '/peer.json';
        $readyFlag = $this->scratchDir . '/peer-ready';

        // The peer: lock the state file, signal readiness, hold 1.5s.
        // NOTE: under `php -r` $argv[0] is "Standard input code", so the
        // passed paths arrive at $argv[2] and $argv[3].
        $code = '$h=fopen($argv[2],"c+"); flock($h,LOCK_EX); file_put_contents($argv[3],"locked"); usleep(1500000);';
        $process = proc_open(
            [PHP_BINARY, '-r', $code, 'peer', $statePath, $readyFlag],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process, 'peer process started');
        fclose($pipes[0]);

        try {
            $deadline = microtime(true) + 5.0;
            while (!file_exists($readyFlag) && microtime(true) < $deadline) {
                usleep(10000);
            }
            self::assertFileExists($readyFlag, 'peer acquired the flock');

            $ledger = new SharedRateLedger($statePath);
            $startMs = (int) (hrtime(true) / 1000000);
            $outcome = $ledger->reserveSlotMs(1000, $startMs, 60000);
            $elapsedMs = (int) (hrtime(true) / 1000000) - $startMs;

            // The blocking lock wait IS the contention proof: the award
            // could not be taken while the peer held the file, and it
            // still succeeded afterwards (never lost, never corrupted).
            self::assertSame('reserved', $outcome['status']);
            self::assertGreaterThanOrEqual(
                1000,
                $elapsedMs,
                'Reservation waited on the peer process real flock(2) hold.'
            );
            self::assertLessThan(5000, $elapsedMs, 'and cleared once the peer exited');
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($process);
            @unlink($readyFlag);
        }
    }

    // ---------------------------------------------------------------------
    // Self-heal law: garbage and pre-reboot stamps never wedge the bucket.
    // ---------------------------------------------------------------------

    public function testGarbageBytesDecodeToEmptyState(): void
    {
        $ledger = $this->ledger();
        file_put_contents($this->scratchDir . '/rate.json', 'not-json{{{');
        self::assertSame(
            ['buckets' => [], 'backoffUntilMs' => null, 'backoffLevel' => 0],
            $ledger->stateForTesting()
        );
        self::assertSame('reserved', $ledger->reserveSlotMs(1000, 1000000, 1000)['status']);
        self::assertSame(1001000, self::bucketMs($ledger, 'musicbrainz.org'), 'self-healed on write');
    }

    public function testPreBootFarFutureStampIsDroppedNotHonoured(): void
    {
        // hrtime resets on reboot: a stored stamp can never legitimately
        // lie beyond the 120s self-heal horizon. Honouring it would park
        // the whole machine forever. [S-mb-009] Stamps live in per-host
        // buckets now — the horizon law applies to each one.
        $ledger = $this->ledger();
        file_put_contents(
            $this->scratchDir . '/rate.json',
            (string) json_encode([
                'buckets' => [
                    'musicbrainz.org' => ['nextSlotMs' => 1000000 + SharedRateLedger::STALE_HORIZON_MS + 1],
                    'coverartarchive.org' => ['nextSlotMs' => 1000000 + SharedRateLedger::STALE_HORIZON_MS + 1],
                ],
                'backoffUntilMs' => 1000000 + SharedRateLedger::STALE_HORIZON_MS + 5000,
                'backoffLevel' => 3,
            ])
        );

        $outcome = $ledger->reserveSlotMs(1000, 1000000, 1000);
        self::assertSame('reserved', $outcome['status']);
        self::assertSame(0, $outcome['waitMs'], 'stale bucket + stale window both ignored');
        $state = $ledger->stateForTesting();
        self::assertSame(1001000, self::bucketMs($ledger, 'musicbrainz.org'), 'stale stamp rewritten as fresh state');
        // The untouched host's stale bucket is dropped from the write-back
        // too — a far-future stamp must never survive a transaction.
        self::assertArrayNotHasKey('coverartarchive.org', $state['buckets'], 'stale foreign bucket dropped on write-back');
        self::assertNull($state['backoffUntilMs']);
    }

    // ---------------------------------------------------------------------
    // Wiring + honesty arms.
    // ---------------------------------------------------------------------

    public function testPluginBuildsItsApiOnTheMachineWideLedger(): void
    {
        // The shipped posture is the SHARED bucket: every worker process's
        // buildApi() resolves the same state path.
        $path = $this->scratchDir . '/plugin-rate.json';
        MusicBrainzApi::setDefaultRateLedgerPathForTesting($path);

        $plugin = new MusicBrainzPlugin();
        $plugin->configure([
            'enabled' => true,
            'user_agent' => self::VALID_UA,
            'auto_enrich' => true,
            'rate_limit_delay' => 1000,
        ]);

        $api = (new \ReflectionObject($plugin))->getProperty('api');
        $apiValue = $api->getValue($plugin);
        self::assertInstanceOf(MusicBrainzApi::class, $apiValue);

        $ledgerProp = (new \ReflectionObject($apiValue))->getProperty('rateLedger');
        $ledger = $ledgerProp->getValue($apiValue);
        self::assertInstanceOf(SharedRateLedger::class, $ledger, 'production wiring carries a ledger');
        self::assertSame($path, $ledger->statePath());
    }

    public function testDefaultLedgerResolvesOneMachineWidePath(): void
    {
        // Production posture (no venue override): every resolution in every
        // process names the SAME machine-wide temp-dir file.
        /** @var string|false $previous */
        $previous = getenv(MusicBrainzApi::RATE_STATE_PATH_ENV);
        putenv(MusicBrainzApi::RATE_STATE_PATH_ENV);
        try {
            MusicBrainzApi::setDefaultRateLedgerPathForTesting(null);
            $first = MusicBrainzApi::defaultRateLedger();
            self::assertInstanceOf(SharedRateLedger::class, $first);
            self::assertSame(
                rtrim(sys_get_temp_dir(), '/') . '/' . MusicBrainzApi::SHARED_STATE_FILENAME,
                $first->statePath()
            );
            // A second resolution (another worker's buildApi) names the same file.
            self::assertSame($first->statePath(), MusicBrainzApi::defaultRateLedger()->statePath());
        } finally {
            putenv(is_string($previous) ? MusicBrainzApi::RATE_STATE_PATH_ENV . '=' . $previous : null);
        }
    }

    public function testDefaultLedgerPathResolvesFromTheVenueEnvOverride(): void
    {
        // S-mb-002 r1: the state path is venue-resolved, not a hard-coded
        // temp-dir constant — the suite bootstrap uses exactly this arm to
        // keep every test process out of the machine-wide file. A null
        // pin (clearProcessState's reset) must RE-RESOLVE from the env.
        $path = $this->scratchDir . '/venue-rate.json';
        /** @var string|false $previous */
        $previous = getenv(MusicBrainzApi::RATE_STATE_PATH_ENV);
        putenv(MusicBrainzApi::RATE_STATE_PATH_ENV . '=' . $path);
        try {
            MusicBrainzApi::clearProcessState();
            self::assertSame($path, MusicBrainzApi::defaultRateLedger()->statePath(), 'env override wins over the temp-dir default');
        } finally {
            putenv(is_string($previous) ? MusicBrainzApi::RATE_STATE_PATH_ENV . '=' . $previous : null);
        }
        MusicBrainzApi::clearProcessState();
    }

    public function testSuiteRunNeverTouchesTheMachineWideStateFile(): void
    {
        // The r1 finding was the suite transacting the live temp-dir file.
        // Under the shipped bootstrap, the venue env is set, so a plugin-
        // built API's ledger resolves OUTSIDE the published constant path.
        $plugin = new MusicBrainzPlugin();
        $plugin->configure([
            'enabled' => true,
            'user_agent' => self::VALID_UA,
            'auto_enrich' => true,
            'rate_limit_delay' => 1000,
        ]);

        $api = (new \ReflectionObject($plugin))->getProperty('api');
        $apiValue = $api->getValue($plugin);
        self::assertInstanceOf(MusicBrainzApi::class, $apiValue);

        $ledger = (new \ReflectionObject($apiValue))->getProperty('rateLedger')->getValue($apiValue);
        self::assertInstanceOf(SharedRateLedger::class, $ledger);
        self::assertNotSame(
            rtrim(sys_get_temp_dir(), '/') . '/' . MusicBrainzApi::SHARED_STATE_FILENAME,
            $ledger->statePath(),
            'A test-venue build must not pace against the machine-wide file.'
        );
        self::assertSame(
            getenv(MusicBrainzApi::RATE_STATE_PATH_ENV),
            $ledger->statePath(),
            'It paces against the suite scratch file the bootstrap installed.'
        );
    }

    public function testRateLimitingDocblockStatesTheRealStaticsLaw(): void
    {
        // S-mb-002 r1 minor: the old docblock claimed coroutines reserve
        // through the per-process statics — false as shipped (and now
        // pinned false): with a ledger, EVERY caller (coroutine or not)
        // reserves through the file; the statics serve only the ledgerless
        // and the degraded client.
        $doc = (new \ReflectionMethod(MusicBrainzApi::class, 'applyRateLimiting'))->getDocComment();
        self::assertIsString($doc);
        self::assertStringNotContainsString(
            'coroutines inside this process reserve through them too',
            $doc,
            'The statics do not serve coroutines when a ledger is wired.'
        );
        self::assertStringContainsString('unreachable', $doc, 'The docblock names the two real fallback roles.');
    }

    public function testClassDocblockStatesTheEnforcedVenueLawNotAnAspiration(): void
    {
        $doc = (new \ReflectionClass(MusicBrainzApi::class))->getDocComment();
        self::assertIsString($doc);
        self::assertStringNotContainsString(
            'is not implemented',
            $doc,
            'The posture must no longer claim cross-process coordination is absent.'
        );
        self::assertStringContainsString('SharedRateLedger', $doc, 'docblock names the enforcement venue');
        self::assertStringContainsString('AGGREGATE', $doc);
    }
}
