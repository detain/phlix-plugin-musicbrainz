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
}
