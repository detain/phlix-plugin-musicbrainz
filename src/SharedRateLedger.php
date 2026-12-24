<?php

/**
 * Cross-process (shared-flock) pacing ledger for the MusicBrainz client.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugin\MusicBrainz;

/**
 * File-backed cross-process pacing state — the next-slot stamp, the
 * rate-limit park window and its escalation level — guarded by one flock.
 *
 * M-MUSICBRAINZ-10 / S-mb-002: MusicBrainz's ~1 req/s etiquette is enforced
 * PER IP, and a resident phlix server runs several worker processes. Pacing
 * state that lives only in one process's statics lets every worker pay its
 * own 1 req/s and multiply the aggregate past the venue constraint, and a
 * 429 learned by one worker left the others bursting anyway. This ledger
 * makes both signals cross-process through one small state file:
 *
 *  - Shared per-host token buckets: {@see self::reserveSlotMs()} is an
 *    atomic read-modify-write under LOCK_EX, and the next-slot stamp it
 *    advances is keyed by the host actually dialled [S-mb-009 /
 *    musicbrainz-009] — the MusicBrainz, Cover Art Archive and
 *    archive.org legs each pay from their own budget, so a multi-hop
 *    artwork walk never starves the API's pacing. With N processes
 *    contending, each awarded slot of one host's bucket lands one delay
 *    after the previous one ACROSS all of them, so the aggregate rate is
 *    capped at the configured rate per host rather than multiplied by
 *    the worker count. (The bucket was chosen over a single-drainer
 *    flock election deliberately: the enrichment queue is per-process
 *    in-memory work, so an election would strand every non-elected
 *    worker's backlog — capping the shared request rate is what actually
 *    protects the IP.)
 *  - Shared backoff: {@see self::noteRateLimitedMs()} widens one park
 *    window that every reader honours before its next slot, and
 *    {@see self::noteSuccess()} clears it. Unlike the buckets this
 *    window is deliberately NOT keyed by host: a 429/503 is a signal
 *    against the client's IP, and a throttle learned from any service
 *    host parks every further dial — the conservative direction.
 *
 * Timestamps are monotonic milliseconds as handed in by the caller's clock.
 * The production clock is hrtime-based (CLOCK_MONOTONIC), which is
 * system-wide, so the stamps are comparable across processes on one machine;
 * tests drive both actors from one shared fake clock.
 *
 * Every operation degrades honestly: when the state file cannot be opened,
 * locked, read or written, the method reports unavailability (null / false /
 * 'unavailable') and the caller falls back to its per-process pacing. The
 * ledger never throws for an I/O reason — a temp-dir hiccup must not turn
 * into a hard enrichment failure. Corrupt bytes decode to the empty state,
 * and stamps further ahead than {@see self::STALE_HORIZON_MS} are dropped
 * (a state file cannot survive the monotonic clock's reboot reset, so a
 * far-future stamp is either pre-boot residue or garbage and must never
 * park the machine forever).
 *
 * @package Phlix\Plugin\MusicBrainz
 * @since 0.4.0
 *
 * @phpstan-type Bucket array{nextSlotMs: int}
 * @phpstan-type State array{buckets: array<array-key, mixed>, backoffUntilMs: int|null, backoffLevel: int}
 */
final class SharedRateLedger
{
    /**
     * Largest gap a stored stamp may legitimately have ahead of "now".
     * The bounded writers keep it inside this horizon in every ordinary
     * venue: a park window is capped at MusicBrainzApi::MAX_BACKOFF_MS
     * (60 s) and one honoured reservation — awarded or billed-refusal —
     * bills at most MAX_RATE_LIMIT_DELAY_MS (60 s) onto the next, so a real
     * award never lies more than 120 s ahead of the clock that wrote it.
     * (The pathological stack — many actors each billing a 60 s delay past
     * a 60 s window — can cross the horizon; the stamp then self-heals to
     * the window edge, which is still honoured, so what is lost is the
     * extra spacing, never the park itself.) Anything further out cannot be
     * reached by the live clock inside that bound — it is pre-reboot
     * residue or garbage — and is dropped instead of parking every caller
     * on the machine forever.
     */
    public const STALE_HORIZON_MS = 120000;

    /**
     * Bucket key for a reservation whose host could not be named
     * [S-mb-009 / musicbrainz-009]. A dial target that fails the host
     * read (an unparseable URL — the transport refuses those before any
     * byte leaves, so this is belt-only) shares the pacing bucket of the
     * primary API service rather than minting a throwaway key: the
     * conservative direction is "pay where the traffic already costs",
     * never "pace for free".
     */
    public const HOST_KEY_FALLBACK = 'musicbrainz.org';

