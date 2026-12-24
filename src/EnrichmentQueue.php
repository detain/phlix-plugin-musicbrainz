<?php

/**
 * Throttled, deferred enrichment queue.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugin\MusicBrainz;

/**
 * Bounded FIFO queue of media-item IDs awaiting MusicBrainz enrichment,
 * with a hard minimum spacing between dispatches.
 *
 * The scan/job worker fires `MediaItemAdded` once per newly-persisted file.
 * Enriching inline inside that handler would serialize the entire scan on
 * MusicBrainz's 1-request-per-second etiquette (a 1000-track library would
 * add tens of minutes to every scan and stall the worker's event loop). So
 * the handler only ever *enqueues* here; a background drain (a Workerman
 * timer in production, or an explicit {@see MusicBrainzPlugin::drainOne()}
 * call in tests) pulls at most one item per interval.
 *
 * The queue is deliberately instance-scoped (NOT static): it lives for the
 * lifetime of the plugin instance in a resident worker and is bounded by
 * {@see self::$maxSize} so a runaway scan can never grow it without limit.
 *
 * Dispatch is gated TWICE (phlix-musicbrainz-006): by the spacing floor AND
 * by an in-flight window. On the host every timer callback runs in a fresh
 * coroutine, so spacing alone released legs faster than they finished — a
 * full leg spans ~5 paced slots, and each overlapping leg pinned its loaded
 * row and parsed copy while contending the API's per-host semaphore. The
 * window (default {@see self::DEFAULT_IN_FLIGHT_WINDOW}, the semaphore size)
 * is a hard second gate: a dispatched id stays in the in-flight ledger until
 * the drain reports completion via {@see self::completeLeg()} — success and
 * failure alike — and no new leg starts while the ledger is at the cap. The
 * maxSize bound covers PENDING ids only; in-flight ids never count against
 * it, so draining can never shrink the admission budget.
 *
 * @package Phlix\Plugin\MusicBrainz
 * @since 0.4.0
 */
final class EnrichmentQueue
{
    /**
     * MusicBrainz asks for no more than one request per second; the drain
     * spacing floor enforces that regardless of a misconfigured setting.
     */
    private const MIN_INTERVAL_FLOOR_SECONDS = 1.0;

    /**
     * Default in-flight dispatch window: the API layer's per-host semaphore
     * size (MusicBrainzApi::MAX_CONCURRENT_PER_HOST, the 2-permit law). A
     * pinning test guards the pairing, so changing either side alone reddens
     * until both move together.
     */
    public const DEFAULT_IN_FLIGHT_WINDOW = 2;

    /**
     * Bound on park-refusal requeues per item (phlix-musicbrainz-014): a
     * refused leg head-reinserts its id so the item is retried when the
     * backoff window clears, but an item that keeps hitting a refused park
     * must not loop through the drain forever — after this many refusals
     * without a dial the id is dropped like any other failed leg. A FRESH
     * {@see self::enqueue()} of the same id restarts the budget (it is new
     * user work, not the old retry).
     */
    public const MAX_REQUEUE_ATTEMPTS = 3;

    /**
     * @var array<int, string> FIFO of pending media-item IDs, consumed from
     *      {@see self::$head} forward. A dispatch unsets its own entry instead
     *      of shifting the list (phlix-musicbrainz-045): surviving keys stay
     *      contiguous from the head, so count() remains the exact pending
     *      total and no dispatch reindexes the backlog the way array_shift()
     *      rehashed up to maxSize survivors every time.
     */
    private array $queue = [];

    /**
     * Index of the oldest surviving entry in {@see self::$queue} — the
     * amortized dequeue head (phlix-musicbrainz-045). It advances one slot
     * per dispatch and both it and the array storage reset when the last
     * entry is consumed, so a fresh cycle starts at key 0 after every full
     * drain and the keys never drift unbounded across drain cycles.
     */
    private int $head = 0;

    /** @var array<string, true> Membership set for O(1) deduplication. */
    private array $pending = [];

    /** @var array<string, true> Dispatched ids whose legs have not completed. */
    private array $inFlight = [];

