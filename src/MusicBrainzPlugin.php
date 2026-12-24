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
use Phlix\Shared\Metadata\MetadataSourceInterface;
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
 * ## First-class metadata source
 *
 * The entry implements {@see MetadataSourceInterface} alongside the
 * lifecycle/configurable pair, so the host's `PluginLoader` registers this
 * plugin into its metadata SourceRegistry on enable — the
 * `$instance instanceof MetadataSourceInterface` gate — and deregisters it
 * on disable. What that membership buys today is registry presence and the
 * admin source list (`AdminMetadataSourceController` names `musicbrainz`
 * among the sources). It does NOT yet buy a `metadata_json.plugin_enriched`
 * stamp: every host path that consults plugin sources —
 * `PluginMetadataEnricher` (the ledger's only writer),
 * `BackgroundEnrichmentSubscriber`, and the resolvers'
 * `PluginSourceConsultation` legs — filters on the host's
 * `ENRICHABLE_TYPES = ['movie', 'series']` through the strict
 * `SourceRegistry::forMediaType()` index, and this source answers music
 * types only, so the due-gate and the SourceRateLimiter never see it
 * either. The consulted siblings (omdb, anidb, myanimelist) all declare
 * movie/series for exactly that reason. Widening the host gate is a
 * phlix-server follow-up, outside this repo's seat; until it lands, the
 * triad is registered-but-not-consulted. The triad is a READ-ONLY
 * surface: it never persists — enrichment writes stay the throttled
 * drain's job (see {@see self::persist()}).
 *
 * @package Phlix\Plugin\MusicBrainz
 * @since 0.1.0
 */
final class MusicBrainzPlugin implements LifecycleInterface, ConfigurableInterface, MetadataSourceInterface
{
    /**
     * Media-item types this plugin enriches. `track` is the concrete
     * `media_items.type` the scanner assigns to music files (the value
     * carried by {@see MediaItemAdded::$type}); the others are accepted
     * defensively for library variants.
     */
    private const MUSIC_TYPES = ['track', 'album', 'music', 'audio'];

    /**
     * Canonical source name — the identity the host keys this source on
     * in its SourceRegistry and in the `metadata.provider_priority`
     * lists, and the name its `metadata_json.plugin_enriched` ledger
     * stamp WOULD carry once the host's movie/series consultation gate
     * admits music types (see the class docblock, "First-class metadata
     * source"). Lowercase slug, stable for the source's lifetime (it is
     * a persisted ordering key, per the shared contract).
     */
    public const SOURCE_NAME = 'musicbrainz';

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

    // -------------------------------------------------------------------------
    // MetadataSourceInterface (Phlix\Shared\Metadata) — the first-class typed
    // contract the host PluginLoader registers into its metadata SourceRegistry
    // on plugin-enable (the `$instance instanceof MetadataSourceInterface`
    // gate in wire(), deregistered in unwire() for a leak-free cycle). That
    // registration buys membership of the provider registry and the admin
    // source list; it does NOT yet buy consultation — every host consult
    // path (PluginMetadataEnricher's stamp site included) is gated to
    // ENRICHABLE_TYPES = ['movie', 'series'] through
    // SourceRegistry::forMediaType(), which this music-typed source fails,
    // so the due-gate and SourceRateLimiter never see it and no
    // `plugin_enriched` stamp can land until the host gate widens. The
    // triad is a READ-ONLY
    // surface: it never persists — enrichment writes stay the throttled
    // drain's job (see {@see self::persist()}). Sibling pattern: omdb's
    // OmdbPlugin implements the same triad on its entry class.
    // -------------------------------------------------------------------------

    /**
     * Canonical source name — the identity the host keys this source on in
     * its SourceRegistry, in the persisted `metadata.provider_priority`
     * lists, and (once the host's movie/series consultation gate admits
     * music types) in the `plugin_enriched` ledger stamp.
     *
     * @return non-empty-string Always `musicbrainz` ({@see self::SOURCE_NAME}).
     */
    public function sourceName(): string
    {
        return self::SOURCE_NAME;
    }

    /**
     * Media types this source answers for: the same slugs the enrichment
     * drain treats as music items ({@see self::MUSIC_TYPES}), every one of
     * them a member of the host's `media_items.type` vocabulary, so the
     * registry indexes the source exactly where the plugin enriches.
     * Disclosure (S-mb-006 r1): the host's own consult paths pass only
     * 'movie'/'series' to `SourceRegistry::forMediaType()` today, so this
     * index is membership without consultation until phlix-server widens
     * its `ENRICHABLE_TYPES` gate — the registered source is real, the
     * ledger consequence is not yet.
     *
     * @return list<non-empty-string> Always `['track', 'album', 'music', 'audio']`.
     */
    public function supportedMediaTypes(): array
    {
        return self::MUSIC_TYPES;
    }

    /**
     * Search MusicBrainz for releases (albums) matching a free-text query.
     *
     * Release-centric by design: the Cover Art Archive — this source's
     * image leg — is keyed by RELEASE MBID, so the triad's external id is
     * a release MBID end to end (search → getDetails → getImages all speak
     * the same identifier). The artist credit rides along as the optional
     * `overview` descriptor so a host consumer binding only `id` breaks
     * nothing (the canonical search-row shape's optional-key law).
     *
     * Declines WITHOUT HTTP when the plugin is not configured — the same
     * enabled + contact-URL gate the drain obeys (phlix-musicbrainz-010):
     * a read surface never dials with a UA MusicBrainz would reject. Each
     * leg runs through {@see MusicBrainzApi}'s pacing (per-host 1 req/s
     * budget + machine-wide ledger, S-mb-002), and on the host the
     * blocking cURL arm rides the registered posture phlix-server
     * docs/dev/BLOCKING_IO_EXCEPTIONS.md Exception 21 — the same authority
     * the drain's legs cite.
     *
     * @param string               $query   Free-text release/album query.
     * @param array<string, mixed> $options Only `limit` (int) is honored —
     *        MusicBrainz release search takes no year or language
     *        parameter, so every other key is ignored as the contract
     *        requires.
     * @return list<array{id: non-empty-string, title: string, overview?: string}>
     */
    public function search(string $query, array $options = []): array
    {
        $trimmed = trim($query);
        if ($trimmed === '' || !$this->isConfigured()) {
            return [];
        }

        $limit = 25;
        if (isset($options['limit']) && is_int($options['limit'])) {
            $limit = $options['limit'];
        }

        $results = [];
        foreach ($this->api->searchReleases($trimmed, $limit) as $row) {
            $id = $row['id'] ?? '';
            if (!is_string($id) || $id === '') {
                continue; // a usable external id is mandatory for the host triad
            }
            // The row is open-ended mixed (decodeRows() bounds shape, not
            // per-key types): a non-string title degrades to '' rather
            // than crossing the host boundary as a cast of unknown bytes.
            $title = $row['title'] ?? '';
            if (!is_string($title)) {
                $title = '';
            }
            /** @var array{id: non-empty-string, title: string, overview?: string} $entry */
            $entry = ['id' => $id, 'title' => $title];
            $artist = self::artistCreditName($row['artist-credit'] ?? null);
            if ($artist !== '') {
                $entry['overview'] = $artist;
            }
            $results[] = $entry;
        }

        return $results;
    }

    /**
     * Fetch the metadata record for a release MBID from {@see self::search()}.
     *
     * Built BY OMISSION, mirroring the omdb sibling's wire law: a key is
     * present only when it carries a usable value, so the host's "missing
     * != present-but-empty" contract survives the hop. A failed lookup or
     * an unknown id degrades to `[]` — the M-MUSICBRAINZ-04
     * indistinguishable-null collapse answers "no match" and "could not
     * ask" the same way here, and never a partially null-filled map.
     * Keys are limited to the host's canonical detail vocabulary
     * (`FieldMappers`' fixed read + `SourceRecord::CANONICAL_FIELDS`):
     * the artist credit rides the CONSUMED `overview` slot — the same
     * choice the search rows make — rather than an inert `artist` key,
     * and `barcode` is not emitted at all because the canonical surface
     * has no consumer for it (the law this file's `status` pin already
     * applies; the drain's own persisted shape still records barcode
     * through `MetadataEnricher`, which is not this boundary).
     *
     * @param string               $externalId Release MBID from {@see self::search()}.
     * @param array<string, mixed> $options    Optional hints; ignored — the
     *        ws/2 release lookup takes no language parameter.
     * @return array<string, mixed> Detailed metadata, or `[]` when not found.
     */
    public function getDetails(string $externalId, array $options = []): array
    {
        if ($externalId === '' || !$this->isConfigured()) {
            return [];
        }

        $release = $this->api->getRelease($externalId);
        if ($release === null) {
            return [];
        }

        $out = ['external_ids' => ['musicbrainz' => $externalId]];

        $title = $release['title'] ?? null;
        if (is_string($title) && trim($title) !== '') {
            $out['title'] = trim($title);
        }

        // A ws/2 release date is 'YYYY', 'YYYY-MM' or 'YYYY-MM-DD'. Only a
        // complete date-shaped value yields a year; anything else leaves
        // the key absent rather than coercing a fragment.
        $date = $release['date'] ?? null;
        if (is_string($date) && preg_match('/^(\d{4})(?:-\d{2}(?:-\d{2})?)?$/', $date, $m) === 1) {
            $out['year'] = (int) $m[1];
        }

        $artist = self::artistCreditName($release['artist-credit'] ?? null);
        if ($artist !== '') {
            // `overview` is the canonical slot a host consumer binds; an
            // `artist` key would cross the boundary inert (S-mb-006 r1).
            $out['overview'] = $artist;
        }

        return $out;
    }

    /**
     * Fetch Cover Art Archive image URLs for a release MBID.
     *
     * All art crosses under the single canonical `poster` group (the host's
     * display slot for album art — the same group the omdb sibling emits),
     * ordered front/Primary first. Every URL is network-supplied data and
     * must pass the cover-art trust gate BEFORE it is handed to the host:
     * the listing's law (phlix-musicbrainz-002/-012/-032) is that a
     * poisoned body can name no foreign bytes, and a URL that cannot be
     * dialed honestly cannot be displayed honestly either. Rows with no
     * usable URL, or a URL outside the trust set, drop row-by-row; a
     * source with no honest image returns `[]`, never an empty group.
     *
     * @param string $externalId Release MBID from {@see self::search()}.
     * @return array<string, list<array{url: non-empty-string}>> Images keyed by type.
     */
    public function getImages(string $externalId): array
    {
        if ($externalId === '' || !$this->isConfigured()) {
            return [];
        }

        $rows = $this->api->getCoverArt($externalId);
        if ($rows === null || $rows === []) {
            return [];
        }

        /** @var list<array{url: non-empty-string}> $front */
        $front = [];
        /** @var list<array{url: non-empty-string}> $rest */
        $rest = [];
        foreach ($rows as $row) {
            $url = self::coverArtUrl($row);
            if ($url === null || !self::isTrustedCoverArtUrl($url, $externalId)) {
                continue;
            }

            $types = is_array($row['types'] ?? null) ? $row['types'] : [];
            if (
                ($row['front'] ?? false) === true
                || in_array('Front', $types, true)
                || in_array('Primary', $types, true)
            ) {
                $front[] = ['url' => $url];
            } else {
                $rest[] = ['url' => $url];
            }
        }

        $poster = array_merge($front, $rest);
        if ($poster === []) {
            return [];
        }

        return ['poster' => $poster];
    }

    /**
     * Pick the rendition URL to hand the host from one CAA row: the
     * smallest sufficient thumbnail first (large, then small), falling
     * back to the full-size original — the same preference law
     * {@see MusicBrainzApi::getFrontCover()}'s dial leg applies, restated
     * here for the URL-emission surface (the API's own picker is private
     * and this step's Files list keeps it untouched).
     *
     * @param array<array-key, mixed> $row
     *
     * @return non-empty-string|null
     */
    private static function coverArtUrl(array $row): ?string
    {
        $thumbnails = is_array($row['thumbnails'] ?? null) ? $row['thumbnails'] : [];
        foreach (['large', 'small'] as $size) {
            $url = $thumbnails[$size] ?? null;
            if (is_string($url) && $url !== '') {
                return $url;
            }
        }

        $image = $row['image'] ?? null;

        return is_string($image) && $image !== '' ? $image : null;
    }

    /**
     * Cover-art trust gate for a URL about to cross the host boundary.
     *
     * Mirrors {@see MusicBrainzApi::isSafeCoverArtUrl()} — pinned https
     * authority inside the cover-art trust set — composed from the shared
     * public {@see HttpClient} predicates so the authority grammar keeps
     * its single source and the two fences cannot drift apart on what may
     * be dialed or displayed. The two legs are NOT equally bound: the
     * archive.org leg is path-bound to THIS release's own item directory,
     * while ANY path on coverartarchive.org (and its subdomains) passes
     * before a path test — so a poisoned listing can name another
     * release's CAA URL for display. That asymmetry is the mirrored
     * law, not an accident of this composition; a CAA path-binding is a
     * candidate follow-up for BOTH fences together (this gate and
     * `isSafeCoverArtUrl()`), never for one alone.
     *
     * @param non-empty-string $url        Candidate rendition URL (network data).
     * @param string           $releaseMbid The release the listing was asked for.
     */
    private static function isTrustedCoverArtUrl(string $url, string $releaseMbid): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !HttpClient::isPinnedHttpsAuthority($parts)) {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        if (HttpClient::hostMatchesTrustedDomain($host, 'coverartarchive.org')) {
            return true;
        }

        $path = isset($parts['path']) ? (string) $parts['path'] : null;

        return $path !== null
            && HttpClient::hostMatchesTrustedDomain($host, 'archive.org')
            && HttpClient::pathIsArchiveOrgItemOf(strtolower($path), $releaseMbid);
    }

    /**
     * Flatten a ws/2 `artist-credit` list to a display string ("A, B").
     *
     * Non-list shapes and blank members drop member-by-member — the same
     * degrade-don't-throw law the enrichment parsers follow.
     *
     * @param mixed $credit Raw artist-credit value from a ws/2 row or lookup.
     */
    private static function artistCreditName(mixed $credit): string
    {
        if (!is_array($credit)) {
            return '';
        }

        $names = [];
        foreach ($credit as $leg) {
            if (!is_array($leg)) {
                continue;
            }
            $name = $leg['name'] ?? null;
            if (is_string($name) && trim($name) !== '') {
                $names[] = trim($name);
            }
        }

        return implode(', ', $names);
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
