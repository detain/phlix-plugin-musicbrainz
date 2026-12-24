<?php

/**
 * MusicBrainz metadata plugin entry class.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugin\MusicBrainz;

use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\MediaItem;
use Phlix\Shared\Events\Library\MediaItemAdded;
use Phlix\Shared\Plugin\ConfigurableInterface;
use Phlix\Shared\Plugin\LifecycleInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * MusicBrainz metadata enrichment plugin for Phlix.
 *
 * Subscribes to {@see MediaItemAdded} (`phlix.library.item.added`) — the
 * PER-ITEM event the scanner fires as each new file is persisted — and
 * enriches music tracks with metadata from MusicBrainz and the Cover Art
 * Archive. The scanner dispatches the event only for genuinely-new inserts,
 * so a rescan of existing items does NOT re-enrich them, and no admin
 * action, route or CLI command calls {@see self::enrichItem()} today: it is
 * public so host code CAN enrich one item synchronously, but the shipped
 * host has no such caller (see the Backfill section of the README).
 *
 * ## Why NOT `LibraryScanCompleted`
 *
 * The plugin previously subscribed to `LibraryScanCompleted`, reading
 * `$event->itemIds`/`$event->profileId` — properties that event never had
 * (it carries only aggregate counts), so the handler raised a TypeError. The
 * per-item `MediaItemAdded` is the correct hook and carries the real
 * `mediaItemId`.
 *
 * ## Deferred, throttled enrichment (never inline during a scan)
 *
 * MusicBrainz asks for no more than one request per second. Enriching inline
 * inside the `MediaItemAdded` handler would serialize the whole scan on that
 * 1-req/s budget and stall the worker's event loop. So the handler ONLY
 * enqueues the item ({@see EnrichmentQueue}); a background drain
 * ({@see self::drainOne()}, driven by a `Workerman\Timer` in production)
 * releases at most one item per interval. The release is additionally gated
 * on the in-flight window (phlix-musicbrainz-006): on the host each timer
 * callback runs in a fresh coroutine, so spacing alone let 5-6+ legs
 * overlap — each pinning its loaded row while contending the API semaphore.
 * A dispatched id holds its window slot until the leg completes (success OR
 * failure), and {@see EnrichmentQueue::DEFAULT_IN_FLIGHT_WINDOW} equals the
 * semaphore size.
 *
 * ## onEnable is cheap ("wire", not "connect")
 *
 * {@see self::onEnable()} does NO network/DB I/O — it only resolves the
 * logger and item repository from the container, so every worker can run it
 * safely at boot. The actual HTTP ("connect") happens lazily in the
 * drain, through the venue-gated {@see HttpClient} — whose blocking cURL
 * arm, not its async arm, is the transport on every production leg
 * (registered posture: phlix-server docs/dev/BLOCKING_IO_EXCEPTIONS.md,
 * Exception 21).
 *
 * @package Phlix\Plugin\MusicBrainz
 * @since 0.1.0
 */
final class MusicBrainzPlugin implements LifecycleInterface, ConfigurableInterface
{
    /**
     * Media-item types this plugin enriches. `track` is the concrete
     * `media_items.type` the scanner assigns to music files (the value
     * carried by {@see MediaItemAdded::$type}); the others are accepted
     * defensively for library variants.
     */
    private const MUSIC_TYPES = ['track', 'album', 'music', 'audio'];