    /**
     * Park-refusal attempt counts per requeued id (phlix-musicbrainz-014):
     * how many refused parks a leg has already spent this id. Cleared when
     * the id leaves the queue after a real dial (success OR failure) or when
     * a fresh enqueue restarts the budget.
     *
     * @var array<string, int>
     */
    private array $requeueAttempts = [];

    /** Monotonic timestamp (seconds) of the last dispatch, null if none yet. */
    private ?float $lastDispatchedAt = null;

    /** Minimum seconds that must elapse between two dispatches. */
    private float $minIntervalSeconds;

    /** Hard cap on PENDING items to bound memory in a long-lived worker. */
    private int $maxSize;

    /** Maximum concurrent in-flight legs (dispatch window, floor 1). */
    private int $inFlightWindow;

    /** @var callable(): float Monotonic clock returning seconds. */
    private $clock;

    /**
     * @param float                 $minIntervalSeconds Requested spacing; clamped up to the 1s floor.
     * @param int                   $maxSize            Maximum PENDING items (in-flight ids excluded).
     * @param (callable(): float)|null $clock           Injectable monotonic clock (seconds) for tests.
     * @param int                   $inFlightWindow     Maximum concurrent in-flight legs; clamped up to 1.
     */
    public function __construct(
        float $minIntervalSeconds = 1.0,
        int $maxSize = 10000,
        ?callable $clock = null,
        int $inFlightWindow = self::DEFAULT_IN_FLIGHT_WINDOW
    ) {
        $this->minIntervalSeconds = max(self::MIN_INTERVAL_FLOOR_SECONDS, $minIntervalSeconds);
        $this->maxSize = max(1, $maxSize);
        $this->inFlightWindow = max(1, $inFlightWindow);
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1_000_000_000.0;
    }

    /**
     * Add a media-item ID to the queue.
     *
     * Deduplicates against items already pending and refuses to grow past
     * {@see self::$maxSize}. The cap and the dedup set are PENDING-scoped:
     * an id already dispatched (in-flight) is neither counted nor deduped,
     * exactly as before the window law (phlix-musicbrainz-006 keeps the
     * admission semantics unchanged — only dispatch gains a gate).
     *
     * @param string $itemId Media item UUID.
     *
     * @return bool True if the item was accepted, false if dropped (duplicate
     *              or queue full).
     */
    public function enqueue(string $itemId): bool
    {
        if ($itemId === '' || isset($this->pending[$itemId])) {
            return false;
        }

        if (count($this->queue) >= $this->maxSize) {
            return false;
        }

        $this->queue[] = $itemId;
        $this->pending[$itemId] = true;
        // phlix-musicbrainz-014: a fresh enqueue is NEW user work — it
        // restarts the park-refusal budget rather than inheriting the
        // counter of an earlier retry cycle for the same id.
        unset($this->requeueAttempts[$itemId]);

        return true;
    }

    /**
     * O(1) membership probe over PENDING ids (phlix-musicbrainz-044): reads
     * the dedup set the queue already keeps instead of copying and scanning
     * the whole backlog. This is the answer the queue-full warn path in
     * {@see MusicBrainzPlugin::onMediaItemAdded()} needs per rejected event;
     * the same check as `in_array($id, $this->pendingIds(), true)` at a
     * fraction of the cost, and it is exactly the pending scope (a dispatched
     * id is no longer pending even while its leg is still in flight).
     */
    public function contains(string $itemId): bool
    {
        return isset($this->pending[$itemId]);
    }