    /**
     * @param string $statePath Absolute path of the shared state file. The
     *                          parent directory must exist and be writable;
     *                          the file itself is created lazily on the
     *                          first transaction.
     */
    public function __construct(private readonly string $statePath)
    {
    }

    /**
     * Absolute path of the state file this ledger coordinates through.
     */
    public function statePath(): string
    {
        return $this->statePath;
    }

    /**
     * Reserve the next pacing slot for ONE host across every process
     * sharing this file.
     *
     * [S-mb-009 / musicbrainz-009] The bucket is keyed by $hostKey (the
     * lowercase dial target of the exchange being paced — musicbrainz.org,
     * coverartarchive.org, archive.org, …), so a multi-hop artwork walk
     * spends the budget of the host it is actually dialling instead of
     * musicbrainz.org's. The park window and escalation level stay
     * host-wide: a 429/503 is a signal against the client's IP.
     *
     * The reservation IS the shared token bucket: the awarded slot is
     * max(now, this host's stored next-slot, stored park window) and the
     * stored stamp advances to slot + delayMs — all inside one LOCK_EX
     * critical section, so contending actors stack one delay apart instead
     * of co-firing.
     *
     * A refusal (the window lies further out than $maxWaitMs) consumes
     * nothing by default: the state is not written, mirroring the
     * per-process law that a refused attempt does not burn a slot
     * (phlix-musicbrainz-003). That law serves the caller that DEFERS
     * (throws); a caller that declares via $billRefusal that it will
     * HONOUR the refusal by parking and dialing at the window edge has
     * consumed a request, so the refusal bills its slot in the same
     * transaction instead — see the parameter docs.
     *
     * @param int    $delayMs   Spacing one reserved slot bills onto the next.
     * @param int    $nowMs     Monotonic millisecond stamp of the caller.
     * @param int    $maxWaitMs Largest park the caller may honour; beyond it
     *                          the reservation is refused.
     * @param string $hostKey   Lowercase host whose bucket pays for this
     *                          exchange [S-mb-009]; '' selects
     *                          {@see self::HOST_KEY_FALLBACK}.
     * @param bool   $billRefusal Set when the caller will HONOUR a refusal by
     *                          parking until the window edge and dialing
     *                          there. The dial is then a consumed request,
     *                          so the refusal bills its slot inside this
     *                          same LOCK_EX section (each further parked
     *                          actor is pushed one delay later instead of
     *                          co-firing at the edge). Leave false for a
     *                          caller that throws the refusal away: the
     *                          phlix-musicbrainz-003 law (a refused attempt
     *                          consumes nothing) is for deferrals, not for
     *                          parks that end in a dial.
     *
     * @return array{status: 'reserved'|'refused'|'unavailable', waitMs: int}
     *         'reserved'  — waitMs must elapse before the exchange;
     *         'refused'   — the window exceeds $maxWaitMs (waitMs reports
     *                       how far out it lies); nothing was consumed
     *                       unless $billRefusal was set, in which case the
     *                       honoured park has claimed the slot it will
     *                       dial on;
     *         'unavailable' — the state file could not be transacted, the
     *                       caller must degrade to per-process pacing.
     */
    public function reserveSlotMs(
        int $delayMs,
        int $nowMs,
        int $maxWaitMs,
        bool $billRefusal = false,
        string $hostKey = ''
    ): array {
        $bucketKey = $hostKey === '' ? self::HOST_KEY_FALLBACK : $hostKey;

        /** @var array{status: 'reserved'|'refused', waitMs: int}|null $outcome */
        $outcome = $this->transact(
            static function (array $state) use ($delayMs, $nowMs, $maxWaitMs, $billRefusal, $bucketKey): array {
                // Horizon-clamp every bucket against the CALLER's clock
                // before reading it (the single-stamp law, per host now).
                $buckets = self::freshBuckets($state['buckets'], $nowMs);
                $nextSlotMs = $buckets[$bucketKey]['nextSlotMs'] ?? $nowMs;
                $windowMs = self::freshOr($state['backoffUntilMs'], $nowMs);

                $slot = max($nowMs, $nextSlotMs);
                if ($windowMs !== null && $windowMs > $slot) {
                    $slot = $windowMs;
                }

                $waitMs = $slot - $nowMs;
                if ($waitMs > $maxWaitMs) {
                    if (!$billRefusal) {
                        return [null, ['status' => 'refused', 'waitMs' => $waitMs]];
                    }

                    // S-mb-002 r1: the caller declared it will park to this
                    // edge and DIAL there, so this exchange consumes a slot
                    // exactly like an award — bill it before returning, or
                    // every actor parked behind one window wakes at the same
                    // instant and co-fires unbilled.
                    $buckets[$bucketKey] = ['nextSlotMs' => $slot + $delayMs];
                    $state['buckets'] = $buckets;
                    $state['backoffUntilMs'] = $windowMs;

                    return [$state, ['status' => 'refused', 'waitMs' => $waitMs]];
                }

                // Persist the clamped bucket state alongside the award, so a
                // stale stamp self-heals on the first touch instead of being
                // re-dropped on every read.
                $buckets[$bucketKey] = ['nextSlotMs' => $slot + $delayMs];
                $state['buckets'] = $buckets;
                $state['backoffUntilMs'] = $windowMs;

                return [$state, ['status' => 'reserved', 'waitMs' => $waitMs]];
            }
        );

        return $outcome ?? ['status' => 'unavailable', 'waitMs' => 0];
    }