    private ?ItemRepository $itemRepository = null;
    private LoggerInterface $logger;
    private MusicBrainzSettings $settings;
    private MusicBrainzApi $api;
    private MetadataEnricher $enricher;
    private EnrichmentQueue $queue;
    private bool $enabled = false;
    private bool $drainTimerStarted = false;
    private ?int $drainTimerId = null;
    /**
     * Test seam for the arm step (phlix-musicbrainz-016): when set, the
     * arming helper calls this instead of `\Workerman\Timer::add()`.
     * Signature `fn(float $intervalSeconds, callable(): void $tick): mixed`
     * — only an int return counts as a successful arm.
     *
     * @var (callable(float, callable(): void): mixed)|null
     */
    private $drainTimerAddSeam;
    /**
     * Test seam for the delete step: when set, the disarm helper calls this
     * instead of `\Workerman\Timer::del()`. Signature `fn(int $timerId): void`.
     *
     * @var (callable(int): void)|null
     */
    private $drainTimerDelSeam;
    /** MBS-10: one-time warning latch for the queue-cap refusal. */
    private bool $queueFullWarned = false;
    /** MBS-21: one-time warning latch for the isConfigured() decline. */
    private bool $declineWarned = false;
    /**
     * phlix-musicbrainz-010: one-time warning latch for the enrich leg of
     * the isConfigured() decline (same latch period as $declineWarned,
     * separate one-shot so each decline path speaks exactly once).
     */
    private bool $enrichDeclineWarned = false;
    /**
     * phlix-musicbrainz-010: one-time warning latch for the unwired item
     * repository decline in enrichItem() — the second silent null path the
     * README/manifest "logs one warning" promise must hold on.
     */
    private bool $enrichUnwiredWarned = false;

    /**
     * @param MusicBrainzSettings|null $settings Initial settings (loaded from DB on enable)
     * @param LoggerInterface|null $logger Optional PSR-3 logger
     */
    public function __construct(
        ?MusicBrainzSettings $settings = null,
        ?LoggerInterface $logger = null
    ) {
        $this->settings = $settings ?? new MusicBrainzSettings();
        $this->logger = $logger ?? new NullLogger();
        $this->api = $this->buildApi();
        $this->enricher = new MetadataEnricher($this->api, $this->settings, $this->logger);
        $this->queue = $this->buildQueue();
    }

    /**
     * Install fake implementations of the drain timer's arm/release steps
     * (phlix-musicbrainz-016/046/047).
     *
     * @internal Host code must NEVER call this. The plugin's own test suite
     *           replaces `Workerman\Timer` behaviour because arm-failure
     *           retry, empty-queue disarm and re-enable re-arm cannot be
     *           reproduced under PHPUnit without a live event loop; the
     *           seam callables are read exactly where the real Timer calls
     *           would be.
     *
     * @param (callable(float, callable(): void): mixed)|null $add Stands in for Timer::add; int return = armed
     * @param (callable(int): void)|null                      $del Stands in for Timer::del
     *
     * @return void
     */
    public function setDrainTimerSeamsForTesting(?callable $add, ?callable $del): void
    {
        $this->drainTimerAddSeam = $add;
        $this->drainTimerDelSeam = $del;
    }

    /**
     * Configure the plugin from a settings array (persisted in the DB
     * by the plugin loader and passed back on enable).
     *
     * @param array<string, mixed> $settings Key-value settings from plugins.settings_json
     *
     * @return void
     */
    public function configure(array $settings): void
    {
        $this->settings = MusicBrainzSettings::fromArray($settings);
        // M-MUSICBRAINZ-26: one enabled-truth. The settings object already
        // parses the raw value strictly (parseStrictBool, M-MUSICBRAINZ-37:
        // a parse, not a cast — bool, int 0/1 and the legacy strings
        // 'true'/'false'/'1'/'0' take the value they spell, all else falls
        // to the fail-closed default). Re-reading the raw array with a
        // strict === true compare gave plugin and settings a split vote for
        // any accepted truthy non-bool shape (e.g. 1) — the plugin stayed
        // dead while the admin UI showed it enabled.
        $this->enabled = $this->settings->enabled;
        // A fresh configuration may fix (or re-break) the gate: re-arm the
        // one-time decline warnings (enqueue leg, enrich leg, and the
        // unwired-repository leg) so the operator hears about the new state.
        $this->declineWarned = false;
        $this->enrichDeclineWarned = false;
        $this->enrichUnwiredWarned = false;

        // M-MUSICBRAINZ-25: a settings save rebuilds the throttle/spacing,
        // but the pending backlog is USER work — dropping it meant every
        // admin keystroke silently cancelled all awaited enrichments (while
        // the armed drain timer kept ticking an empty queue). Snapshot,
        // rebuild, then re-enqueue in FIFO order; the fresh queue's own
        // dedup and size cap apply to the carry-over.
        $backlog = $this->queue->pendingIds();
        // phlix-musicbrainz-006: legs dispatched BEFORE the rebuild still
        // own window slots. Carry the in-flight ledger too — otherwise the
        // completion (which lands on the new instance) releases an id the
        // new queue never tracked, the slot leaks on the old one, and the
        // window silently deadlocks as carry-over ghosts fill it.
        $inFlight = $this->queue->inFlightIds();
        $this->queue = $this->buildQueue();
        foreach ($backlog as $itemId) {
            $this->queue->enqueue($itemId);
        }
        foreach ($inFlight as $itemId) {
            $this->queue->adoptInFlight($itemId);
        }

        // Rebuild API client + throttle from new settings.
        $this->api = $this->buildApi();
        $this->enricher = new MetadataEnricher($this->api, $this->settings, $this->logger);

        // MBS-11: the live drain timer was armed at the OLD interval; del it
        // and re-add at the rebuilt queue's interval. Disarm resets the
        // armed state first, so repeat configure() never double-arms.
        // phlix-musicbrainz-046/047: the re-arm follows WORK, not history —
        // an armed-but-empty timer is released instead of re-ticking on
        // nothing, and a carry-over backlog re-arms even when the
        // pre-rebuild timer was already empty-disarmed or failed to arm.
        $this->disarmDrainTimer();
        if (!$this->queue->isEmpty()) {
            $this->ensureDrainTimerStarted();
        }
    }

