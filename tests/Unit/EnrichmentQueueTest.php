<?php

/**
 * EnrichmentQueue unit tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use PHPUnit\Framework\TestCase;
use Phlix\Plugin\MusicBrainz\EnrichmentQueue;

final class EnrichmentQueueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Drop the process-wide backoff/memo state so each test starts clean.
        \Phlix\Plugin\MusicBrainz\MusicBrainzApi::clearProcessState();
    }
    /**
     * The core throttle guarantee: even when drained back-to-back, at most one
     * item is released per >=1s window (MusicBrainz 1-req/s etiquette).
     */
    public function testThrottleEnforcesAtLeastOneSecondSpacing(): void
    {
        $now = 0.0;
        $queue = new EnrichmentQueue(1.0, 10000, static function () use (&$now): float {
            return $now;
        });

        $queue->enqueue('a');
        $queue->enqueue('b');

        // First dispatch is immediate.
        $now = 0.0;
        $this->assertSame('a', $queue->dequeueDue());

        // Still inside the 1s cool-down -> throttled, nothing released.
        $now = 0.5;
        $this->assertNull($queue->dequeueDue(), 'Second item must be withheld before 1s elapses.');
        $this->assertSame(1, $queue->size(), 'Throttled item must remain queued.');

        // Just before the boundary -> still throttled.
        $now = 0.999;
        $this->assertNull($queue->dequeueDue());

        // At/after 1s -> released.
        $now = 1.0;
        $this->assertSame('b', $queue->dequeueDue());
    }

    public function testIntervalIsClampedUpToOneSecondFloor(): void
    {
        // A misconfigured sub-second interval must still be clamped to >=1s.
        $queue = new EnrichmentQueue(0.1);

        $this->assertGreaterThanOrEqual(1.0, $queue->minIntervalSeconds());
    }

    public function testDequeueDueReturnsNullWhenEmpty(): void
    {
        $queue = new EnrichmentQueue(1.0);

        $this->assertNull($queue->dequeueDue());
        $this->assertTrue($queue->isEmpty());
    }

    public function testEnqueueDeduplicates(): void
    {
        $queue = new EnrichmentQueue(1.0);

        $this->assertTrue($queue->enqueue('a'));
        $this->assertFalse($queue->enqueue('a'), 'Duplicate id must be rejected.');
        $this->assertSame(1, $queue->size());
    }

    public function testEnqueueRejectsEmptyId(): void
    {
        $queue = new EnrichmentQueue(1.0);

        $this->assertFalse($queue->enqueue(''));
        $this->assertSame(0, $queue->size());
    }

    public function testEnqueueRespectsMaxSize(): void
    {
        $queue = new EnrichmentQueue(1.0, 2);

        $this->assertTrue($queue->enqueue('a'));
        $this->assertTrue($queue->enqueue('b'));
        $this->assertFalse($queue->enqueue('c'), 'Queue must refuse to grow past maxSize.');
        $this->assertSame(2, $queue->size());
    }

    public function testFifoOrdering(): void
    {
        $now = 0.0;
        $queue = new EnrichmentQueue(1.0, 10000, static function () use (&$now): float {
            return $now;
        });

        $queue->enqueue('first');
        $queue->enqueue('second');

        $now = 0.0;
        $this->assertSame('first', $queue->dequeueDue());
        $now = 10.0;
        $this->assertSame('second', $queue->dequeueDue());
    }

    /**
     * phlix-musicbrainz-006: the spacing throttle alone let timer coroutines
     * release a new leg every second while earlier legs were still running
     * (a full leg spans ~5 paced slots). The in-flight window is the second
     * gate: with the window full, dequeueDue() refuses even after the
     * cool-down has long expired, and only leg completion re-opens it.
     */
    public function testDequeueDueRefusesDispatchWhileInFlightWindowIsFull(): void
    {
        $now = 0.0;
        $queue = new EnrichmentQueue(1.0, 10000, static function () use (&$now): float {
            return $now;
        }, 2);

        $queue->enqueue('a');
        $queue->enqueue('b');
        $queue->enqueue('c');

        $this->assertSame('a', $queue->dequeueDue());
        $this->assertSame(1, $queue->inFlightCount());

        $now = 1.0;
        $this->assertSame('b', $queue->dequeueDue());
        $this->assertSame(2, $queue->inFlightCount(), 'Both window slots now taken.');

        // Spacing is long satisfied, yet the window must still hold item c.
        $now = 99.0;
        $this->assertNull($queue->dequeueDue(), 'Window-full must block dispatch regardless of spacing.');
        $this->assertSame(1, $queue->size(), 'Blocked item must remain pending.');

        $this->assertTrue($queue->completeLeg('a'), 'Releasing a known leg frees its slot.');
        $now = 100.0;
        $this->assertSame('c', $queue->dequeueDue());
        $this->assertSame(2, $queue->inFlightCount());
    }

    /**
     * The id leaves the ledger ONLY via completeLeg(): dispatch and elapsed
     * time never release it, releasing an unknown id is a false no-op, and a
     * double release of the same id is rejected.
     */
    public function testInFlightSlotIsReleasedOnlyByLegCompletion(): void
    {
        $now = 0.0;
        $queue = new EnrichmentQueue(1.0, 10000, static function () use (&$now): float {
            return $now;
        }, 2);

        $queue->enqueue('a');
        $this->assertSame('a', $queue->dequeueDue());
        $this->assertSame(['a'], $queue->inFlightIds());
        $this->assertSame(0, $queue->size(), 'Dispatched id leaves the pending queue but not the ledger.');

        $now = 50.0;
        $this->assertSame(['a'], $queue->inFlightIds(), 'Elapsed time must not release the slot.');

        $this->assertFalse($queue->completeLeg('ghost'), 'Unknown id must be an honest no-op.');
        $this->assertSame(1, $queue->inFlightCount());

        $this->assertTrue($queue->completeLeg('a'));
        $this->assertSame(0, $queue->inFlightCount());
        $this->assertFalse($queue->completeLeg('a'), 'Double release of one leg must be rejected.');
    }

    /**
     * The maxSize cap bounds PENDING ids only: an in-flight id is neither
     * counted nor deduped, so a queue at cap can still admit work as soon as
     * a slot frees (and an id dispatched mid-drain does not eat the budget).
     */
    public function testMaxSizeBoundsPendingOnlyNotInFlight(): void
    {
        $now = 0.0;
        $queue = new EnrichmentQueue(1.0, 1, static function () use (&$now): float {
            return $now;
        }, 2);

        $this->assertTrue($queue->enqueue('a'));
        $this->assertFalse($queue->enqueue('b'), 'Pending cap reached.');

        $this->assertSame('a', $queue->dequeueDue());
        $this->assertSame(1, $queue->inFlightCount());
        $this->assertSame(0, $queue->size());

        // 'a' is still in flight; the pending budget freed by its dispatch is
        // available again — and the cap still admits only one item.
        $this->assertTrue($queue->enqueue('b'), 'Dispatched (in-flight) id must not count against maxSize.');
        $this->assertFalse($queue->enqueue('c'));
    }

    /**
     * Drift pin (S-04 pairing law): the default window equals the API
     * layer's per-host semaphore permits — change one side and this reddens.
     */
    public function testInFlightWindowDefaultsToTheApiSemaphorePermits(): void
    {
        $permits = (new \ReflectionClass(\Phlix\Plugin\MusicBrainz\MusicBrainzApi::class))
            ->getReflectionConstant('MAX_CONCURRENT_PER_HOST');
        $this->assertNotNull($permits, 'MusicBrainzApi must keep its MAX_CONCURRENT_PER_HOST constant.');

        $this->assertSame(
            $permits->getValue(),
            EnrichmentQueue::DEFAULT_IN_FLIGHT_WINDOW,
            'Default in-flight window must equal the API semaphore size.'
        );
        $this->assertSame(
            EnrichmentQueue::DEFAULT_IN_FLIGHT_WINDOW,
            (new EnrichmentQueue(1.0))->inFlightWindow(),
            'A queue built without an explicit window must default to the semaphore size.'
        );
    }

    /**
     * A window below 1 is clamped up (a zero-slot window would deadlock the
     * drain forever); floor behaviour is observable via dispatch.
     */
    public function testInFlightWindowFloorsAtOne(): void
    {
        $now = 0.0;
        $queue = new EnrichmentQueue(1.0, 10000, static function () use (&$now): float {
            return $now;
        }, 0);

        $this->assertSame(1, $queue->inFlightWindow());

        $queue->enqueue('a');
        $queue->enqueue('b');
        $this->assertSame('a', $queue->dequeueDue());

        $now = 50.0;
        $this->assertNull($queue->dequeueDue(), 'A floored window of 1 must serialise legs.');
    }

    /**
     * adoptInFlight() seeds the ledger without dispatching (idempotent), so
     * configure() can carry a mid-leg slot across a rebuild; the adopted id
     * then blocks dispatch until its leg completes.
     */
    public function testAdoptInFlightSeedsTheLedgerAcrossRebuild(): void
    {
        $now = 0.0;
        $queue = new EnrichmentQueue(1.0, 10000, static function () use (&$now): float {
            return $now;
        }, 1);

        $queue->adoptInFlight('running');
        $queue->adoptInFlight('running');
        $this->assertSame(1, $queue->inFlightCount(), 'Adoption must be idempotent per id.');

        $queue->enqueue('a');
        $this->assertNull($queue->dequeueDue(), 'The adopted leg must occupy the window slot.');

        $this->assertTrue($queue->completeLeg('running'));
        $this->assertSame('a', $queue->dequeueDue(), 'Freeing the carried slot must re-open dispatch.');
    }

    /**
     * phlix-musicbrainz-044: contains() is the O(1) membership probe over
     * PENDING ids — the same answer the old in_array() over a pendingIds()
     * copy gave, read straight off the dedup set the queue already keeps.
     * Differential pin: for a pending id, a just-dispatched (in-flight, no
     * longer pending) id, and a never-seen id, contains() agrees with list
     * membership exactly.
     */
    public function testContainsAgreesWithPendingListMembership(): void
    {
        $now   = 0.0;
        $queue = new EnrichmentQueue(
            1.0,
            10000,
            static function () use (&$now): float {
                return $now;
            },
            100
        );

        $queue->enqueue('a');
        $queue->enqueue('b');

        $this->assertTrue($queue->contains('a'));
        $this->assertTrue($queue->contains('b'));
        $this->assertFalse($queue->contains('ghost'));

        $this->assertSame('a', $queue->dequeueDue());

        $this->assertFalse($queue->contains('a'), 'A dispatched id is no longer pending (window law, unchanged).');
        $this->assertTrue($queue->contains('b'));
        $this->assertSame($queue->contains('a'), in_array('a', $queue->pendingIds(), true));
        $this->assertSame($queue->contains('b'), in_array('b', $queue->pendingIds(), true));
    }

    /**
     * phlix-musicbrainz-045: the head-pointer storage must preserve the same
     * FIFO, dedup and cap semantics the shifting shape had — across partial
     * drains, refills into freed budget, in-flight re-enqueues, a full drain,
     * and the post-drain cycle start. pendingIds() stays a zero-based list at
     * every step (assertSame on arrays compares keys too).
     */
    public function testHeadPointerPreservesFifoDedupAndCapSemantics(): void
    {
        $now   = 0.0;
        $queue = new EnrichmentQueue(
            1.0,
            3,
            static function () use (&$now): float {
                return $now;
            },
            100
        );

        $this->assertTrue($queue->enqueue('a'));
        $this->assertTrue($queue->enqueue('b'));
        $this->assertTrue($queue->enqueue('c'));
        $this->assertFalse($queue->enqueue('d'), 'Cap counts surviving pending entries, not history.');

        // Partial drain: the head advances, the rest stays ordered.
        $this->assertSame('a', $queue->dequeueDue());
        $this->assertSame(['b', 'c'], $queue->pendingIds());
        $this->assertSame(2, $queue->size());
        $this->assertTrue(array_is_list($queue->pendingIds()), 'Snapshot must re-base over the sparse storage.');

        // Refill into the budget a dispatch freed.
        $this->assertTrue($queue->enqueue('d'));
        $this->assertSame(['b', 'c', 'd'], $queue->pendingIds());

        // Dedup law holds over the sparse storage: 'b' is still pending even
        // though its key sits behind the advanced head; cap is reached again.
        $this->assertFalse($queue->enqueue('b'), 'Pending duplicate must be refused mid-drain.');
        $this->assertFalse($queue->enqueue('e'));

        $now = 1.0;
        $this->assertSame('b', $queue->dequeueDue());
        $this->assertSame(['c', 'd'], $queue->pendingIds());

        // In-flight ids are not deduped (existing law): 'b' just dispatched,
        // so a fresh enqueue of it is admitted at the tail.
        $this->assertTrue($queue->enqueue('b'));
        $this->assertSame(['c', 'd', 'b'], $queue->pendingIds());

        $now = 2.0;
        $this->assertSame('c', $queue->dequeueDue());
        $now = 3.0;
        $this->assertSame('d', $queue->dequeueDue());
        $now = 4.0;
        $this->assertSame('b', $queue->dequeueDue());

        // Fully drained: head and storage reset, so a fresh cycle starts at
        // key 0 and the next dequeue reads the new front, not a stale index.
        $this->assertSame([], $queue->pendingIds());
        $this->assertTrue($queue->isEmpty());
        $this->assertTrue($queue->enqueue('fresh'));
        $this->assertSame(['fresh'], $queue->pendingIds());
        $this->assertSame(1, $queue->size());
        $now = 5.0;
        $this->assertSame('fresh', $queue->dequeueDue());
        $this->assertSame([], $queue->pendingIds());
    }

    /**
     * Acceptance grep-pin (phlix-musicbrainz-044): the reject path in
     * onMediaItemAdded() must probe membership through contains() and must
     * not call the whole-backlog snapshot at all. Token-scanned, so the
     * comment prose that NAMES the old shape cannot convict the pin.
     */
    public function testRejectPathProbesMembershipWithoutCopyingTheBacklog(): void
    {
        $source      = $this->readSource('src/MusicBrainzPlugin.php');
        $identifiers = $this->codeIdentifiers($this->methodBodyCode($source, 'onMediaItemAdded'));

        $this->assertArrayNotHasKey(
            'pendingIds',
            $identifiers,
            'The reject path must never copy the pending backlog (phlix-musicbrainz-044).'
        );
        $this->assertArrayHasKey(
            'contains',
            $identifiers,
            'The reject path must probe membership through the O(1) contains().'
        );
    }

    /**
     * Internal re-pin (phlix-musicbrainz-045): the queue source must never
     * call the list-shifting shape again — its only surviving trace in the
     * file is comment prose, which the token scan ignores by construction.
     */
    public function testQueueSourceNeverCallsTheShiftingShapeAgain(): void
    {
        $source      = $this->readSource('src/EnrichmentQueue.php');
        $identifiers = $this->codeIdentifiers($source);

        $this->assertArrayNotHasKey(
            'array_shift',
            $identifiers,
            'Dispatch must use the amortized dequeue head, never the shifting shape (phlix-musicbrainz-045).'
        );
    }

    /**
     * Read a repo source file for the token pins, failing loudly when it is
     * unreadable — an absent file must redden the pin, never void it.
     */
    private function readSource(string $relativePath): string
    {
        $path   = __DIR__ . '/../../' . $relativePath;
        $source = file_get_contents($path);
        $this->assertIsString($source, "Source pin requires a readable file at {$path}.");

        return $source;
    }

    /**
     * The code-only text of one method's body, located by walking
     * token_get_all() so braces inside comments or strings cannot shift the
     * slice; comments are dropped and string literals blanked, so the
     * extracted body carries code references only. Fails loudly when the
     * method is absent — a renamed call site must redden the pin, never make
     * the reject-path law silently vacuous.
     */
    private function methodBodyCode(string $source, string $methodName): string
    {
        $tokens = token_get_all($source);
        $total  = count($tokens);

        for ($i = 0; $i < $total; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
                continue;
            }

            $nameIndex = null;
            for ($j = $i + 1; $j < $total; $j++) {
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                    continue;
                }

                if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                    $nameIndex = $j;
                }

                break;
            }

            if ($nameIndex === null || $tokens[$nameIndex][1] !== $methodName) {
                continue;
            }

            $body    = '';
            $depth   = 0;
            $started = false;

            for ($k = $nameIndex + 1; $k < $total; $k++) {
                $token = $tokens[$k];

                if (is_array($token)) {
                    if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                        continue;
                    }

                    $text = $token[0] === T_CONSTANT_ENCAPSED_STRING ? '""' : $token[1];
                } else {
                    $text = $token;
                }

                if ($text === '{') {
                    $depth++;
                    $started = true;
                } elseif ($text === '}') {
                    $depth--;

                    if ($started && $depth === 0) {
                        // The slice is re-tokenized by codeIdentifiers(),
                        // which only sees code tokens when the text opens
                        // with a PHP tag — without it the whole body would
                        // scan as T_INLINE_HTML and the pins would be
                        // silently vacuous.
                        return "<?php\n" . $body;
                    }
                }

                if ($started) {
                    $body .= $text;
                }
            }

            $this->fail("Method {$methodName} body was not closed in the pinned source.");
        }

        $this->fail("Source pin requires method {$methodName}; it is absent from the pinned file.");
    }

    /**
     * Every T_STRING identifier appearing in the given (already comment-free)
     * code text — identifiers only, so neither comments nor string contents
     * can forge or fake a conviction.
     *
     * @return array<string, true>
     */
    private function codeIdentifiers(string $code): array
    {
        $names = [];

        foreach (token_get_all($code) as $token) {
            if (is_array($token) && $token[0] === T_STRING) {
                $names[$token[1]] = true;
            }
        }

        if ($names === []) {
            $this->fail(
                'An identifier scan found zero code tokens — the scanned text was not PHP code, '
                . 'so the pin would pass vacuously. Refusing.'
            );
        }

        return $names;
    }
}