    /**
     * Pop the next item ONLY if the minimum interval since the last dispatch
     * has elapsed AND the in-flight window has a free slot; otherwise return
     * null (throttled / window-full).
     *
     * Two gates, one guarantee: the spacing releases at most one item per
     * {@see self::$minIntervalSeconds}, and the window ledger refuses to
     * start a leg while {@see self::$inFlight} already holds
     * {@see self::$inFlightWindow} unfinished ones — so the drain can never
     * outrun the API semaphore no matter how many timer coroutines tick
     * (phlix-musicbrainz-006). A dispatched id is stamped in-flight here; it
     * leaves the ledger only via {@see self::completeLeg()}.
     *
     * The pop itself is the amortized dequeue head (phlix-musicbrainz-045):
     * the dispatched entry is unset and the head advances one slot, so a
     * dispatch costs O(1) no matter how deep the pending backlog sits.
     *
     * @return string|null Next media-item UUID, or null when the queue is
     *                     empty, the caller is still inside the cool-down,
     *                     or every window slot is in flight.
     */
    public function dequeueDue(): ?string
    {
        if ($this->queue === []) {
            return null;
        }

        if (count($this->inFlight) >= $this->inFlightWindow) {
            return null;
        }

        $now = ($this->clock)();
        if ($this->lastDispatchedAt !== null && ($now - $this->lastDispatchedAt) < $this->minIntervalSeconds) {
            return null;
        }

        $itemId = $this->queue[$this->head];
        unset($this->queue[$this->head], $this->pending[$itemId]);

        if ($this->queue === []) {
            // Reassign a FRESH empty array, not merely the unset emptied it:
            // PHP's auto-increment counter survives unset(), so the next
            // cycle's enqueue would otherwise land at a stale high key and
            // the head would read a slot that never exists.
            $this->queue = [];
            $this->head  = 0;
        } else {
            $this->head++;
        }
        $this->inFlight[$itemId] = true;
        $this->lastDispatchedAt = $now;

        return $itemId;
    }

    /**
     * Report a dispatched leg as finished (success OR failure) and free its
     * window slot. The drain calls this exactly once per released id; an
     * unknown id is an honest no-op (returns false) so a completion landing
     * after a queue rebuild that did not carry the ledger cannot corrupt
     * accounting.
     */
    public function completeLeg(string $itemId): bool
    {
        if (!isset($this->inFlight[$itemId])) {
            return false;
        }

        unset($this->inFlight[$itemId]);

        // phlix-musicbrainz-014: a leg that ended in a park refusal requeued
        // the id BEFORE this release (it is pending again) — its refusal
        // budget must survive until the item actually leaves the queue. A
        // leg that dialled (success OR genuine failure) consumed the item:
        // its counter clears here.
        if (!isset($this->pending[$itemId])) {
            unset($this->requeueAttempts[$itemId]);
        }

        return true;
    }

    /**
     * Head-reinsert the id of a leg that hit a rate-limit park refusal
     * (phlix-musicbrainz-014): the item goes back at the FRONT of the
     * pending FIFO — the slot its own dispatch just freed below the head
     * (phlix-musicbrainz-045 storage law) — so it is retried when the
     * backoff window clears instead of being consumed by the refusal.
     *
     * The requeue is BOUNDED: after {@see self::MAX_REQUEUE_ATTEMPTS}
     * refused parks without a dial the id is dropped like any other failed
     * leg, so a permanently-unhonourable window cannot loop one item
     * through the drain forever. The caller must invoke this BEFORE
     * {@see self::completeLeg()} frees the window slot (the drain's catch
     * runs before its finally), so a requeued id is still stamped in-flight
     * here and the release lands on it correctly.
     *
     * @param string $itemId The dispatched id whose leg was refused.
     *
     * @return bool True if the item is pending again (requeued, or a fresh
     *              duplicate already re-added it); false if it was dropped
     *              (attempt bound reached, or the queue is at its cap).
     */
    public function requeueHead(string $itemId): bool
    {
        if ($itemId === '') {
            return false;
        }

        $attempts = ($this->requeueAttempts[$itemId] ?? 0) + 1;

        if ($attempts >= self::MAX_REQUEUE_ATTEMPTS) {
            unset($this->requeueAttempts[$itemId]);

            return false;
        }

        if (isset($this->pending[$itemId])) {
            // A duplicate enqueue during the leg already booked the retry;
            // carry the attempt count and leave the pending entry alone.
            $this->requeueAttempts[$itemId] = $attempts;

            return true;
        }

        if (count($this->queue) >= $this->maxSize) {
            unset($this->requeueAttempts[$itemId]);

            return false;
        }

        if ($this->queue === []) {
            $this->queue = [$itemId];
            $this->head    = 0;
        } elseif ($this->head > 0) {
            // The slot immediately below the head is the one this leg's
            // dispatch unset; every slot below the head is free storage, so
            // writing there and stepping the head back one keeps the keys
            // contiguous (phlix-musicbrainz-045) and makes this id the next
            // due dispatch.
            $this->queue[$this->head - 1] = $itemId;
            $this->head--;
        } else {
            // Rebuild race (configure() replaced the queue mid-leg): the
            // fresh instance has head 0 over a carried backlog, so no free
            // slot exists below the head. Reindex the FIFO and unshift —
            // the O(n) copy belongs to this rare leg-rebuild overlap only,
            // and the head-reinsert law still holds.
            array_unshift($this->queue, $itemId);
        }
        $this->pending[$itemId]        = true;
        $this->requeueAttempts[$itemId] = $attempts;

        return true;
    }