    /**
     * {@inheritdoc}
     *
     * Cheap "wire" step ONLY: resolve services from the container. No network,
     * DB, or migration work happens here, so every worker can run it safely at
     * boot. The blocking-I/O posture of the legs that DO run later (the
     * drain's bounded blocking cURL on production venues) is the registered
     * exception: phlix-server docs/dev/BLOCKING_IO_EXCEPTIONS.md, Exception 21
     * — the same authority {@see HttpClient}'s header cites).
     */
    public function onEnable(ContainerInterface $container): void
    {
        if ($this->logger instanceof NullLogger) {
            $logger = $container->get(LoggerInterface::class);
            $this->logger = $logger instanceof LoggerInterface ? $logger : new NullLogger();
            // The API client bakes its logger at construction, so adopting a
            // REAL logger without rebuilding it would leave every api-layer
            // warning (refused image URLs, rate backoff, malformed payloads)
            // flowing to the discarded NullLogger. The rebuild is gated on
            // having actually adopted one: while the sink stays a NullLogger
            // there is nothing to rebind, and the fresh enricher below keeps
            // its old (possibly host-injected) api.
            if (!$this->logger instanceof NullLogger) {
                $this->api = $this->buildApi();
            }
            $this->enricher = new MetadataEnricher($this->api, $this->settings, $this->logger);
        }

        $itemRepo = $container->get(ItemRepository::class);
        $this->itemRepository = $itemRepo instanceof ItemRepository ? $itemRepo : null;

        // phlix-musicbrainz-047, scoped intra-instance by phlix-musicbrainz-017:
        // a disable→enable cycle ON THIS SAME OBJECT disarms (onDisable) but
        // KEEPS the queue — without this re-arm a carried backlog would wait
        // for a fresh MediaItemAdded that may never arrive. That cycle never
        // happens on the host: PluginLoader::enable() instantiates a fresh
        // entry class on every enable (phlix-server
        // src/Plugins/PluginLoader.php:485) and disable() forgets the old
        // instance, so re-enable always starts from an empty queue and the
        // backlog is dropped — the user-visible law the README and plugin.json
        // state. Both halves are pinned by MusicBrainzPluginDisableTest.
        // An empty queue stays disarmed (the idle-tick law of
        // phlix-musicbrainz-046): the next enqueue arms via
        // {@see self::onMediaItemAdded()}.
        if (!$this->queue->isEmpty()) {
            $this->ensureDrainTimerStarted();
        }

        $this->logger->info('MusicBrainz: plugin enabled', [
            'user_agent' => Log::logSafe($this->settings->userAgent),
            'auto_enrich' => $this->settings->autoEnrich,
            'fetch_album_art' => $this->settings->fetchAlbumArt,
            'search_depth' => $this->settings->searchDepth,
        ]);
    }

