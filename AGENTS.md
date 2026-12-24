# phlix-plugin-musicbrainz — Agent Guide

MusicBrainz metadata-provider plugin for [Phlix](https://github.com/detain/phlix-server). Enriches music items with artist/album/track metadata and album art from the MusicBrainz API and the Cover Art Archive. PHP `>=8.3`, PSR-4 namespace `Phlix\Plugin\MusicBrainz\`, depends on `detain/phlix-shared` ^0.60.0 (VCS repo).

## Commands

```bash
composer install    # install deps — require: php >=8.3, detain/phlix-shared ^0.60.0, psr/container ^1.1 || ^2.0, psr/log ^1.0 || ^2.0 || ^3.0, ext-curl/mbstring; require-dev: phpunit ^12.5, phpstan ^2.3, phpcs ^4.0
composer test       # vendor/bin/phpunit — the Unit suite (phpunit.xml)
composer phpstan    # vendor/bin/phpstan analyse -c phpstan.neon — level 9 over ALL of src/, zero ignoreErrors, zero baseline
composer phpcs      # vendor/bin/phpcs src --standard=PSR12
php scripts/security-audit-check.php   # security gate: composer audit over the whole lock (require + require-dev)
```

CI mirrors this via `.github/workflows/test.yml` (phpunit job on PHP 8.3 + 8.4 + 8.5 with a Codacy coverage upload from the `8.3` leg only, PHPStan + PHPCS steps, and a blocking final `composer-audit` job); a separate Dispatch workflow publishes to the phlix-plugins catalog.

## Architecture

- **Entry**: `src/MusicBrainzPlugin.php` — FQCN `Phlix\Plugin\MusicBrainz\MusicBrainzPlugin`, declared as `entry` in `plugin.json`; implements the shared contract trio `LifecycleInterface` + `ConfigurableInterface` + `MetadataSourceInterface` (`detain/phlix-shared`) — the third arm (S-mb-006) is what puts the plugin behind the host `PluginLoader`'s `instanceof MetadataSourceInterface` gate, which buys SourceRegistry membership and the admin source list (`AdminMetadataSourceController` names `musicbrainz` among the sources) — it does NOT yet buy consultation: every host consult path that could stamp the `metadata_json.plugin_enriched` ledger (`PluginMetadataEnricher`, the only writer, plus `BackgroundEnrichmentSubscriber` and the resolvers' `PluginSourceConsultation` legs) is gated to `ENRICHABLE_TYPES = ['movie','series']` through `SourceRegistry::forMediaType()`, which this music-typed source fails, so the due-gate and the SourceRateLimiter never see it and no `musicbrainz` stamp can land until phlix-server widens that gate (disclosed at S-mb-006 r1; the consulted siblings omdb/anidb/myanimelist all declare movie/series for exactly that reason); the triad is read-only (never persists) and declines without HTTP when unconfigured; `subscribedEvents()` → `['phlix.library.item.added']`.
- **Settings intake**: `configure()` normalizes through `src/MusicBrainzSettings.php` — every boolean parses, never casts (M-MUSICBRAINZ-37/-039): `enabled` goes through `parseStrictBool`, so real bools and int `0`/`1` pass verbatim, the legacy `'true'`/`'false'`/`'1'`/`'0'` strings take the value they spell (with an `E_USER_NOTICE`), and anything else keeps the fail-closed `false` default — junk can never switch the plugin on (`auto_enrich` and `fetch_album_art` parse the same way against their permissive `true` defaults; a `(bool)` cast happens nowhere), the `user_agent` gate is enforced (enrichment only runs when the UA contains a URL, the `://` substring; an email-only UA leaves `isConfigured()` false with one logged warning), `rate_limit_delay` is clamped to the `MIN_RATE_LIMIT_DELAY_MS` 1000 ms floor / `MAX_RATE_LIMIT_DELAY_MS` 60000 ms ceiling and falls back to 1100 ms for non-positive-integer values.
- **Flow**: `onMediaItemAdded()` enqueues into `src/EnrichmentQueue.php` (in-memory, cap 10000, never persisted) and arms the drain timer; one item leaves per rate-limit interval via `drainOne()` → `src/MusicBrainzApi.php` (searches, lookups, Cover Art Archive) → `src/MetadataEnricher.php` parses into `src/MetadataEnrichmentResult.php` → persisted through the host's `ItemRepository::update()`.
- **Transport**: `src/HttpClient.php` (implements `src/HttpClientInterface.php`) is venue-gated: the async `Workerman\Http\Client` leg (host class, `class_exists`-guarded) runs only where the loop can wake its cooperative wait — under `Workerman\Events\Swoole` the async arm is structurally dead for https (estate event-loop TLS law), so every production https leg is the bounded blocking cURL arm, as do plain CLI / PHPUnit venues; that stall is the registered posture phlix-server `docs/dev/BLOCKING_IO_EXCEPTIONS.md` Exception 21.
- **Timer discipline**: `onDisable()` disarms the timer but KEEPS the backlog INTRA-INSTANCE (it is user work); `onEnable()` re-arms against a carried queue without waiting for a fresh event. Host reality narrows that carryover's scope: `PluginLoader::enable()` (phlix-server src/Plugins/PluginLoader.php:485) instantiates a fresh entry on every enable, so a real disable→re-enable toggle starts an EMPTY queue and the backlog drops — the operator-visible law in README/plugin.json; the intra-instance re-arm is pinned with that limit by `MusicBrainzPluginDisableTest` (phlix-musicbrainz-017); a failed arm (non-int `Timer::add()` answer or throw) leaves the arming flag unlatched so the next enqueue retries; a tick that empties the queue — or finds it empty — deletes its own timer. `Workerman\Timer` is `class_exists`-guarded (a deliberate no-op under PHPUnit); `setDrainTimerSeamsForTesting()` is the `@internal` test seam.
- **Manifest**: `plugin.json` — `type: metadata-provider`, `version` 0.4.0, `phlix_min_server_version` 1.2.0, six settings (`enabled`, `user_agent`, `rate_limit_delay`, `auto_enrich`, `fetch_album_art`, `search_depth`).
- **Mirror law**: `tests/Unit/PluginManifestReadmeMirrorTest.php` pins that every README settings-table Description cell is byte-identical to the `plugin.json` description, that the `rate_limit_delay` row discloses the floor/ceiling/fallback using the SAME numbers as the `MusicBrainzSettings` constants, and that the `user_agent` link stays rendered below the table. Manifest-sync discipline for the UA is pinned by `tests/Unit/MusicBrainzUserAgentTest.php`: the `plugin.json` `user_agent` default must equal the single-source `MusicBrainzSettings::DEFAULT_USER_AGENT` constant, and that constant must self-identify with the manifest `version`.
- **Host seams**: the host classes the plugin talks to (`Phlix\Media\Library\ItemRepository`, `Phlix\Media\Library\MediaItem`, `Workerman\Http\Client`, `Workerman\Worker` shape) are deliberately NOT composer dependencies; PHPStan resolves them through the verbatim-shape stubs in `tests/Stub/` wired via `bootstrapFiles` in `phpstan.neon`, which keeps level 9 clean with no `ignoreErrors` and no baseline. `Workerman\Timer` is deliberately not stubbed.
- **Security gate**: `scripts/security-audit-check.php` runs `composer audit --locked --format=json` over the whole lock and is pinned by `tests/Unit/SecurityAuditCheckTest.php`.
- **Tests**: `tests/Unit/` (433 tests), bootstrap `tests/bootstrap.php`.