    /**
     * Park-refusal attempts recorded for a pending id (0 when none) —
     * test/observability seam for the bounded-requeue law
     * (phlix-musicbrainz-014).
     */
    public function attemptsFor(string $itemId): int
    {
        return $this->requeueAttempts[$itemId] ?? 0;
    }

    /**
     * Seed a leg as already in-flight without dispatching it (rebuild
     * carry-over): {@see MusicBrainzPlugin::configure()} re-adopts the
     * pre-rebuild ledger so a leg completing after a settings save frees the
     * slot on the queue that will service it. Idempotent per id.
     */
    public function adoptInFlight(string $itemId): void
    {
        $this->inFlight[$itemId] = true;
    }

    /**
     * Number of legs currently dispatched-but-not-completed.
     */
    public function inFlightCount(): int
    {
        return count($this->inFlight);
    }

    /**
     * Snapshot of the in-flight item IDs (rebuild carry-over seam).
     *
     * @return list<string>
     */
    public function inFlightIds(): array
    {
        return array_keys($this->inFlight);
    }

    /**
     * Configured in-flight dispatch window (post-clamp).
     */
    public function inFlightWindow(): int
    {
        return $this->inFlightWindow;
    }

    /**
     * Number of items currently queued.
     */
    public function size(): int
    {
        return count($this->queue);
    }

    /**
     * FIFO snapshot of the pending item IDs (M-MUSICBRAINZ-25): lets
     * MusicBrainzPlugin — the queue's holder — survive a settings-save
     * rebuild without losing the backlog: its
     * {@see MusicBrainzPlugin::configure()} re-enqueues exactly this list
     * onto the fresh queue instead of dropping every awaited enrichment.
     *
     * The snapshot re-builds the zero-based list from the sparse FIFO storage
     * (the dequeue head consumes entries below it, phlix-musicbrainz-045);
     * that deliberate O(n) copy belongs to the once-per-rebuild seam only.
     * The per-event queue-full probe never copies the backlog — it reads
     * {@see self::contains()} instead (phlix-musicbrainz-044).
     *
     * The list is read in KEY order, not insertion order: a park-refusal
     * head-reinsert (phlix-musicbrainz-014) legally writes a pending entry
     * into the free slot immediately below the head, which PHP's hash then
     * carries AFTER the older survivors in insertion order. Dispatch reads
     * {@see self::$queue} by key and is unaffected; a plain array_values()
     * snapshot would silently strand the requeued head item at the TAIL of
     * the carry-over backlog a settings rebuild re-enqueues. Keys stay
     * contiguous from the head under every operation (append at the tail,
     * unset-and-advance at the head, requeue at head-1, array_unshift only
     * on the head==0 rebuild race), so the walk needs no gap checks.
     *
     * @return list<string>
     */
    public function pendingIds(): array
    {
        $ids = [];
        $keys = array_keys($this->queue);
        sort($keys, SORT_NUMERIC);
        foreach ($keys as $key) {
            $ids[] = $this->queue[$key];
        }

        return $ids;
    }

    /**
     * Whether the queue is at its hard cap (new distinct items are refused).
     */
    public function isFull(): bool
    {
        return count($this->queue) >= $this->maxSize;
    }

    /**
     * Configured hard cap on queued items.
     */
    public function maxSize(): int
    {
        return $this->maxSize;
    }

    /**
     * Whether the queue is empty.
     */
    public function isEmpty(): bool
    {
        return $this->queue === [];
    }

    /**
     * Effective minimum spacing between dispatches, in seconds (post-clamp).
     */
    public function minIntervalSeconds(): float
    {
        return $this->minIntervalSeconds;
    }
}