    /**
     * {@inheritdoc}
     */
    public function onDisable(): void
    {
        // M-MUSICBRAINZ-26: disabling a resident plugin used to leak the
        // drain timer — it kept ticking drainOne() forever, and the armed
        // flag stayed set so a later re-enable could not re-arm cleanly.
        // Tear the timer down (when its id was captured and a loop is
        // alive), reset the arming state and clear the enabled bit. The
        // queue contents survive only with THIS instance (see the 047 note
        // in onEnable()): the host discards the instance on disable and
        // builds a fresh one on re-enable (PluginLoader.php:485), so the
        // backlog an operator sees is dropped, never carried.
        $this->disarmDrainTimer();
        $this->enabled = false;
        $this->itemRepository = null;
        $this->logger->info('MusicBrainz: plugin disabled');
    }

    /**
     * Return the event subscriptions for this plugin.
     *
     * @return array<class-string, string|callable>
     */
    public function subscribedEvents(): array
    {
        return [
            MediaItemAdded::class => 'onMediaItemAdded',
        ];
    }

    /**
     * Handle a newly-added media item: enqueue it for deferred, throttled
     * enrichment. Does NO network/DB work — enrichment happens later in
     * {@see self::drainOne()} so a scan is never serialized on MusicBrainz's
     * 1-req/s budget.
     *
     * @param MediaItemAdded $event
     *
     * @return void
     */
    public function onMediaItemAdded(MediaItemAdded $event): void
    {
        if (!in_array($event->type, self::MUSIC_TYPES, true)) {
            return;
        }

        if (!$this->isConfigured()) {
            // MBS-21: speak the silence, once, so a missing/invalid
            // user_agent does not read as "plugin working, found nothing".
            if (!$this->declineWarned) {
                $this->declineWarned = true;
                $this->logger->warning(
                    'MusicBrainz: enrichment skipped; plugin is not configured '
                    . '(needs enabled and a user_agent containing a contact URL). '
                    . 'Further skips are not logged.'
                );
            }

            return;
        }

        if (!$this->settings->autoEnrich) {
            return;
        }

        if ($this->queue->enqueue($event->mediaItemId)) {
            $this->logger->debug('MusicBrainz: queued media item for enrichment', [
                'media_item_id' => $event->mediaItemId,
                'queue_size' => $this->queue->size(),
            ]);
            $this->ensureDrainTimerStarted();

            return;
        }

        // MBS-10: the cap refusal was silent; warn once per plugin lifetime.
        // Warn only when a genuinely new id was refused by a full queue; a
        // duplicate of an already-pending id (or an empty id) drops nothing.
        // The membership probe is the queue's O(1) contains() — the old
        // in_array() over a pendingIds() snapshot copied and scanned the
        // whole backlog (up to maxSize) per rejected event (phlix-musicbrainz-044).
        if (
            !$this->queueFullWarned
            && $event->mediaItemId !== ''
            && $this->queue->isFull()
            && !$this->queue->contains($event->mediaItemId)
        ) {
            $this->queueFullWarned = true;
            $this->logger->warning(
                'MusicBrainz: enrichment queue is full; new items are dropped until it drains. '
                . 'Further drops are not logged.',
                ['max_size' => $this->queue->maxSize()]
            );
        }
    }