## Conventions

- `declare(strict_types=1);` at the top of every PHP file, below a `@copyright`/`@license` docblock; `final` classes.
- `onEnable()` performs zero HTTP; enrichment is deferred through the queue. Persisted writes merge, never clobber (`album_art` is monotone once set).
- `duration_ms` is MusicBrainz milliseconds; the host's top-level `metadata.duration` is seconds — never mix the two.
- Setting edits are not live: the running plugin re-reads them on disable/re-enable (or server restart).
- Never add `--no-dev`, `continue-on-error`, or an `if:` condition to the `composer-audit` job, and keep it last in `.github/workflows/test.yml` — `tests/Unit/SecurityAuditCheckTest.php` fails on each of those edits. The only escape hatch for an advisory is `config.audit.ignore` in `composer.json`.
- No PDO/raw mysqli; this plugin makes no direct DB calls.

## Known drift

- Closed at S-mb-006: the missing `ManifestContractTest` counterpart — `tests/Unit/ManifestContractTest.php` now carries the example-plugin prescription pins (entry autoloads and names the class, the contract trio is live, `events` equals `subscribedEvents()` through `EventNameMap::toAlias()`, `type` round-trips `ManifestType`, `name` keeps the prefix, source identity is the canonical slug), and `tests/Unit/MusicBrainzPluginMetadataSourceTest.php` pins the triad's behavior. The manifest remains additionally pinned by the README mirror test and the UA-sync tests named under Mirror law above.

## Git

- Branch off `master`; one concern per PR. Remote: `https://github.com/detain/phlix-plugin-musicbrainz.git`.
