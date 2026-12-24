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
     * @param \Closure(int $dialIndex): HttpResponse $responder
     */
    private function actor(?SharedRateLedger $ledger, int $delayMs, \Closure $responder): MusicBrainzApi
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
            function (int $ms) use ($test): void {
                $test->slept[] = $ms;
                $test->now += $ms;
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
        self::assertSame(1001000, $ledger->stateForTesting()['nextSlotMs']);

        // B must stack one full delay behind A's award — across actors.
        $actorB->searchArtists('two');
        self::assertSame([1000], $this->slept, 'Second actor pays the shared slot spacing.');
        self::assertSame(1002000, $ledger->stateForTesting()['nextSlotMs']);

        // A's next request stacks behind B's, not behind its own last one.
        $actorA->searchArtists('three');
        self::assertSame([1000, 1000], $this->slept);
        self::assertCount(3, $this->dialed, 'Every actor still gets its exchange — capped, not starved.');
        self::assertSame(1003000, $ledger->stateForTesting()['nextSlotMs']);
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
            $ledger->stateForTesting()['nextSlotMs'],
            'A refusal defers rather than burns a slot (phlix-musicbrainz-003 law).'
        );

        $ledger->noteSuccess();
        $after = $ledger->reserveSlotMs(1000, 1000000, 1000);
        self::assertSame('reserved', $after['status']);
        self::assertSame(1000, $after['waitMs'], 'Only the bucket spacing remains.');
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
            ['nextSlotMs' => 0, 'backoffUntilMs' => null, 'backoffLevel' => 0],
            $ledger->stateForTesting()
        );
        self::assertSame('reserved', $ledger->reserveSlotMs(1000, 1000000, 1000)['status']);
        self::assertSame(1001000, $ledger->stateForTesting()['nextSlotMs'], 'self-healed on write');
    }

    public function testPreBootFarFutureStampIsDroppedNotHonoured(): void
    {
        // hrtime resets on reboot: a stored stamp can never legitimately
        // lie beyond the 120s self-heal horizon. Honouring it would park
        // the whole machine forever.
        $ledger = $this->ledger();
        file_put_contents(
            $this->scratchDir . '/rate.json',
            (string) json_encode([
                'nextSlotMs' => 1000000 + SharedRateLedger::STALE_HORIZON_MS + 1,
                'backoffUntilMs' => 1000000 + SharedRateLedger::STALE_HORIZON_MS + 5000,
                'backoffLevel' => 3,
            ])
        );

        $outcome = $ledger->reserveSlotMs(1000, 1000000, 1000);
        self::assertSame('reserved', $outcome['status']);
        self::assertSame(0, $outcome['waitMs'], 'stale bucket + stale window both ignored');
        $state = $ledger->stateForTesting();
        self::assertSame(1001000, $state['nextSlotMs'], 'stale stamp rewritten as fresh state');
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
        MusicBrainzApi::setDefaultRateLedgerPathForTesting(null);
        $first = MusicBrainzApi::defaultRateLedger();
        self::assertInstanceOf(SharedRateLedger::class, $first);
        self::assertSame(
            rtrim(sys_get_temp_dir(), '/') . '/' . MusicBrainzApi::SHARED_STATE_FILENAME,
            $first->statePath()
        );
        // A second resolution (another worker's buildApi) names the same file.
        self::assertSame($first->statePath(), MusicBrainzApi::defaultRateLedger()?->statePath());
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