    /**
     * Release at most one queued item (subject to the throttle) and enrich it.
     *
     * Invoked periodically by the background drain timer; also callable
     * directly in tests.
     *
     * Declines must not consume the queue (phlix-musicbrainz-011): the
     * configuration gate is checked BEFORE the dequeue, so a tick under a
     * declining config (transient reconfigure, disabled plugin carrying a
     * backlog) never pops a due item — the backlog stays intact and drains
     * again once configuration recovers. A leg that hits a rate-limit park
     * refusal (phlix-musicbrainz-014) head-reinserts its id with a bounded
     * attempt count instead of collapsing it into an empty result.
     *
     * @return bool True if an item was dispatched, false if declined/throttled/empty.
     */
    public function drainOne(): bool
    {
        // phlix-musicbrainz-011: pre-dequeue gate. The enrichItem() leg keeps
        // its own gate for direct public-seam callers; the drain no longer
        // feeds it items it knows will be declined. Same one-warning latch
        // discipline as every other decline path (re-armed by configure()).
        if (!$this->isConfigured()) {
            if (!$this->enrichDeclineWarned) {
                $this->enrichDeclineWarned = true;
                $this->logger->warning(
                    'MusicBrainz: drain declined; plugin is not configured, queued items '
                    . 'stay pending until configuration recovers (needs enabled and a '
                    . 'user_agent carrying a contact https URL). Further declines are not logged.'
                );
            }

            // The idle law of phlix-musicbrainz-046 still applies: an armed
            // tick that finds the queue EMPTY ends the backlog. A NON-empty
            // queue under a decline keeps the timer armed — it is the only
            // thing that will notice when the config recovers.
            if ($this->drainTimerStarted && $this->queue->isEmpty()) {
                $this->disarmDrainTimer();
            }

            return false;
        }

        $itemId = $this->queue->dequeueDue();
        if ($itemId === null) {
            // phlix-musicbrainz-046: a tick that finds the queue EMPTY (as
            // opposed to throttled or window-full — both keep work pending)
            // is the backlog's end: release the timer so an idle plugin
            // stops paying a fresh coroutine per tick on the host loop.
            if ($this->drainTimerStarted && $this->queue->isEmpty()) {
                $this->disarmDrainTimer();
            }

            return false;
        }

        try {
            $this->enrichItem($itemId);
        } catch (MusicBrainzParkRefusal $refusal) {
            // phlix-musicbrainz-014: a refused park is a retryable decline,
            // not a failed leg — the item goes back at the head of the
            // queue (bounded attempts) so the next tick retries it when the
            // window clears. Runs BEFORE the finally block's completeLeg()
            // so the requeued id is still stamped in-flight and the release
            // lands on it correctly.
            if ($this->queue->requeueHead($itemId)) {
                $this->logger->warning(
                    'MusicBrainz: enrichment leg hit a refused rate-limit park; item requeued for retry',
                    [
                        'media_item_id' => $itemId,
                        'attempts' => $this->queue->attemptsFor($itemId),
                        'error' => Log::logSafe($refusal->getMessage()),
                    ]
                );
            } else {
                $this->logger->error(
                    'MusicBrainz: enrichment leg hit a refused rate-limit park; item dropped after bounded retries',
                    [
                        'media_item_id' => $itemId,
                        'error' => Log::logSafe($refusal->getMessage()),
                    ]
                );
            }
        } catch (\Throwable $throwable) {
            // A poisoned item (host DB hiccup, unexpected row shape) must abort
            // only its own leg: the Workerman timer chain that calls drainOne()
            // would otherwise die silently and the queue would stagnate.
            $this->logger->error('MusicBrainz: enrichment leg failed; item dropped, drain continues', [
                'media_item_id' => $itemId,
                // phlix-musicbrainz-031: a poisoned-leg exception can embed
                // hostile file-derived bytes; fence it like every other
                // untrusted log value.
                'error' => Log::logSafe($throwable->getMessage()),
            ]);
        } finally {
            // phlix-musicbrainz-006: the dispatch stamped the id in-flight;
            // the slot is freed only now — on success AND failure alike — so
            // overlapping timer coroutines can never pile up unfinished legs
            // past the window. A queue rebuilt mid-leg by configure() carries
            // the ledger forward, so the release lands on the right instance.
            $this->queue->completeLeg($itemId);
        }

        // phlix-musicbrainz-046: dispatching the LAST pending id emptied the
        // queue — the same idle-tick law as the empty branch above, applied
        // right where the backlog actually ends so the timer never idles
        // between the final leg and a hypothetical next tick. A refused leg
        // that requeued its id leaves the queue NON-empty, so the timer
        // stays armed and retries it; a refusal that exhausted the attempt
        // bound dropped the item and disarms through this same arm when the
        // backlog is truly over.
        if ($this->drainTimerStarted && $this->queue->isEmpty()) {
            $this->disarmDrainTimer();
        }

        return true;
    }