    /**
     * Current shared escalation level, or null when the file is unreachable.
     * The level is a bounded ladder (a cap-climbed int, reset by any
     * genuine success), so a pre-reboot carry-over is harmless here and is
     * not horizon-clamped.
     */
    public function backoffLevel(): ?int
    {
        /** @var int|null $level */
        $level = $this->transact(
            static fn (array $state): array => [null, $state['backoffLevel']]
        );

        return $level;
    }

    /**
     * Widen the shared park window every worker reading this file honours.
     *
     * The level climbs (bounded by $levelCap) and the window can only grow
     * — max of the stored expiry and now + parkMs — so one worker's park
     * is never shortened by another worker's smaller, later signal.
     *
     * @return bool False when the state could not be written (unavailable).
     */
    public function noteRateLimitedMs(int $parkMs, int $levelCap, int $nowMs): bool
    {
        /** @var bool|null $ok */
        $ok = $this->transact(
            static function (array $state) use ($parkMs, $levelCap, $nowMs): array {
                // The window is host-wide (an IP-level signal), but the
                // write still normalises every per-host bucket stamp the
                // decode handed back, exactly as the old single-bucket
                // line did — absent buckets stay absent, present ones are
                // clamped to the self-heal horizon.
                $state['buckets'] = self::freshBuckets($state['buckets'], $nowMs);
                $windowMs = self::freshOr($state['backoffUntilMs'], $nowMs);
                $state['backoffLevel'] = min($state['backoffLevel'] + 1, $levelCap);
                $untilMs = $nowMs + $parkMs;
                if ($windowMs === null || $windowMs < $untilMs) {
                    $windowMs = $untilMs;
                }
                $state['backoffUntilMs'] = $windowMs;

                return [$state, true];
            }
        );

        return $ok === true;
    }

    /**
     * Clear the shared park window and level after a genuine success — the
     * same shape the per-process law accepts (a 200 WITH a delivered body,
     * decided in MusicBrainzApi::observeRateSignals(); nothing else calls
     * this). The next-slot stamp is deliberately NOT rewound: the bucket
     * owes the rate it already awarded, success or not.
     *
     * @return bool False when the state could not be written (unavailable).
     */
    public function noteSuccess(): bool
    {
        /** @var bool|null $ok */
        $ok = $this->transact(
            static function (array $state): array {
                $state['backoffLevel'] = 0;
                $state['backoffUntilMs'] = null;

                return [$state, true];
            }
        );

        return $ok === true;
    }

    /**
     * Read-only snapshot of the shared state, or null when the file is
     * unreachable.
     *
     * @internal — tests only; no production consumer may bind on it.
     *
     * @return State|null
     */
    public function stateForTesting(): ?array
    {
        /** @var State|null $state */
        $state = $this->transact(
            static fn (array $state): array => [null, $state]
        );

        return $state;
    }

    /**
     * Drop the shared state file (test/embedder reset). A missing file is
     * an honest no-op; a file that refuses to die reports false.
     */
    public function clear(): bool
    {
        if (!file_exists($this->statePath)) {
            return true;
        }

        return @unlink($this->statePath);
    }

    /**
     * Run one exclusive-locked read-modify-write over the state file.
     *
     * The whole section — open, flock(LOCK_EX), decode, mutate, encode,
     * write — holds one file handle, so the lock drops automatically at
     * fclose even if this process dies mid-section. The lock is BLOCKING on
     * purpose: every critical section is a microsecond-scale small-file
     * rewrite, and a non-blocking arm would report "unavailable" under
     * perfectly ordinary contention, silently switching the aggregate cap
     * off exactly when several workers are busiest.
     *
     * @param \Closure(State): array{0: State|null, 1: mixed} $mutator
     *        Receives the decoded state and returns [newStateOrNull, result];
     *        a null newState skips the write-back (read-only or refused op).
     *
     * @return mixed The mutator's result, or null when the transaction could
     *               not run (open/lock/read/write failure) — the unavailable
     *               signal every public method degrades on.
     */
    private function transact(\Closure $mutator): mixed
    {
        $handle = @fopen($this->statePath, 'c+');
        if ($handle === false) {
            return null;
        }

        if (!@flock($handle, LOCK_EX)) {
            fclose($handle);

            return null;
        }

        $state = self::decodeState($handle);
        [$newState, $result] = $mutator($state);

        if ($newState !== null && !self::writeState($handle, $newState)) {
            flock($handle, LOCK_UN);
            fclose($handle);

            return null;
        }

        flock($handle, LOCK_UN);
        fclose($handle);

        return $result;
    }

