# phlix-plugin-musicbrainz

[![tests](https://github.com/detain/phlix-plugin-musicbrainz/actions/workflows/test.yml/badge.svg)](https://github.com/detain/phlix-plugin-musicbrainz/actions/workflows/test.yml)

> MusicBrainz metadata provider for [Phlix](https://github.com/detain/phlix-server) —
> enriches your music library with artist/album/track metadata and album art from
> the [Cover Art Archive](https://coverartarchive.org/).

## Overview

Connects a Phlix server to [MusicBrainz](https://musicbrainz.org/) to enrich
music items with comprehensive metadata:

- **Artist metadata** — name, sort name, aliases, type, country, begin/end
  dates and areas, disambiguation, tags, genres
- **Album metadata** — release date, country, label, catalog number, barcode,
  media format, ASIN, full artist credit (featured artists and join phrases)
- **Track metadata** — track number, position, duration (`duration_ms`,
  milliseconds — the host's own `duration` is seconds), ISRC codes, full
  artist credit
- **Album artwork** — cover art presence is detected via the Cover Art
  Archive listing; item metadata persists an `album_art` presence marker
  (no image bytes are fetched or stored by enrichment — cover retrieval is
  available programmatically via `getFrontCover()`)

It subscribes to `phlix.library.item.added` and enqueues each item in
`src/EnrichmentQueue.php`, so enrichment runs deferred and throttled instead of
inline during a library scan.

## Install

From the Phlix admin **Plugins** section, paste this repo's URL:

```
https://github.com/detain/phlix-plugin-musicbrainz
```

…or from the CLI:

```bash
php bin/phlix plugin:install https://github.com/detain/phlix-plugin-musicbrainz
```

Installing does not activate the plugin: toggle **Enable MusicBrainz** (default
off) in its settings before expecting any enrichment.

## Settings

All settings are optional — MusicBrainz is an open service, so no API key is required.

| Setting | Type | Default | Description |
|---|---|---|---|
| `enabled` | boolean | `false` | Master on/off for MusicBrainz enrichment. Optional; default off. No API key needed — MusicBrainz is an open service. |
| `user_agent` | string | `PhlixMusicBrainzPlugin/0.4.0 (https://github.com/detain/phlix-plugin-musicbrainz)` | Identifies Phlix to MusicBrainz (their policy REQUIRES a descriptive User-Agent with contact info). ENFORCED: enrichment only runs when the value carries a reachable contact URL — https:// plus a minimum two-label host; cleartext URLs like 'http://x' and other junk fail the gate, and so does an email-only UA; the plugin declines to enqueue or enrich and logs one warning. Include a project/contact URL. Optional — the default is fine; customize if you run a fork. |
| `rate_limit_delay` | integer | `1100` | Minimum delay between MusicBrainz requests. Optional; default 1100 ms (MusicBrainz requests no more than 1 request per second). Values below 1000 are raised to the 1000 ms ToS floor; values above 60000 are capped at the 60000 ms ceiling; values that are not positive whole numbers fall back to the 1100 ms default. |
| `auto_enrich` | boolean | `true` | Automatically enrich music items as they are scanned. Enrichment runs through a throttled in-memory queue (one item per rate-limit interval, up to 10000 waiting), so large scans fill in gradually over the following intervals. The queue is not persisted: re-enabling the plugin builds a fresh instance with an empty queue, so items still waiting when the plugin is disabled or the server restarts are dropped and are not retried. Optional; default on. |
| `fetch_album_art` | boolean | `true` | Detects cover art via the Cover Art Archive listing and stores an album_art presence marker; no image bytes are fetched or stored. Cover retrieval is available programmatically via getFrontCover(). Optional; default on. |
| `search_depth` | string | `normal` | How hard to search for matches: fast, normal or deep. Fast skips the release and artist fallback searches; normal also searches releases; deep additionally searches for the artist when the artist lookup returned nothing, costing extra requests. Optional; default normal. |

The `user_agent` policy mirrors the [MusicBrainz API etiquette](https://musicbrainz.org/doc/MusicBrainz_API/Rate_Limiting) rules. The gate is stated
once — in the `user_agent` row above — and every other mention in this file is
a pointer back to it. The Description cells above are byte-identical to the
`plugin.json` manifest strings the admin UI renders — the mirror is pinned by
`PluginManifestReadmeMirrorTest`.

Setting edits are not applied live: the running plugin re-reads them when it is
rebuilt, so toggle or delay changes take effect after you disable and re-enable the
plugin (or restart the server). Re-enabling builds a fresh instance — the host's
`PluginLoader::enable()` instantiates the entry class on every enable — so the
in-memory queue starts empty: queued-but-not-yet-drained items are dropped when
the plugin is disabled and are not retried. Enrichment already in flight may
finish with the old settings.

## Backfill

Enrichment is triggered ONLY by `phlix.library.item.added`, which the host
scanner dispatches for a genuinely-new track insert. What that means for
catching up an existing library:

- **A rescan does not re-enrich.** Re-scanning a library that already holds
  the files upserts the existing rows (`MusicLibraryScanner::upsertTrack()`
  returns `'updated'`) and dispatches `MediaItemAdded` only on the `'added'`
  path — so already-present items are never re-dispatched and this plugin
  enriches none of them retroactively.
- **No per-item manual trigger exists today.** There is no admin action,
  API route or CLI command that calls `MusicBrainzPlugin::enrichItem()` for
  one item. The method is `public` so host code *can* enrich a single item
  synchronously, but the shipped host has no such caller. (The host's
  `PluginLoader::getEntryInstance()` admin path does construct an entry and
  call `configure()`, but that is not an enrichment caller.)
- **What does backfill:** items added to the library *after* the plugin is
  enabled fire `MediaItemAdded` and are enqueued normally. To enrich a
  library that predates the plugin, the items must be re-inserted (removed
  and re-scanned as new) so the event fires per item.

The in-memory queue is not persisted, and re-enabling the plugin builds a fresh
instance with an empty queue, so an item still waiting when the plugin is
disabled or the server restarts is dropped and not retried.

## Stored Metadata

A successful enrichment writes a `musicbrainz` object into the item's
`metadata_json` (merged alongside other metadata namespaces the host stores).
Every key below was cross-checked against `MusicBrainzPlugin::persist()` and
the parsers in `src/MetadataEnricher.php`.

- `artist` — the artist profile: `mbid`, `name`, `sort_name`, `type`,
  `country`, `begin_date`, `end_date`, `ended`, `begin_area`, `end_area`,
  `disambiguation`, `aliases`, `tags`, `genres`.
- `album` — the release profile: `mbid`, `title`, `date`, `country`,
  `barcode`, `label`, `catalog_number`, `media_format`, `asin`, plus the
  release-credit fields `artist_mbid`, `artist_name`, `artist_credits` and
  `artist_credit_display`.
- `tracks` — the matched recording as ONE flat record (`mbid`, `title`,
  `duration_ms`, `position` and `number` (null on search-shaped rows — the
  recording-search shape carries neither key, so when the match comes from a
  search rather than a full lookup both persist as `null`), `isrc`,
  `artist_mbid`, `artist_name`, `artist_credits`,
  `artist_credit_display`). The plural key is a legacy misnomer kept for
  compatibility: it never holds a list.
- `album_art` — a boolean presence marker meaning cover art was found via the
  Cover Art Archive. No image bytes are stored.

The `isrc` key above is output only. On input, the plugin additionally
reads the item's own `metadata.isrc`: when that key is present and holds a
valid ISRC, matching takes the anchored `isrc:` fast path instead of the
title/artist phrase search. The host's scanner never writes an `isrc`
metadata key, so the fast path engages only when an external writer (e.g. a
tag-import pipeline) emits one; on stock host data it never fires.

Field semantics: string values are scrubbed of control characters and
length-capped; a field the lookup did not carry is stored as `null`, and list
fields that came back empty stay `[]`. `duration_ms` is MusicBrainz
milliseconds, while the host's top-level `metadata.duration` is seconds — the
`_ms` suffix is the unit contract, do not mix the two. `date` may be partial
(`YYYY` or `YYYY-MM`), because that is how MusicBrainz publishes release
dates.

Writes merge, never clobber: `persist()` re-reads the fresh row before each
update, carries a previously stored section forward when a later enrichment
returns that section empty, and treats `album_art` as monotone — once a
successful lookup marks it `true`, a later miss does not unset it. A section
that never had data remains `[]`.

Where an operator reads this: the `metadata_json` blob is returned by the
host's item detail API and rendered in the item detail view of the admin UI.
Two persistence caveats. The host's admin clear-metadata action strips
top-level provider-fetched keys but does not strip the nested
`musicbrainz` block, so enriched fields survive it (a host-side fix is
tracked separately). Uninstalling the plugin likewise leaves per-item data
untouched: the host uninstall path removes only the plugin directory and its
registry/settings rows, so every already-enriched item keeps its
`metadata_json.musicbrainz` block — including the monotone `album_art`
marker.

## API Rate Limiting

MusicBrainz **requests no more than 1 request per second** — published
etiquette, not a metered ceiling. This plugin treats that budget as law and
enforces it with two distinct floors, stated in one unit style: the API-layer
pacing delay has a floor of **1000 ms** (`rate_limit_delay` values below it are
raised; the default is 1100 ms), and the queue's dispatch spacing has a floor
of **1.0 s** (`src/EnrichmentQueue.php` never releases two items closer
together than that, whatever the setting says). One queue item performs
several API calls, which is why the pacing floor is enforced at both layers,
not only at dispatch.

Dispatch is gated twice (phlix-musicbrainz-006): by that start-spacing AND by
an in-flight window of **2** (`EnrichmentQueue::DEFAULT_IN_FLIGHT_WINDOW`,
pin-paired to the API layer's per-host semaphore
`MusicBrainzApi::MAX_CONCURRENT_PER_HOST`). So legs overlap by at most two —
a full leg spans several paced slots, and no third leg starts while two are
unfinished — while each new leg still starts no sooner than one interval
after the last.

Configure a valid `user_agent` so MusicBrainz can reach you if there are
issues; the gate and its enforcement are stated once, in the `user_agent` row
of the Settings table above, and are not restated here. Add your email
alongside the contact URL if you like.

### Failure & Backoff

- **The ladder.** A 429/503 raises a process-wide exponential backoff: the
  park window is `delay × 2^level`, one level per rate-limit signal, capped
  at level 6 (a ×64 multiplier) and at 60000 ms (60 s) —
  `MusicBrainzApi::MAX_BACKOFF_LEVEL` / `MAX_BACKOFF_MS`. Only a genuine 200
  with a delivered body resets the climb; every other completed status is
  neutral, so a 304 or a 404 mid-climb neither shortens nor restarts the
  window. With a shared rate ledger the climb is machine-wide: one worker's
  429 widens every worker's window.
- **Retry-After is obeyed.** When the answer carries the header, the park
  becomes `max(delay × 2^level, Retry-After)`, still capped at 60 s.
- **A park that cannot be honoured is refused, not slept.** A serial
  non-coroutine caller must never raw-usleep a multi-second window, so the
  API throws the typed `MusicBrainzParkRefusal` instead of freezing the
  worker, and the drain honours it as a retryable decline (see below).
- **A miss and a failed leg are indistinguishable in storage.** The lookups
  collapse to empty/`null` on HTTP/transport/JSON failure exactly as they do
  on a genuine no-match, so an empty section in `metadata_json` means "no
  match" *or* "could not ask" — the merge-on-persist law keeps earlier good
  data in that case. The silence is bounded by the log: every completed
  error answer the server actually sent (status ≥ 400, the 404 miss excepted)
  leaves exactly one warning line, so a permanent failure never reads as
  quiet success.

Declines do not consume the queue (phlix-musicbrainz-011/-014): a drain tick
under a declining configuration pops nothing — queued items stay pending and
drain again once configuration recovers. A refused park likewise requeues its
item at the head of the queue with a bounded attempt count — a third refused
park without a dial drops the item like any other failed leg, with its own log
line. A transient rate-limit climb therefore retries enrichment instead of
forfeiting it silently.

## Development

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpstan analyse -c phpstan.neon   # level 9, zero baseline entries
vendor/bin/phpcs src --standard=PSR12
# audits the whole composer.lock (require AND require-dev); the composer-audit CI job runs this
php scripts/security-audit-check.php
```

Dev toolchain (locked figure, then the caret `composer.json` declares): PHPUnit 12.5 (`^12.5`; attribute-based `#[DataProvider]`; PHPUnit 13 needs PHP 8.4+, above the PHP 8.3 floor), PHPStan 2.4 (`^2.3`), PHP_CodeSniffer 4.0.4 (`^4.0`). CI runs PHP 8.3, 8.4 and 8.5.

Requirements:

- PHP >= 8.3 (the `php` requirement in `composer.json`).
- Phlix server: `plugin.json` declares a `phlix_min_server_version` floor of
  `1.2.0`. Auto-enrichment is master-only: it requires a server build
  containing `9c111546` (per-item `MediaItemAdded` dispatch during scans —
  the event this plugin's queue listens for) and `73b51cdb` (boot-time
  plugin activation via `onWorkerStart`). Both landed on master as of
  2026-07-21 and no v1.2.x tag (`v1.2.0`–`v1.2.3`) carries them, so on
  tagged releases items are not enriched automatically as they are scanned.
- `ext-curl` and `ext-mbstring`, both declared in `composer.json`. The
  transport is venue-gated, not curl-vs-async by environment: inside the
  resident Workerman server process the plugin uses the host's
  `Workerman\Http\Client` (soft dependency, `class_exists`-guarded) only
  where the event loop can actually wake its cooperative wait — under
  `Workerman\Events\Swoole` the async arm is structurally dead for https
  (the estate event-loop TLS law), so every production https leg is the
  bounded blocking cURL arm instead, with plain CLI / PHPUnit taking it for
  the different reason that no loop there drives the async wait. That stall
  is a registered accepted posture: phlix-server
  `docs/dev/BLOCKING_IO_EXCEPTIONS.md`, Exception 21 (bound:
  `CURLOPT_TIMEOUT`, 15 s constructor default, measured firing).
- Host-supplied classes the plugin talks to through the DI container
  (`Phlix\Media\Library\ItemRepository`, `Phlix\Media\Library\MediaItem`, the
  resident `Workerman\Http\Client` and `Workerman\Worker` shape) are
  deliberately not composer dependencies; PHPStan resolves them through the
  verbatim-shape stubs under `tests/Stub/` (`PhlixItemRepository.php`,
  `PhlixMediaItem.php`, `WorkermanHttpClient.php`, `WorkermanWorker.php`)
  wired via `bootstrapFiles` in `phpstan.neon`, so the level 9 gate runs clean
  with no `ignoreErrors` and no baseline file.
- `Workerman\Timer` is the one host class that is deliberately not stubbed:
  both queue-drain call sites in `MusicBrainzPlugin` arm and disarm the timer
  behind `class_exists` guards, so it is only ever touched when the host
  actually provides it.

The entry class is `Phlix\Plugin\MusicBrainz\MusicBrainzPlugin` (implements
`Phlix\Shared\Plugin\LifecycleInterface` and
`Phlix\Shared\Plugin\ConfigurableInterface`). It runs inside a Phlix server host,
which provides the library services at runtime.

## License

MIT — see [LICENSE](LICENSE).