    /**
     * Enrich a single media item with MusicBrainz metadata AND persist it.
     *
     * @param string $itemId Media item UUID
     *
     * @return MetadataEnrichmentResult|null
     */
    public function enrichItem(string $itemId): ?MetadataEnrichmentResult
    {
        if (!$this->isConfigured()) {
            // phlix-musicbrainz-010: the README/plugin.json promise —
            // "declines to enqueue or enrich and logs one warning" — covers
            // this leg too. A reconfigure to a failing UA, or a carried
            // backlog drained while disabled, consumed items into silence
            // while the enqueue-path latch never fired. Same latch
            // discipline: exactly one warning per configure() period.
            if (!$this->enrichDeclineWarned) {
                $this->enrichDeclineWarned = true;
                $this->logger->warning(
                    'MusicBrainz: enrichment declined; plugin is not configured '
                    . '(needs enabled and a user_agent containing a contact URL). '
                    . 'Further declines are not logged.',
                    ['media_item_id' => Log::logSafe($itemId)]
                );
            }

            return null;
        }

        if ($this->itemRepository === null) {
            // phlix-musicbrainz-010: the second silent decline — without the
            // host item repository no item can be read or persisted, and the
            // null return used to vanish without a log line. One warning per
            // configure() period, same latch discipline as the other declines.
            if (!$this->enrichUnwiredWarned) {
                $this->enrichUnwiredWarned = true;
                $this->logger->warning(
                    'MusicBrainz: enrichment declined; the host item repository is '
                    . 'not wired, so no item can be read or persisted. '
                    . 'Further declines are not logged.',
                    ['media_item_id' => Log::logSafe($itemId)]
                );
            }

            return null;
        }

        $row = $this->itemRepository->findById($itemId);
        if ($row === null) {
            $this->logger->debug('MusicBrainz: media item not found', [
                'media_item_id' => $itemId,
            ]);
            return null;
        }

        $mediaItem = MediaItem::fromRow($row);

        // Only enrich music items
        if (!in_array($mediaItem->type, self::MUSIC_TYPES, true)) {
            return null;
        }

        // MediaItem::$name is typed non-nullable on the host class (stubs
        // mirror it verbatim); the empty-title early exit below is the real
        // guard — the old `?? ''` was dead weight on a string (M-MUSICBRAINZ-21).
        $title = $mediaItem->name;
        if ($title === '') {
            return null;
        }

        $artist = self::stringMeta($mediaItem->metadata['artist'] ?? null);
        $album = self::stringMeta($mediaItem->metadata['album'] ?? null);
        $duration = self::intMeta($mediaItem->metadata['duration'] ?? null);
        $isrc = self::stringMeta($mediaItem->metadata['isrc'] ?? null);

        $result = $this->enricher->enrich($title, $artist, $album, $duration, $isrc);

        if ($result->hasData()) {
            $this->persist($itemId, $mediaItem, $result);

            $this->logger->info('MusicBrainz: enriched media item', [
                'media_item_id' => $itemId,
                'title' => Log::logSafe($title),
                'has_artist' => !empty($result->artistData),
                'has_album' => !empty($result->albumData),
                'has_tracks' => !empty($result->trackData),
                'has_album_art' => $result->hasAlbumArt,
            ]);
        }

        return $result;
    }