    /**
     * A stamp is fresh when it lies no further ahead of $nowMs than the
     * self-heal horizon; stale (or absent) stamps collapse to null.
     */
    private static function freshOr(?int $stampMs, int $nowMs): ?int
    {
        return $stampMs !== null && $stampMs <= $nowMs + self::STALE_HORIZON_MS
            ? $stampMs
            : null;
    }

    /**
     * Normalise the per-host bucket map [S-mb-009], run inside every
     * mutating transaction against the CALLER's clock — the same law the
     * single pre-009 stamp honoured: a non-canonical key (garbage from a
     * foreign writer), a malformed bucket row, or a stamp past the
     * self-heal horizon is dropped — absent is the honest empty bucket.
     * Surviving rows are rewritten in canonical shape so the transaction's
     * write-back persists the clamp (a stale stamp self-heals on the first
     * touch instead of being re-dropped on every read).
     *
     * @param array<array-key, mixed> $buckets
     *
     * @return array<string, Bucket>
     */
    private static function freshBuckets(array $buckets, int $nowMs): array
    {
        $clean = [];
        foreach ($buckets as $key => $bucket) {
            if (!is_string($key) || !self::isBucketKey($key) || !is_array($bucket)) {
                continue;
            }

            $stamp = $bucket['nextSlotMs'] ?? null;
            if (!is_int($stamp)) {
                continue;
            }

            $fresh = self::freshOr($stamp, $nowMs);
            if ($fresh === null) {
                continue;
            }

            $clean[$key] = ['nextSlotMs' => $fresh];
        }

        return $clean;
    }

    /**
     * Bucket-key grammar: the lowercase dial host, optionally with its
     * port. Sourced from parse_url on a pinned-https URL, so it is always
     * canonical; this gate only keeps FOREIGN file bytes from minting
     * junk keys.
     */
    private static function isBucketKey(string $key): bool
    {
        return preg_match('/\A[a-z0-9](?:[a-z0-9._-]*[a-z0-9])?(?::[0-9]{1,5})?\z/', $key) === 1;
    }

    /**
     * Decode the state file, treating absent, unreadable, foreign or
     * half-written bytes as the empty state (self-heal on next write).
     *
     * [S-mb-009] The next-slot stamp became a per-host bucket map; a file
     * still carrying the pre-009 single-stamp shape decodes to the empty
     * state (the `buckets` key is absent, so the shape gate refuses it),
     * and the first reservation rewrites it in the new shape — one lost
     * pacing stamp on a plugin upgrade, never a wedge. Bucket ROWS are
     * not policed here: like the park window's stamp, they are horizon-
     * clamped against the caller's clock inside each transaction (see
     * {@see self::freshBuckets()}), so the decode never consults a clock
     * the caller does not own.
     *
     * @param resource $handle
     *
     * @return State
     */
    private static function decodeState($handle): array
    {
        $empty = ['buckets' => [], 'backoffUntilMs' => null, 'backoffLevel' => 0];

        rewind($handle);
        $raw = stream_get_contents($handle);
        if (!is_string($raw) || $raw === '') {
            return $empty;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return $empty;
        }

        $buckets = $decoded['buckets'] ?? null;
        $backoffLevel = $decoded['backoffLevel'] ?? null;
        $backoffUntilMs = $decoded['backoffUntilMs'] ?? null;
        if (
            !is_array($buckets)
            || !is_int($backoffLevel)
            || ($backoffUntilMs !== null && !is_int($backoffUntilMs))
        ) {
            return $empty;
        }

        return [
            'buckets' => $buckets,
            'backoffUntilMs' => $backoffUntilMs,
            'backoffLevel' => $backoffLevel,
        ];
    }

    /**
     * Rewrite the whole state under the held lock.
     *
     * @param resource $handle
     * @param State $state
     */
    private static function writeState($handle, array $state): bool
    {
        $json = json_encode($state);
        if ($json === false) {
            return false;
        }

        rewind($handle);
        if (ftruncate($handle, 0) === false) {
            return false;
        }

        return fwrite($handle, $json) === strlen($json);
    }
}