    /**
     * Persist enrichment back to the item's metadata via the host
     * {@see ItemRepository::update()}.
     *
     * The raw cover-art blob is neither fetched nor written into
     * `metadata_json` (a boolean presence marker is stored instead, answered
     * from the Cover Art Archive listing — phlix-musicbrainz-015) — artwork
     * ingestion needs a dedicated host hook (Wave 2), and inlining base64
     * would bloat the row.
     *
     * Partial results MERGE instead of replacing: a section this run did not
     * produce (empty array, or a false art marker when art was seen before)
     * carries the previously persisted section forward, so one failed leg of
     * one enrichment can never silently erase a complete earlier result.
     *
     * Lost-update guard (phlix-musicbrainz-038): the row is read at leg
     * START, but an enrich leg spends seconds of MusicBrainz/CAA HTTP, so a
     * host-side `metadata_json` update landing inside that window used to be
     * silently clobbered by the whole-map write of the stale leg-start copy.
     * The row is now RE-READ immediately before the write and merged
     * SECTION-SCOPED: the `musicbrainz` namespace is ours (the new result
     * carry-forward-merged over the persisted section as seen in the FRESHEST
     * view), every other key takes the fresh value. The guard is a read only
     * — the leg still performs exactly one DB write. A row deleted mid-leg
     * falls back to the leg-start map, keeping the persist shape the pre-
     * guard code wrote for that race (the host-side update then no-ops).
     *
     * @param MediaItem $mediaItem Loaded item (fallback source of existing
     *                             metadata when the persist-time re-read
     *                             finds no row).
     */
    private function persist(string $itemId, MediaItem $mediaItem, MetadataEnrichmentResult $result): void
    {
        if ($this->itemRepository === null) {
            return;
        }

        $enriched = $result->toArray();

        // phlix-musicbrainz-038: fresh view immediately before the write.
        // Routing the re-read through MediaItem::fromRow keeps the host's
        // metadata_json decode law identical to the leg-start read.
        $freshRow = $this->itemRepository->findById($itemId);
        $metadata = $freshRow === null
            ? $mediaItem->metadata
            : MediaItem::fromRow($freshRow)->metadata;

        $prior = is_array($metadata['musicbrainz'] ?? null) ? $metadata['musicbrainz'] : [];

        foreach (['artist', 'album', 'tracks'] as $section) {
            if ($enriched[$section] === [] && is_array($prior[$section] ?? null) && $prior[$section] !== []) {
                $enriched[$section] = $prior[$section];
            }
        }

        // Presence is a monotone marker: once artwork has been seen for this
        // item, later runs keep the flag until a future art-ingestion hook
        // owns it. See class docblock.
        $enriched['album_art'] = $result->hasAlbumArt || ($prior['album_art'] ?? null) === true;

        $metadata['musicbrainz'] = $enriched;

        $this->itemRepository->update($itemId, ['metadata_json' => $metadata]);
    }

    /**
     * Parse one host-metadata value at the enrichment boundary.
     *
     * `metadata_json` is open-ended mixed: ID3-style multi-value tags persist
     * as ARRAYS, and any scalar type can appear. Handing that raw to the
     * enricher's strict `?string` params used to kill the whole drain leg with
     * a TypeError. Non-conforming (or blank) values parse away to null —
     * enrichment then proceeds with whatever genuinely survives.
     */
    private static function stringMeta(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);
        if ($value === '') {
            return null;
        }

        // Cap the search term; prefer a UTF-8-safe codepoint slice. The `s`
        // modifier is load-bearing: without it `.` refuses line breaks and the
        // cap silently becomes "everything up to the first newline", so a
        // multi-line tag value reached the enricher as only its first line.
        // With it the slice is 512 codepoints counted across the newlines.
        if (preg_match('/^.{0,512}/us', $value, $match) === 1) {
            return $match[0];
        }

        return strlen($value) > 512 ? substr($value, 0, 512) : $value;
    }

    /**
     * Parse one host-metadata duration at the enrichment boundary: only a
     * non-boolean scalar that is numeric survives the cast to int.
     */
    private static function intMeta(mixed $value): ?int
    {
        if (is_bool($value) || !is_scalar($value)) {
            return null;
        }

        return is_numeric($value) ? (int)$value : null;
    }

    /**
     * Get the current settings.
     *
     * @return MusicBrainzSettings
     */
    public function getSettings(): MusicBrainzSettings
    {
        return $this->settings;
    }

    /**
     * Number of items currently awaiting enrichment (test/observability seam).
     */
    public function queueSize(): int
    {
        return $this->queue->size();
    }

    /**
     * Number of enrichment legs currently dispatched-but-not-completed
     * (test/observability seam; phlix-musicbrainz-006 window accounting).
     */
    public function inFlightCount(): int
    {
        return $this->queue->inFlightCount();
    }

    /**
     * Build the API client from current settings.
     *
     * phlix-musicbrainz-012: the transport's diagnostic sink
     * [phlix-musicbrainz-051] is wired to the plugin's PSR-3 logger here, so
     * an async transport event in a host-shaped run reaches the host log
     * channel instead of error_log. HttpClient's own error_log default is
     * untouched and stays the standalone (direct-construction) posture.
     *
     * S-mb-002: the machine-wide {@see SharedRateLedger} is wired here too.
     * Every worker process of a resident server builds its API through this
     * method, and every build resolves the SAME venue state file (the
     * machine-wide temp-dir file, or the PHLIX_MUSICBRAINZ_RATE_STATE
     * override — S-mb-002 r1 keeps test runs out of the fleet's file), so
     * the ~1 req/s etiquette is enforced per IP across processes — the
     * shared token bucket caps the aggregate drain rate, and a 429 window
     * opened by one worker parks the rest. A directly constructed
     * MusicBrainzApi (CLI, tests) keeps the per-process pacing; the ledger
     * degrades to it on its own whenever the shared file is unreachable.
     */
    private function buildApi(): MusicBrainzApi
    {
        $logger = $this->logger;

        return new MusicBrainzApi(
            new HttpClient(
                transportLogSink: static function (string $event, array $context) use ($logger): void {
                    $logger->warning($event, $context);
                }
            ),
            $this->settings->userAgent,
            $this->settings->rateLimitDelay,
            $this->logger,
            rateLedger: MusicBrainzApi::defaultRateLedger()
        );
    }

    /**
     * Build the throttled enrichment queue from current settings.
     */
    private function buildQueue(): EnrichmentQueue
    {
        return new EnrichmentQueue($this->settings->rateLimitDelay / 1000.0);
    }

    /**
     * Delete the live drain timer (when its id was captured and a delete
     * path exists) and reset the arming state, so a later
     * {@see self::ensureDrainTimerStarted()} can arm cleanly — the disarm
     * half of the 046/047 lifecycle (empty-disarm, enable/enqueue re-arm).
     */
    private function disarmDrainTimer(): void
    {
        if ($this->drainTimerId !== null) {
            try {
                if ($this->drainTimerDelSeam !== null) {
                    ($this->drainTimerDelSeam)($this->drainTimerId);
                } elseif (class_exists(\Workerman\Timer::class)) {
                    \Workerman\Timer::del($this->drainTimerId);
                }
            } catch (\Throwable) {
                // No live event loop — the timer died with its worker.
            }
        }

        $this->drainTimerId = null;
        $this->drainTimerStarted = false;
    }

    /**
     * Lazily arm the background drain timer the first time work is pending.
     *
     * Guarded so it is a no-op outside a Workerman runtime (CLI/tests): the
     * timer is optional and the queue can also be drained explicitly.
     *
     * phlix-musicbrainz-016: the armed flag is set ONLY on an int timer id.
     * A `Timer::add()` that answers with anything else (false/null) has
     * FAILED just as surely as one that throws; the old code latched the
     * flag on the return-value path, the guard then refused every retry for
     * the process lifetime, and a whole backlog sat undrained in silence.
     * A failed arm (throw or non-int id) leaves the state untouched so the
     * next enqueue/enable/configure that finds work pending retries.
     */
    private function ensureDrainTimerStarted(): void
    {
        if ($this->drainTimerStarted) {
            return;
        }

        $tick = function (): void {
            $this->drainOne();
        };

        try {
            if ($this->drainTimerAddSeam !== null) {
                $timerId = ($this->drainTimerAddSeam)($this->queue->minIntervalSeconds(), $tick);
            } elseif (class_exists(\Workerman\Timer::class)) {
                $timerId = \Workerman\Timer::add($this->queue->minIntervalSeconds(), $tick);
            } else {
                // No Workerman runtime (CLI, plain PHPUnit): the timer is
                // unavailable and stays retriable via the drain seam.
                return;
            }
        } catch (\Throwable) {
            // Not inside a Workerman event loop — stay unarmed so a later
            // arm retries; the drain can also be driven manually.
            return;
        }

        if (is_int($timerId)) {
            $this->drainTimerId = $timerId;
            $this->drainTimerStarted = true;
        }
    }

    /**
     * Whether the plugin has all required configuration.
     *
     * @return bool
     */
    private function isConfigured(): bool
    {
        return $this->enabled && $this->settings->isConfigured();
    }
}
