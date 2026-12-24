# Changelog — phlix-plugin-musicbrainz

All notable changes to this plugin are documented here. The format follows
Keep a Changelog; versions follow SemVer. Dates are commit dates; SHAs point
at the introducing commits on `master`. Catalog release entries are built from
git tags — the published tags are `v0.1.0` (lightweight, `dc5e736`), `v0.2.0`
(annotated, `ed37ee5`) and `v0.4.0` (annotated, `64e852c`).

## Semver-era disclosure

`plugin.json` has declared **0.4.0** since `1367653` (2026-07-22). The 0.2.1
(bumped by `720488e`, 2026-07-13) and 0.3.0 (bumped by `f47baa8`, 2026-07-20)
lines were **never tagged**, and the `v0.4.0` tag was placed only on
`64e852c` (2026-10-30), three months after the version bump. The phlix-plugins
catalog pins release entries by tag with the version read from `plugin.json`
at that tag, so the untagged windows below were resolvable only through the
dev channel (default-branch HEAD pin); their behaviour first shipped to users
in the tagged 0.4.0 release. The version sections below mirror the
`plugin.json` declaration history; each is annotated tagged/untagged.

## [Unreleased]

- [S-mb-006 r1] 2026-12-24 — claim cure (r1 review, 1 major + 4 minor): the entry below describes real registration, but its headline consequence — "consulted writes land in the host's `metadata_json.plugin_enriched` ledger" — cannot happen, and the same assertion was repeated in AGENTS.md and in the entry class's own docblocks. Corrected forward per the verbatim-history law (the entry below stays exactly as landed). **(major — registration is real, consultation is not.)** Every host path that can write the stamp is gated to `['movie','series']` and this source answers music types only, so it is never consulted: `PluginMetadataEnricher` — the ledger's ONLY writer — early-returns at `ENRICHABLE_TYPES` before the registry is touched (phlix-server src/Media/Metadata/Enrichment/PluginMetadataEnricher.php:66, :112; stamp site :174), `BackgroundEnrichmentSubscriber.php:58/:104` carries the same gate ahead of `forMediaType()` at :109, and `MovieMetadataResolver.php:332`/`SeriesMetadataResolver.php:532` pass the literals `'movie'`/`'series'` to `PluginSourceConsultation::consult()`, whose source set is `SourceRegistry::forMediaType()` — a strict `in_array($mediaType, $source->supportedMediaTypes(), true)` filter (Resolution/SourceRegistry.php:186) that `['track','album','music','audio']` fails. Net: no host code path can call this source's `search()`/`getDetails()`, so the due-gate and `SourceRateLimiter` never see `musicbrainz` and no stamp can land. The consulted siblings prove the direction — omdb (`OmdbPlugin.php:474-477`), anidb (`AnidbMetadataProvider.php:1095-1098`) and myanimelist (`MyanimelistMetadataProvider.php:640-643`) all declare movie/series. What membership DOES buy is the registry entry and the admin source list, which reads `SourceRegistry::names()` with no type filter (`AdminMetadataSourceController::index()`), so `musicbrainz` does appear to an operator there. The seat's repos are phlix-plugin-musicbrainz + phlix-shared (read-only), so the host `ENRICHABLE_TYPES` widening is OUT OF SCOPE here and is recorded as a phlix-server follow-up; the triad's legs, `MUSIC_TYPES` and the gate-free registration are all left correct — only the asserted consequence was false. **(minor — inert detail keys.)** `getDetails()` emitted `artist` and `barcode`, neither of which the host's canonical detail surface reads (`FieldMappers.php:258-285` is a fixed vocabulary; `SourceRecord::CANONICAL_FIELDS` carries no such key) — the same law this step's own `status` pin asserts. The artist credit now rides the CONSUMED `overview` slot, matching `search()`, and `barcode` is not emitted at all; the throttled drain still persists barcode through `MetadataEnricher`, which is a different boundary and is untouched. **(minor — over-broad cover-art prose.)** "a poisoned listing can name no foreign display bytes for another release" was true of only one of the two legs: `isTrustedCoverArtUrl()` returns true for ANY path on coverartarchive.org before a path test (`src/MusicBrainzPlugin.php:596-599`), while only the archive.org leg is release-bound (:601-605). The code is faithful to the law it mirrors (`MusicBrainzApi::isSafeCoverArtUrl()`, `src/MusicBrainzApi.php:1735-1753`, identical structure), so the prose was the defect and is now qualified leg-by-leg, with a CAA path-binding named as a candidate follow-up for BOTH fences together. **(minor — a no-HTTP pin that proved nothing.)** `testSearchDeclinesWithoutHttpWhenUnconfigured` built its counting client but never wired it into the plugin, so `calls === 0` held by construction and a regressed config gate would have dialed the real network and still passed; the client is now injected via a new `unconfiguredPlugin()` helper (the same reflection seam as `configuredPlugin()`, minus the `enabled`/UA settings) so the pin has teeth. **(minor — undeclared files.)** This step's AGENTS.md/CHANGELOG.md hunks sit outside the seat's Files list; recorded here, per the estate's standing classification of an out-of-list CHANGELOG hunk as minor, since the entry is landing law and the AGENTS.md line edited was the drift the step cures. Gates re-run at this tip: full suite OK, phpstan level 9 clean on `src`, phpcs PSR-12 clean.

- [S-mb-006] 2026-12-24 — `MetadataSourceInterface` adoption (musicbrainz-006): the entry class `MusicBrainzPlugin` now implements the shared metadata-source contract alongside the lifecycle/configurable pair (`implements LifecycleInterface, ConfigurableInterface, MetadataSourceInterface`), so the host `PluginLoader`'s `$instance instanceof MetadataSourceInterface` gate (phlix-server src/Plugins/PluginLoader.php `wire()`/`unwire()`) registers this plugin into its metadata SourceRegistry on enable and deregisters it on disable — the provider registry, the `metadata.provider_priority` lists, the due-gate and the `SourceRateLimiter` see `musicbrainz` like any built-in source, and consulted writes land in the host's `metadata_json.plugin_enriched` ledger (`PluginMetadataEnricher`'s stamp site). Sibling pattern followed: the omdb plugin implements the triad directly on its entry class; the anidb/myanimelist shape (adapter behind the provider) was not needed here. The triad is a READ-ONLY surface — it never persists; enrichment writes stay the throttled drain's job. `sourceName()` answers the new public constant `SOURCE_NAME = 'musicbrainz'` (a persisted ordering key, single-source like the UA constant law); `supportedMediaTypes()` answers the drain's own `MUSIC_TYPES` vocabulary (`track`/`album`/`music`/`audio`, every member a host `media_items.type` slug), so the registry indexes the source exactly where the plugin enriches. `search()` is release-centric — the Cover Art Archive image leg is keyed by RELEASE MBID, so the triad's external id is a release MBID end to end; rows carry `{id, title}` with the flattened artist credit as the advisory `overview`, and rows without a usable non-empty id drop (mixed-shape degrade law, no casts of junk). `getDetails()` builds BY OMISSION mirroring the omdb wire law: `external_ids.musicbrainz` always, `title`/`year`/`artist`/`barcode` only when they carry usable values (only a date-shaped `YYYY`/`YYYY-MM`/`YYYY-MM-DD` yields a year), and a failed lookup degrades to `[]` under the M-MUSICBRAINZ-04 indistinguishable-null collapse. `getImages()` emits all art under the canonical `poster` group, front/Primary rows first, smallest-sufficient rendition first — and every URL passes the cover-art trust gate BEFORE crossing: `isTrustedCoverArtUrl()` composes the public `HttpClient::isPinnedHttpsAuthority()`/`hostMatchesTrustedDomain()`/`pathIsArchiveOrgItemOf()` predicates (the very law `MusicBrainzApi::isSafeCoverArtUrl()` and the transport fence share, so the two fences cannot drift), and a poisoned listing can name no foreign display bytes for another release. All three legs decline WITHOUT HTTP when the plugin is unconfigured (enabled + contact-URL gate, phlix-musicbrainz-010 discipline) and ignore unknown option keys per the contract. New pins: `tests/Unit/ManifestContractTest.php` (6 tests — this repo's first ManifestContractTest counterpart, curing the AGENTS.md §Known drift line; entry autoloads and names each other with the class, the contract trio is live, manifest `events` equals `subscribedEvents()` canonicalized through `EventNameMap::toAlias()`, `type` round-trips `ManifestType`, `name` keeps the prefix, source identity is the canonical slug grammar) and `tests/Unit/MusicBrainzPluginMetadataSourceTest.php` (12 tests — the no-HTTP decline gate, row shaping/drops, build-by-omission, trust-gated emission with the scheme-downgrade/userinfo/authority-terminator/foreign-release refusals). Gates at this tip: full suite OK, phpstan level 9 clean on `src`, phpcs PSR-12 clean.

- [S-mb-015] 2026-12-24 — README rate-limiting + UA sections, one coherent rewrite (phlix-musicbrainz-018/-045/-046/-047/-048/-050), docs-only, src read throughout. **(045 — one word for the budget.)** The same document stated two obligations for one etiquette: the rate section said MusicBrainz "requires" 1 req/s while the `rate_limit_delay` cell said it "asks for" it, leaving a reader unable to tell upstream law from local policy. The upstream statement is now "requests no more than 1 request per second" at BOTH surfaces (README section + the byte-mirrored `plugin.json` cell, moved together so `PluginManifestReadmeMirrorTest`'s cell-identity arm stays green), and the law/floor language is reserved for what the plugin itself enforces — the section now says plainly that this is published etiquette the plugin treats as law. **(048 — one unit style, two named floors.)** "(floor of 1s)" reintroduced the unit dialect S-27 retired and merged two distinct constants into one clause; the section now names each mechanism with its own unit: the API-layer pacing delay floor of **1000 ms** (`MusicBrainzSettings::MIN_RATE_LIMIT_DELAY_MS`) and the queue dispatch-spacing floor of **1.0 s** (`EnrichmentQueue::MIN_INTERVAL_FLOOR_SECONDS`), plus the reason both exist — one queue item performs several API calls (M-MUSICBRAINZ-10). **(050 — the in-flight window.)** "one queued item per interval" described start-spacing only; dispatch is gated TWICE (phlix-musicbrainz-006), and the second gate — `DEFAULT_IN_FLIGHT_WINDOW` = 2, pin-paired to `MusicBrainzApi::MAX_CONCURRENT_PER_HOST` — was undocumented. A new paragraph separates the two: legs overlap by at most two while each still starts no sooner than one interval after the last. **(018 — Failure & Backoff.)** The section documented fixed pacing only and omitted the failure behavior the code ships, which is exactly what an operator reaches for when enrichment "silently does nothing". New `### Failure & Backoff` subsection states the ladder (`delay × 2^level`, capped at level 6 = ×64 and at 60000 ms — `MAX_BACKOFF_LEVEL`/`MAX_BACKOFF_MS`), the neutral-status law (only a genuine 200 with a delivered body resets the climb; a 304/404 mid-climb neither shortens nor restarts it), the machine-wide climb under a shared ledger, Retry-After obedience (`max(delay × 2^level, Retry-After)`, same 60 s cap), the park REFUSAL (`MusicBrainzParkRefusal` thrown rather than raw-uslept by a serial non-coroutine caller), and the miss-vs-failure indistinguishability law — a collapsed empty section means "no match" *or* "could not ask", bounded by the one-warning-per-error-answer log law. **(046 — the UA law stated once.)** Three prose copies of the gate (the pinned cell, the note below the table, the rate section) had already drifted — only one named `isConfigured()`, only one said "customize if you run a fork", and the mirror test pins TABLE cells only, so the unpinned copies were free to diverge silently. The pinned `user_agent` cell is now the single canonical statement; the note below the table and the rate section both became pointers, keeping only the one operator-facing extra ("add your email alongside the contact URL if you like"). **(047 — already true, verified not changed.)** The Default cell already carried the full UA literal with no ellipsis inside the backticks, and `testUserAgentDefaultIsIdenticalAcrossAllThreeSurfaces` pins that literal across README/plugin.json/`DEFAULT_USER_AGENT`; nothing to land. No behavior change; the etiquette link stays rendered below the table. Gates at this tip: suite OK, phpstan level 9 clean on `src`, phpcs PSR-12 clean.

- [S-mb-014] 2026-12-24 — queue-law reconciliation (phlix-musicbrainz-017): the disable/restart semantics disagreed three ways — README + plugin.json said "queued items are dropped when the plugin is disabled", `onDisable()`/`onEnable()` (the MBS-047 law) kept the backlog and re-armed against it, and on the host neither is what an operator sees, because `PluginLoader::enable()` instantiates a fresh entry class on every enable (phlix-server src/Plugins/PluginLoader.php:485) and disable/unwire forgets the old instance — so re-enable always starts from an EMPTY queue and the backlog drops anyway. Adopted the host reality as the single law: docs (README Settings paragraph + Backfill sentence, plugin.json `auto_enrich` description, and the AGENTS.md Timer-discipline bullet) now state the drop AND its cause (fresh instance on re-enable); the byte-identical README↔manifest mirror keeps `PluginManifestReadmeMirrorTest` green. The intra-instance carryover is RETAINED but pinned to its true scope rather than retired: the `onEnable()`/`onDisable()` comment blocks and the 047 test docblock name the host replace-on-enable fact and the `MusicBrainzPluginDisableTest` gained `testHostReplaceOnEnableLawBacklogDoesNotCrossInstances` — a re-enable builds a new plugin and its queue is empty (if work ever leaked across instances via a static/persisted carrier, the docs' drop law would be false and this test reddens). No behavior change. Gates at this tip: suite OK, phpstan level 9 clean on `src`, phpcs PSR-12 clean.

- [S-mb-025 r2] 2026-12-24 — memo-retention cure (r1 review, major): the handle memo this step landed made the body write callback outlive the call — libcurl parks the installed `CURLOPT_WRITEFUNCTION` on the handle until the next dial re-installs one, and that closure captures the accumulator by reference — so the last exchange's body stayed resident in the worker for the life of the client, one gigantic string per origin (measured 4,203,864 bytes held after the caller dropped a 4 MB response), uncounted by any of the memo accounting this file governs. `getBlocking()` now detaches the accumulator on EVERY post-exec path: immediately after `curl_exec()`/`curl_getinfo()`/`curl_errno()` are read, `$delivered = $body; $body = '';` hands the response a snapshot while the parked closure points at an empty slot, so the bytes free as soon as the caller drops the response. The detach sits before the branches, not only on the success return the review's fix-path sketch sketched, because the parked callback retains the partial accumulator on the `headerOverflow` and `!=$completed` refusals too (the `tooLarge`/errno legs evict the handle and die with it). Pin: `tests/Fixture/keepalive_router.php` gains a `/big` leg (a plain 4 MB body) and `HttpClientKeepAliveTest` a `memory_get_usage()` delta across `unset()` + `gc_collect_cycles()` — retained < 1 MB, the memo entry still alive, the next dial still riding the SAME connection (X-Req 2). The `memoBlockingHandle()` docblock now states the fork-drop law correctly: dropping the last reference IS the release (PHP 8 freed a `CurlHandle` when its refcount hit zero — the repo retired `curl_close()` as a no-op in `1fd6beb`), so the child releases only its own reference while the parent's dup'd file description keeps the connection alive. Gates at this tip: suite OK 545 tests / 2805 assertions, phpstan level 9 clean on `src`, phpcs PSR-12 clean; the pin is mutation-toothed — removing the detach reddens it with the retained body measured (4,218,504 bytes).

- [S-mb-025] 2026-12-24 — blocking-leg connection reuse + gzip (musicbrainz-042, merged PERF-007 / NET-003b): `HttpClient::getBlocking()` built a fresh `curl_init()` per call, so every exchange paid a full TCP+TLS handshake, while the keep-alive/TLS-session law lived in the docblock of `$asyncClients` — the memo on the async arm that is structurally dead for production https [phlix-musicbrainz-001]. The law now holds on the leg that actually carries the traffic. New `private array $blockingHandles` memoizes ONE cURL handle per dial ORIGIN (`originKey()` = scheme://host:port, lower-cased scheme+host, an explicit port kept, path and query absent); the key space is bounded by the trust fence, not by caller goodwill (musicbrainz.org / coverartarchive.org / archive.org and their subdomains, plus loopback fixtures only), so the map holds a handful of handles. **Fork shape:** every entry is stamped with the pid that built it and a foreign-pid entry is DISCARDED before use — a forked child inherits the parent's socket, and driving it would interleave two processes' HTTP on one connection with the parent's TLS session — so the child rebuilds its own handle (`memoBlockingHandle()`). **Eviction:** a handle whose transfer died (nonzero `curl_errno`) or that our own byte budget abandoned (`tooLarge`) leaves the memo; the reuse exists to keep GOOD handshakes, never to launder a broken one. **What made reuse safe:** the whole option map is re-installed on every dial and the body now has exactly ONE sink — `CURLOPT_WRITEFUNCTION` is installed unconditionally (a plain accumulator when unbudgeted, the capped abort when budgeted) and `CURLOPT_RETURNTRANSFER` is gone, so no per-exchange closure can survive on a shared handle to steal the next exchange's bytes; `curl_exec()`'s return value is read only as the completion flag (`!== true` yields the old `!is_string($response)` refusal shape). The [musicbrainz-008] errno-decisive mapping and the [phlix-musicbrainz-035]/[musicbrainz-010] header caps are untouched and re-pinned on a reused handle. **Encoding:** `CURLOPT_ENCODING => 'gzip'` — without it libcurl advertises NOTHING at all (measured on this plate: no `Accept-Encoding` line reaches the server), so a transport that decodes happily was never offered a compressed body; because the write callback sees libcurl's DECODED chunks, every byte budget keeps counting delivered content and compression can neither smuggle past a budget nor starve one. New `tests/Fixture/keepalive_router.php` — a long-lived HTTP/1.1 keep-alive server (NOT a `php -S` router: a router script is executed per request and closes the socket after each reply, so it cannot hold a listening socket nor witness reuse; measured `CURLINFO_NUM_CONNECTS` is 1 per request against `php -S`) that numbers its accepted connections and the requests within each, plus `X-AE` echoing the client's `Accept-Encoding` and a `/gzip` leg serving ~4.8 KB of text compressed to well under 1 KB. New `tests/Unit/HttpClientKeepAliveTest.php` (12 tests, 92 assertions): reuse read off the SERVER side (two dials, one connection, request counters 1 and 2), budgeted/unbudgeted mode switches on one connection with all three bodies intact, two origins keep two handles and neither is disturbed, one handle object across four dials, dead-transfer and budget-abort eviction with a rebuilt next dial, the foreign-pid fork guard (the stamp is corrupted rather than forking — same code path, no pcntl dependency, no child to keep out of PHPUnit's result stream), gzip advertised on the wire, gzip decoded transparently and budgeted on delivered bytes, the origin-key grammar, and an unkeyable URL refused without touching the memo. The seat's total-wall-time smoke is replaced by the connection index on the stated law: a timing assertion on a loaded bench proves nothing about handshakes, exactly as the cooperative wait refuses to prove a deadline on scheduling headroom. Mutation-toothed: reuse-off reddens 4, gzip-off reddens 3, fork-guard-off reddens 1, either eviction removed reddens its own leg. Gates at this tip: suite OK 544 tests / 2798 assertions, phpstan level 9 clean on `src`, phpcs PSR-12 clean.

- [S-mb-009] 2026-12-24 — per-host slot ledgers (phlix-musicbrainz-009/-028): the pacing law finally matches its "per-host" wording. The process-wide next-slot stamp became a per-host map (`MusicBrainzApi::$nextSlotHrMsByHost`), the single Swoole limiter channel became a per-host map (`$limiterChannels`, one `MAX_CONCURRENT_PER_HOST` channel per dialed host — genuinely per host now), and `SharedRateLedger`'s shared bucket became a per-host map keyed by the dial target (the flock file's shape changed from `nextSlotMs` to `buckets{host:{nextSlotMs}}`; a pre-009 file decodes to the empty state and self-heals on the first reservation — one lost stamp on upgrade, never a wedge). Every reservation is keyed by the host actually dialed (`hostKeyFor()`; a nameless belt target shares the canonical `musicbrainz.org` bucket, the conservative direction), so a multi-hop artwork walk spends coverartarchive.org's / archive.org's budget instead of the API's, and interleaved mb.org + CAA legs never starve each other. The 429 park window and escalation level stay host-wide on purpose — a throttle is a signal against the client's IP — and both docblocks state that choice. musicbrainz-028 resolved by stating the law at both walk call sites: `MusicBrainzApi::fetchImage()` paces every hop (the walk that chains hosts in production), while `HttpClient::get()`'s JSON walk dials redirect hops on the initial target's single reservation — accepted because the ws/2 JSON paths do not redirect in practice. `processStateForTesting()` exposes the per-host truth (`nextSlotHrMsByHost`, `limiterFreeTokensByHost`) and every coupled pin follows. New pins: interleaved mb.org+CAA legs cost one delay per host (not per hop) on both the ledgerless statics and the shared file, the stale-bucket horizon law applies per host with the foreign stale bucket dropped on write-back, and a docblock-truth pin that the "per-host" wording is literally true at every pacing site.

- [S-mb-018] 2026-12-23 — CHANGELOG register corrections + README toolchain currency (phlix-musicbrainz-022/049/051), append-only: nothing below is rewritten — the verbatim-history law holds, so the mispointed text and the misnamed seam stay exactly as landed and are corrected forward, here. **(1) The S-24 pair, disambiguated.** Two entries in this section share the ordinal `[S-musicbrainz-24]` AND the date 2026-12-10, and read as one record unless each is opened; they are an ORDERED PAIR of dependency steps: the **v0.59 re-pin** (`863ac53`, constraint `^0.54.0` → `^0.59.0`, the lock node replaced by hand because composer was forbidden in that lane) came FIRST in time and sits 16 lines BELOW (as this entry lands: seven entries intervene, `[S-musicbrainz-31]` through `[S-musicbrainz-25]`); the **v0.60 refresh** (`25c11ff`, constraint `^0.59.0` → `^0.60.0`, a plain `composer update detain/phlix-shared`, with its `7bd87ef` content-hash correction and its `b5e152a` erratum) came SECOND and heads the pair. Reading order here is newest-first, which inverts the order of events. **(2) Pointer correction.** The v0.60 refresh entry's clause "the 12-10 entry **above** records the earlier composer-forbidden no-op regen" points the wrong way: the entry it means is the v0.59 re-pin, which sits **below** it; a reader following "above" lands on the unrelated `[S-musicbrainz-31]` phpunit-strictness entry. The erratum's "below" (the refresh entry sits directly beneath it) is correct and is left as written. **(3) Seam-name correction.** The phlix-musicbrainz-017/019 entry names "a public `processStateSnapshot()` observation seam"; the shipped name is `MusicBrainzApi::processStateForTesting()` (`src/MusicBrainzApi.php:361`, `public static`, `@internal` — no production consumer may bind on it). `processStateSnapshot()` exists nowhere in the repo, and every caller in `tests/Unit/` already uses the shipped name. **(4) Toolchain figure.** README.md:126 stated "PHPStan 2.3" while `composer.lock` has carried 2.4.0 since `1dca388`; the sentence now states each tool's locked figure beside its declared caret (PHPUnit 12.5 / `^12.5`, PHPStan 2.4 / `^2.3`, PHP_CodeSniffer 4.0.4 / `^4.0`), so a caret-resolved minor bump can no longer read as a stale version claim. Docs-only change; gates re-run at this tip: suite OK 433 tests / 2259 assertions, phpstan level 9 clean on `src`, phpcs PSR-12 clean.

- [S-mb-018 forward-record] 2026-12-16 — the three commits that landed atop the last recorded entry and were never logged (phlix-musicbrainz-021; record-on-land law, the register caught up by this sweep on 2026-12-23 — the entries below are the forward record, not a rewrite). `1dca388` "updated libs" is `composer.lock` alone, zero src/test/manifest change: `phpstan/phpstan` 2.3.7 → 2.4.0, `phpunit/phpunit` 12.5.45 → 12.5.50, `phpunit/php-code-coverage` 12.5.8 → 12.5.10, `nikic/php-parser` v5.9.0 → v5.10.0, `sebastian/comparator` 7.1.8 → 7.1.9, `sebastian/complexity` 5.0.0 → 5.0.1, and `myclabs/deep-copy` 1.14.0 leaves the corpus (phpunit required `^1.14.0` at 12.5.45 and requires it no longer at 12.5.50, and no other requirer survives in the lock), taking the audit corpus 32 → 31 locked packages (5 require + 26 require-dev). Every move stays inside its unchanged `composer.json` caret. `1fd6beb` "chore(deps): dep-wave 2026-12-16 — musicbrainz seats" is 27 deleted lines, zero insertions, no behavior change. **SRC:** `HttpClient::getBlocking()` drops its `curl_close($ch)` after `curl_exec()`/`curl_getinfo()` — the call has been a no-op since PHP 8.0, the handle is released once its last reference goes; `a460e40` (0.2.1 era) removed an earlier instance of the same line, the 0.3.0 wave-1 rewrite `fc71084` reintroduced it, and this retires it for good (census: `grep -rn curl_close src/ tests/` is empty). **TESTS:** 26 `ReflectionProperty::setAccessible(true)` calls go across 8 files — also a no-op, since PHP 8.1 reflection is always accessible. `1ec2420` "chore(ci): SHA-pin floating action refs (dep-wave floats)" pins the last two floating refs in `.github/workflows/test.yml`, both `actions/checkout@v7` (the phpunit matrix job and the final `composer-audit` job), to `3d3c42e5aac5ba805825da76410c181273ba90b1` = v7.0.1 under the estate action-pin law, tag recorded in the trailing comment; every other `uses:` ref was already SHA-pinned, and the `composer-audit` job stays last and unconditioned.

- [S-musicbrainz-24 erratum] 2026-12-11 — record correction (r1 review, minor): the lock-refresh entry dated 2026-12-10 below listed a `description` change among the shared-node diff fields; no `description` field moved (byte-proof: parent and child lock descriptions identical, and the v0.59.0/v0.60.0 source manifests carry the same description). Erratum: the 2026-12-10/11 lock-refresh entry listed a description change; no description field moved — record correction only, no behavior or lock delta; every other claimed field (version, source/dist references, suggest.ext-sodium addition, support link, time, content-hash) verified true. The entry below is preserved verbatim per the verbatim-history law.

- [S-musicbrainz-24] 2026-12-10 — dependency refresh (phlix-musicbrainz-025), owner-ruled option A: an AUTHORIZED lock lane for this step (composer permitted, plate P1/P2 precedent; the 12-10 entry above records the earlier composer-forbidden no-op regen). `detain/phlix-shared` constraint raised `^0.59.0` → `^0.60.0`; plain `composer update detain/phlix-shared` (that package only) re-pinned the lock to v0.60.0 (source `c61cdd1d905c171dc9e107fa2996b90fa5b53b5d`, tag object `3f0c2215f33c63c512a1f1c53da4ed6477742a79`, ls-remote-verified before use). The lock diff is confined to the shared node (version, source/dist references, the v0.60.0 `suggest.ext-sodium` addition, description, support link, time) plus the composer-computed `content-hash` (`9f4027ae…` → `81f2515f…`); no other package moved and the transitive psr set is untouched. Unlike the earlier entry, this lane's verification ran on a genuinely re-installed vendor tree (composer update placed v0.60.0 in `vendor/`), so the figures are true-new-SDK numbers: full suite OK 429 tests / 2233 assertions — exactly the parent-measured figures (the parent run executed on the as-found stale v0.54 vendor, disclosed; zero drift between generations), `php scripts/security-audit-check.php` passes with the corpus unchanged at 32 locked packages (5 require + 27 require-dev, zero advisories before and after — SecurityAuditCheckTest floors untouched), phpstan level 9 clean against the new SDK, phpcs PSR-12 clean, `composer validate --strict` valid. No code changes were required: the shared symbols this plugin consumes resolve identically on v0.60.0, as the finding predicted.

- [S-musicbrainz-31] 2026-12-10 — tests (phlix-musicbrainz-028): phpunit.xml gains the strictness floor — `failOnWarning`, `failOnNotice`, `failOnDeprecation`, `failOnRisky` and `beStrictAboutOutputDuringTests` all ON. Measured: full suite OK 429 tests / 2233 assertions / zero skips, errors and failures on host PHP 8.3.37, and the same exact figures on PHP 8.4.28 (docker php:8.4 image, `--no-coverage` there only because the bare image lacks the pcov driver — CI installs `coverage: pcov` so the coverage report path runs on the matrix; zero 8.4 deprecations surfaced, none silenced). PHP 8.5 has no local venue; the CI matrix (8.3/8.4/8.5) is the authority there and any surfaced deprecation lands as a visible red, not a flag relaxation.

- [S-musicbrainz-30] 2026-12-10 — tests (phlix-musicbrainz-027): added sanitized live-shape goldens `tests/Fixture/live/{recording,release,artist,coverart}.json` and `tests/Unit/MusicBrainzApiLiveShapeTest.php`, which flow every capture through the real decode path (search list parsing via `decodeRows`, the release leg through `fetchAlbumData`, credit lists through `artistCredits`) and fossilize the persisted flat shapes behind the two historical incidents — nested `label-info[].label.name` and live `media[].format` (with fixture tripwires pinning that the goldens carry NO flat `media-format`/row-level `label-info.name` keys, so the old dead-key assumptions can never sneak back in) — plus the `duration_ms` milliseconds law, the ordered featured-artist credits with joinphrases, position/number null fossils from search rows, the four-section stored shape, and the boolean `album_art` marker. Suite 424→429 tests, 2171→2233 assertions exact; phpcs PSR-12 clean on the new file; phpstan unaffected (paths = src).

- [S-musicbrainz-29] 2026-12-10 — docs (phlix-musicbrainz-026): new README “Stored Metadata” section documenting the persisted `musicbrainz` object — the `artist`/`album`/`tracks`/`album_art` sections with every key cross-checked against `persist()` and the `MetadataEnricher` parsers; the `tracks` legacy misnomer law (ONE flat recording record, never a list); `album_art` as a boolean presence marker with no bytes stored; the `duration_ms`-vs-host-seconds unit contract; partial `date` shapes; scrub/cap/null-when-absent field semantics; and the merge-not-clobber rules (fresh-row re-read, per-section carry-forward on empty re-enrichment, monotone `album_art`). Docs-only; src read throughout.

- [S-musicbrainz-28] 2026-12-10 — auto_enrich truth + settings-effect timing (phlix-musicbrainz-009 plugin half): the `auto_enrich` description (byte-mirrored in `plugin.json` and README) no longer over-promises — the pending backlog is an in-memory queue, items still waiting when the plugin is disabled or the server restarts are dropped and never retried, and “fill in gradually” is qualified to the following intervals; the README Settings note now states when edits take effect (not live — the plugin re-reads on disable→enable or server restart, in-flight legs may finish under the old settings). Plugin-side only; the host-side half of the finding is routed elsewhere. Mirror cell identity + full suite (424/2171 exact) green.

- [S-musicbrainz-27] 2026-12-10 — docs style/cell conventions (phlix-musicbrainz-024/054): `search_depth` now names its antecedent — deep searches artists “when no release match was found” — byte-identically in both the `plugin.json` manifest and the README mirror cell; the three-spelling drift around the default delay (`1100`, `1100ms`, `~1 request/second`) is collapsed to one form (`1100 ms`, `1 request per second`) across the rate_limit cell, the mirror test pin and the API Rate Limiting prose; the API Rate Limiting section moved above Development (law-before-toolchain reading order); and `auto_enrich`'s label became `Enable auto-enrichment` under one label law — boolean settings carry imperative Enable/Fetch labels, non-boolean settings noun phrases (matching the estate sibling plugins). Mirror test re-pinned; full suite, phpstan level 9 and phpcs PSR-12 clean.

- [S-musicbrainz-26] 2026-12-10 — docs currency (phlix-musicbrainz-043): the Install section now states the enable step — installing does not activate the plugin; operators must toggle **Enable MusicBrainz** (default off, matching `plugin.json`'s `enabled.default = false`) before expecting enrichment.

- [S-musicbrainz-25] 2026-12-10 — docs currency (phlix-musicbrainz-023/041/042): the README Requirements paragraph is now bullets stating the real contract — PHP floor, `ext-curl` AND `ext-mbstring` (both were declared in `composer.json` while the prose named only curl), the transport doctrine, and the host-class policy with the actual `tests/Stub/` roster (`PhlixItemRepository.php`, `PhlixMediaItem.php`, `WorkermanHttpClient.php`, `WorkermanWorker.php`); `Workerman\Timer` is now correctly described as `class_exists`-guarded at both queue-drain call sites and deliberately NOT stubbed (the old text wrongly listed it among the stub-resolved DI classes). Internal ticket codes were dropped from the README paragraph and the `phpstan.neon` comments got the same treatment (prose kept, codes removed); no claim now contradicts `composer.json`, `phpstan.neon` or the on-disk stub files.

- [S-musicbrainz-24] 2026-12-10 — dependency re-pin (phlix-musicbrainz-025): `detain/phlix-shared` constraint raised `^0.54.0` → `^0.59.0`, the current estate generation, co-solvable with the host server's `^0.59.0` pin; `composer.lock` re-pins the shared node to v0.59.0 (source `6b43adb3ab3472e21c1edabf08ac1e1da6d5999b`). Lock updated WITHOUT invoking composer (forbidden in this program): the packages[0] entry was replaced byte-for-byte from the composer-produced v0.59.0 lock text in `phlix-plugin-example/composer.lock` (same vcs-repositories shape, same plugin-api-version 2.9.0), cross-verified field-by-field against the independently composer-produced v0.59.0 entries in the trakt and omdb locks; every other node is unchanged and the transitive psr set already locked (clock 1.0.0, container 2.0.2, event-dispatcher 1.0.0, log 3.0.2) satisfies v0.59.0's require, so the audit corpus stays 32 packages (5 require + 27 require-dev, zero advisories measured) and the SecurityAuditCheckTest floors are untouched. content-hash recomputed via Composer 2.10.1 `Locker::getContentHash` invoked as a library from a phar copy (never as a command), known-answer-validated against the pre-bump musicbrainz pair and the composer-produced post-bump trakt pair before use. Verification at this pin (local vendor stays the v0.54 generation — CI `composer install` is the authoritative 0.59-generation oracle): full suite OK (424 tests, 2171 assertions), `php scripts/security-audit-check.php` passes, phpstan level 9 clean; the four shared symbols this plugin consumes (`MediaItemAdded`, `LibraryScanCompleted`, `ConfigurableInterface`, `LifecycleInterface`) diff v0.54.0..v0.59.0 with only docblock-line churn (zero non-comment changed lines), so plugin touchpoints are unchanged as the finding predicted.

- [S-musicbrainz-02] src/HttpClient.php: venue-gate the async transport selection (phlix-musicbrainz-001) — restates the host EventLoopTls idiom in-plugin: https under the Workerman\Events\Swoole event loop now takes the bounded blocking cURL leg, and the cooperative wait is admitted only inside a coroutine on that loop (cleartext); stale class-absence docblock premise corrected; [phlix-musicbrainz-030] async post-buffer budget cap remains a recorded residual, untouched by this change. 521db49f38970de736d498988fd55561eb47ced6

- Cover-art trust set extended to archive.org, path-bound to the requested
  release (phlix-musicbrainz-002): the live CAA shape is a 307 from
  coverartarchive.org onto archive.org/download/mbid-<release-mbid>/…, and
  listing image/thumbnails values name archive.org items outright, so the
  CAA-only gate made fetch_album_art fail 100% on the live service.
  MusicBrainzApi::isSafeCoverArtUrl now takes the gated release MBID and
  admits archive.org (and subdomains) only when the path starts with
  `/download/mbid-<that-mbid>/` (case-insensitive); HttpClient admits
  archive.org only on the coarse `/download/mbid-*` shape. Foreign paths,
  other releases' items, lookalike hosts and evil.com-on-a-mbid-path all
  still refuse, undialed. Pinned by new archive.org legs in the image-trust
  suite, a golden 307 live-shape walk (and its refused variants) in the
  redirect-walk suite, and transport-gate tests in HttpClientTest.

- [S-musicbrainz-04] src/MusicBrainzApi.php: limiter permits are never held across pacing parks, and non-coroutine multi-second parks are refused instead of slept (phlix-musicbrainz-003) — requestWithLimiting() now parks (applyRateLimiting) BEFORE acquiring the SV-4.5 per-host permit, so a permit bounds only the live exchange; a serial non-coroutine caller under the production blocking sleeper can never legally park beyond one rateLimitDelay, so any longer wait (open backoff/Retry-After window) throws before the transport and before consuming a pacing reservation, collapsing through the M-MUSICBRAINZ-04 law (one warning, empty result) instead of freezing the worker for up to 60s; test-owned sleeper seams keep observing parks (M-MUSICBRAINZ-08 pins intact); pins: refusal/self-heal/seam-exemption legs + dual-venue coroutine probe that all MAX_CONCURRENT_PER_HOST limiter tokens stay free during a park; both new legs mutation-proven against the old shapes. 52b4c49ad0cb772f20eb67ff660cc4f9d3c8e8b2

### Fixed / Changed — enrichment leg economy (phlix-musicbrainz-014, phlix-musicbrainz-015)

- `MusicBrainzApi::getRelease()` default include vocabulary dropped: the
  shipped default used to be `['recordings', 'artist-rels', 'release-rels']`
  — a vocabulary the sole production caller
  (`MetadataEnricher::fetchAlbumData()`) never reads. Everything it extracts
  (title, date, country, barcode, label-info, artist-credit, media[].format,
  asin) lives in the BASE ws/2 release shape, while `inc=recordings` embeds
  the full tracklist — multi-megabyte bodies burning the JSON byte budget and
  churning the shared response memo. The default is now `[]` and an empty
  vocabulary ships no `inc` query key at all (the request URL carries no
  `recordings+artist-rels+release-rels`); explicit callers are unaffected
  (pins: `MusicBrainzApiTest::testGetReleaseDefaultShipsNoIncludeVocabulary`,
  `testGetReleaseExplicitIncStillShipsTheVocabulary`).
- Album-art presence no longer dials image bytes: new
  `MusicBrainzApi::hasCoverArt(string): bool` answers from the Cover Art
  Archive listing alone — any image row (front or Primary) means art. The
  enrichment leg (`MetadataEnricher::resolveAlbumAndArt()`) previously
  reached the same boolean through `getFrontCover()`, dialing a rendition
  through the paced 1 req/s limiter and buffering up to 10 MiB of bytes that
  were base64-encoded solely so a null/non-null test could survive —
  persistence stores a boolean marker either way. Listings ride the ETag
  memo and negative cache at the request layer. The MBID shape gate refuses
  before any dial (MBS-5 law); a failed fetch collapses to false and the
  monotone persist marker (`MusicBrainzPlugin::persist()`) keeps a
  previously-seen true. Pins: `MusicBrainzCoverArtTest::testHasCoverArt*` (5,
  dial-census exact), `MetadataEnricherAlbumArtTest` (5, rewritten to presence
  + zero-byte-dial counting).
- Internal type tightening following the presence law:
  `MetadataEnrichmentResult::$albumArtBase64` (`?string` blob) became
  `$hasAlbumArt` (`bool`); `toArray()['album_art']` is now the boolean
  presence marker (the stored shape is unchanged — persist always replaced
  the blob with the boolean before writing). `getFrontCover()`, `fetchImage()`
  and the cover memo keep their full blob contracts untouched for callers
  that genuinely want the rendition.

Gates: phpunit targeted (acceptance filter `AlbumArt|CoverArt`: 27T/64A OK;
touched/adjacent files: 155T/569A + 98T/260A + re-run 18T/46A, all OK),
phpstan level 9 `src` [OK] (repo neon; CI scope), phpcs PSR12 `src` clean
(CI shape) and clean on the rewritten test file.

### CARRIER (replay-era, appended 2026-12-04)

Canonical carrier: cc05a5c697ea4df1859abb1671bc9a4163be8c52 on GitHub
origin/master (6dcb12ad..cc05a5c fast-forward, ls-remote-verified).

- The FIRST carrier commit landed against a stale base: the seat read the
  shared local tree /home/sites/phlix/phlix-plugin-musicbrainz (master at
  27855184897641dbf7362d82c24e5ec411cfb048) as its origin and committed
  there in place (local commit cc7ade3ef3efd72550f664eb5df99521d8889368).
  That commit is NOT the program origin's history; it sits only in the
  shared local tree, which was left untouched afterwards (foreign state,
  never reset/rewritten).
- Orchestrator steer re-anchored the seat to git@github.com:detain/
  phlix-plugin-musicbrainz; cc7ade3 was cherry-picked CLEAN (auto-merge on
  src/MusicBrainzApi.php + tests/Unit/MusicBrainzApiTest.php, zero
  conflicts) onto 6dcb12ad; the result is the pushed cc05a5c.

Gates RE-RUN AT THE REPLAY TIP (supersede the pre-replay figures above):
phpunit --no-coverage --filter 'AlbumArt|CoverArt': OK 28T/78A (chain
mb-03 added one filter-matching test); adjacent API batch (10 files):
OK 121T/356A; Enricher/Plugin batch (18 files): OK 136T/413A; phpstan
level 9 src (repo neon): [OK] no errors; phpcs --standard=PSR12 on the
four changed src files: clean.

DEFECT DISCLOSURE (non-blocking, truth-first): cc05a5c's commit message
carries the replay note AFTER the 'Co-Authored-By:' trailer line, so the
trailer is not the final line as the step grammar requires. The commit was
already pushed when the placement was caught; pushed commits are immutable
(no amend/force per estate law), so this forward disclosure is the remedy.
Content is unaffected.

- Host-fence hardening (S-musicbrainz-11, phlix-musicbrainz-012/033/034): both host fences now demand a pinned https authority — no userinfo in any position, port 443 present-or-absent, and a canonically spelled host (charset [a-z0-9._-], alphanumeric edges, no empty labels) — BEFORE any trust-set suffix comparison. The law lives once on HttpClient (isPinnedHttpsAuthority / isCanonicalHostname / hostMatchesTrustedDomain); the transport's isAllowedTarget and the API layer's isSafeCoverArtUrl both compose it, so `evil.com\.coverartarchive.org` (backslash-authority suffix), `x@coverartarchive.org` (userinfo smuggle, previously refused only at the transport), and `musicbrainz.org:25`-style alternate-port dials now refuse identically at both gates, and a shared probe list pins the identical answers.

- refactor: collapsed the plugin's duplicated log-scrub fence into a single
  shared `Log::logSafe()` helper (src/Log.php) with one `VALUE_MAX_CHARS = 256`
  cap, replacing the private copies (and twin constants) in `MusicBrainzApi`
  and `MusicBrainzPlugin` (phlix-musicbrainz-032), and fenced the four
  formerly-raw exception-message log sites — the cover-art, image and API
  funnel catches plus the plugin's drainOne enrichment guard — so untrusted
  transport text can no longer forge log lines or bloat the sink
  (phlix-musicbrainz-031). Existing scrub-pin tests re-aimed at the helper
  without weakening, with added cap, single-definition and per-call-site
  conviction pins.

- Async callback containment + transport-error identity (S-musicbrainz-13, phlix-musicbrainz-051): both legs of the cooperative-wait exchange are now sealed at the completion seam. A throw from any conversion leg of the success callback (budget check, body read, response construction) no longer escapes into the Workerman dispatch context — the exchange completes exactly once on the shared transport-failure shape — and the error callback no longer drops its exception: it classifies and logs the cause identity (exception class + message, every untrusted fragment through the shared Log fence from S-musicbrainz-12, dial target included) on the transport's own diagnostic line, the piece the API layer's generic status===null reading can never carry. First-completion-wins is pinned in both directions (error-then-success and success-then-error dispatch orders), late arrivals on abandoned exchanges stay fully inert logging-leg included, the sink emit is best-effort behind its own guard, and production writes one scrubbed error_log line per event (tests inject the sink seam).

- The blocking HTTP transport now refuses a response that carries more than 64 distinct header names instead of storing them all: the previous unbounded header collection let a hostile endpoint grow a resident-process map without limit; the refusal surfaces in the same shape as any transport failure and no header set is ever silently truncated. [phlix-musicbrainz-035]
- Inbound JSON is parsed with an explicit 64-level nesting bound on both the MusicBrainz ws/2 and Cover Art Archive legs; deeply nested junk documents are now refused through the existing invalid-JSON paths instead of being parsed to json_decode's 512-level default. [phlix-musicbrainz-036]

- Docblock truth pair (no behavior change): the `getFrontCover` memo paragraph stated the cover-art retention law inverted — the code serves an oversized rendition and does NOT retain it (re-resolution happens when nothing was kept, not on the retained path), now worded to the served-not-retained law (M-MUSICBRAINZ-34). The `configure()` enabled-truth comment credited the settings object with a "(bool) cast" normalization — it uses the strict boolean PARSE (M-MUSICBRAINZ-37: bool, int 0/1 and the legacy 'true'/'false'/'1'/'0' strings take the value they spell, all else falls to the fail-closed default, a cast happens nowhere); the comment now cites the parse law correctly.

- Added: `MusicBrainzApi` gains an injectable monotonic-clock seam — an optional `?callable $clock` constructor parameter (6th, back-compat; null keeps the production `hrtime()`-milliseconds law exactly) — and a public `processStateSnapshot()` observation seam (following the `clearProcessState()` precedent) exposing copies of the process-wide pacing/memo state (reserved slot, backoff level/window, ETag/negative/cover/result memos, tracked byte sums, limiter free tokens) for embedder diagnostics and hermetic tests (phlix-musicbrainz-017/019). Negative-memo laws are now pinned with fake clocks: the one-hour TTL boundary (served strictly inside, re-dialed at and past expiry), the 512-entry FIFO eviction, and the memo-hit bypass that neither pays nor opens a pacing park nor feeds the backoff escalator.
- Changed: unit tests retire all 18 `ReflectionProperty` surgery sites on the API's private pacing/memo statics (census `grep -rn ReflectionProperty tests/Unit/ | grep -c MusicBrainzApi` is 0), replacing state inspection with the snapshot seam and time manipulation with clock advancement; the wall-clock ceiling flake (the coroutine-context rate-limit test's `assertLessThan(50, $elapsed)` timing tolerance) is replaced by deterministic reserve-before-park pins that also pin the `MIN_RATE_LIMIT_DELAY_MS` 1000 ms ToS floor (phlix-musicbrainz-018). `resultMemoRead`/`resultMemoStore` become instance methods so injected clocks take effect end-to-end. Production pacing, memo and refusal behavior is identical; zero wire changes.

- Fixed: `enrichItem()` no longer declines in silence — both null paths (the `isConfigured()` gate failing, and the host item repository being unwired) now log exactly one warning per latch period, re-armed by `configure()`, with the media-item id scrubbed through `Log::logSafe()` in the context (M-MUSICBRAINZ-40 discipline). This makes the README/plugin.json promise "the plugin declines to enqueue or enrich and logs one warning" literally true on the enrich leg: a reconfigure to a UA that fails the `://` gate, or a carried backlog drained while the plugin is not configured, now speaks once instead of consuming items into nothing (phlix-musicbrainz-010).
- Changed: `MusicBrainzSettings::isConfigured()` docblock corrected — the gate failing is NOT a silent no-op; the sentence now names all warn-once decline paths (enqueue leg, enrich unconfigured leg, unwired-repository leg) and the `configure()` re-arm, joined to the README/manifest warning law (phlix-musicbrainz-052). No README/plugin.json cell edits were needed — the code now honors the existing promise text as written.

- persist() lost-update guard (phlix-musicbrainz-038): the metadata row is re-read immediately before the single final write and merged section-scoped — the `musicbrainz` namespace stays ours (new result carry-forward-merged over the persisted section as seen in the freshest view), every other `metadata_json` key takes the fresh value — so a host-side scanner/ID3 update landing inside the multi-second enrich leg is no longer silently clobbered by the stale leg-start whole-map write; a row deleted mid-leg falls back to the leg-start map; the guard adds a read only, the leg still performs exactly one DB write

- fix: queue micro-bounds — the queue-full warn path now probes membership
  through a new O(1) `EnrichmentQueue::contains()` instead of `in_array()`
  over a full `pendingIds()` snapshot that copied and scanned the whole
  backlog (up to `maxSize` entries) per rejected event
  (phlix-musicbrainz-044), and `dequeueDue()` dispatches via an amortized
  head pointer (unset-and-advance, with a fresh-array reset when the last
  slot is consumed so the next cycle's keys repopulate from 0) instead of
  `array_shift()` reindexing the entire backlog per dispatch
  (phlix-musicbrainz-045). `pendingIds()` remains the deliberate O(n)
  snapshot for the configure() rebuild carry-over. FIFO, dedup and cap
  semantics are pinned unchanged, plus token-scanned source pins that
  convict a regression to either old shape.

- Flaky-test hardening (phlix-musicbrainz-050): HttpClientTest and MusicBrainzUserAgentTest no longer learn a test port by binding `:0`, closing the probe, and asking `php -S` to re-bind the same number — the close→re-bind handoff window is gone. The server child now binds `:0` itself (single, kernel-assigned bind) and the tests read the resulting port from its startup banner via a per-run temp stderr log, cleaned up on teardown.

- chore: drop the phantom `/phpstan.baseline.neon` export-ignore line from `.gitattributes` — the file never existed in this repo (no tracked blob, no baseline parameter in `phpstan.neon`), so the rule was inert and its archive-shipping intent was fiction (phlix-musicbrainz-040).

- Source/test prose currency batch (phlix-musicbrainz-053): comment-only rewording across src — de-doubled "proper" in the API header; removed the doubled "default" in the getArtist `inc` note; rewrote the circular observeRateSignals reset sentence; retired the `?? null ?` shorthand and the unresolvable "item-5c3" landmine reference (now cites the phlix-server BLOCKING_IO_EXCEPTIONS.md registry); single "allowlist" spelling census (src + tests); gave the two objectless "costs" phrasings their object; fixed the inverted "(when asked)" follow-hop parenthetical; disambiguated "curl transport" (protocol handler vs this class's leg); named the real referent in "lets the owner survive"; replaced the "self-harm" metaphors; corrected "user-visible" to "metadata" in the query-builder note; renamed the SPA-projection test to the allowlist spelling. (S-musicbrainz-34)

## 0.4.0 — bumped 2026-07-22 (`1367653`), tagged 2026-10-30 (`64e852c`)

### Fixed

- Review-campaign batch 2026-10-30 (`musicbrainz__docmaint`/`secaudit`/`srphp`):
  the phantom AcoustID claim is dropped from the composer metadata (`70ea815`);
  the enforced `://` user-agent gate is documented as the code actually applies
  it (`c48ae48`); the artist lookup `inc` vocabulary is corrected to plural
  `genres` (live-probed 400 vs 200) with all three lookup vocabularies pinned
  [M-MUSICBRAINZ-11] (`4e68ab5`); the API pacing delay is floored at the 1s
  MusicBrainz ToS law and the per-process pacing scope stated honestly
  [M-MUSICBRAINZ-10] (`a0a82be`); host metadata is parsed at the enrich
  boundary and the drain leg guarded (`ff8da1b`); partial enrichment merges
  over prior sections instead of replacing the whole `musicbrainz` namespace
  (`ff979c8`).
- Remote-data and transport hardening: all remote fields are parsed at the
  boundary with artist life-span mapped to dates and areas to their own keys
  (`972f2a0`); host-supplied values are confined to escaped Lucene phrases and
  ISRC is validated before bare field-term use (`62faeee`); cover images are
  fetched only over https from `*.coverartarchive.org` with curl pinned to
  HTTP(S) protocols (`11a5122`); the transport returns status + headers and
  honours 429/503 with exponential backoff, ETag conditional GET, 404 negative
  memo and cover memo on monotonic pacing (`c7cdc04`); the transport tests are
  hermetic — real blocking cURL against a local `php -S` fixture
  (etag/304/file-protocol legs), retiring the httpbin.org dependency
  (`d12f81b`).
- Minors batches W-min63…W-min69 (2026-10-30): full artist-credit lists are
  persisted with shape-honest docblocks (`2e830e5`); the manifest aliases
  mapping ships, the dead label path is fixed and dead const retired
  (`2ec2449`); `dispatch.yml` env hardening, `detain/phlix-shared` re-vendor
  to `^0.52.0`, committed lock truth and `export-ignore` `.gitattributes`
  (`294db51`); PHPStan level 9 is zero-suppression with honest `@since`,
  `ext-curl` declared and id-response boundary parsers (`9e1eb8c`); the
  user-agent is single-sourced, header values are scrubbed, the MBID gate
  applied, backlog carried across reconfigure and cover-art responses
  byte-budgeted [M-MUSICBRAINZ-29] (`83ac893`); `onDisable()` tears down the
  drain timer and the plugin settles on one enabled-truth [M-MUSICBRAINZ-25,
  M-MUSICBRAINZ-26] (`8815216`); the duration log key carries its unit and the
  clamp test earns teeth (`64e852c` — the commit the `v0.4.0` tag sits on).

### Changed

- Settings manifest gains per-field tier classifications and the declared
  version moves to 0.4.0 (`1367653`); the README is rewritten to match the
  plugin's real lifecycle and configuration surface (`112a091`).
- CI: code coverage is generated and uploaded to Codacy (`76ca70f`); a
  cross-repo checksum-update dispatch workflow is added (`7341b40`) and
  iterated to green (gh CLI invocation `873fb04`, token source settled through
  `550f6c5`/`88776fc`, payload JSON syntax corrected `5ffe5c0`); the lane
  migrates to `ubuntu-26.04` ahead of the `ubuntu-latest` rollover (`19ba45a`).
- Test-coverage campaign: uncovered methods and the `MetadataEnricher` album
  art fetch gain tests (`c26d661`, `b9a81b8`, `93d0bb8`, `75ff70c`), test
  files take PSR-12 formatting (`b1db8c3`), and GitHub Actions are pinned to
  full SHA refs (`0cee797`).
- Security/dependency posture: `squizlabs/php_codesniffer` bumps to 4.0.4 for
  CVE-2026-67434 (`64adf35`); `require-dev` dependencies join the composer
  audit (S246, `efc40cf`); the S440 audit-gate guard test is ported from the
  sample-theme family (`5332989`); dependency security updates (`de2746f`);
  caliber doc-refresh sync (`442db0f`).

## 0.3.0 — 2026-07-20 (untagged; bumped by `f47baa8`; shipped in tagged 0.4.0)

### Fixed

- Wave-1 plugin repair (`fc71084`): the plugin subscribes to the per-item
  `phlix.library.item.added` event instead of `LibraryScanCompleted`, whose
  aggregate-count shape carried no item IDs (the old handler raised a
  TypeError); enrichment results actually persist via the host
  `ItemRepository::update()` into `metadata_json.musicbrainz` (cover-art
  base64 reduced to a presence marker); enrichment is deferred and throttled —
  the handler only enqueues into the new `EnrichmentQueue`, which enforces the
  >=1s MusicBrainz 1 req/s spacing with a lazily-armed `Workerman\Timer`
  draining one item per interval; HTTP de-blocks to the cooperative
  workerman/http-client path in the worker (cURL stays the CLI/test fallback);
  `onEnable()` becomes a cheap wire step (resolve services, zero HTTP/DB),
  safe across all workers at boot; the dead `fetch_acoustid` no-op (setting +
  API method + result field) is dropped.
- The settings documentation stops advertising behaviour the code does not
  implement (`f47baa8`).

## 0.2.1 — 2026-07-13 (untagged; bumped by `720488e`)

### Fixed

- Manifest event aliases corrected to match `subscribedEvents()` (`720488e`);
  the Swoole coroutine-channel init in `MusicBrainzApi` is guarded so tests do
  not fatal outside a coroutine (`186037b`); the stale phpstan baseline is
  regenerated (its nullsafe-logger entries no longer exist) (`f06c791`); the
  deprecated `curl_close()` no-op is removed for PHP 8.5 (`a460e40`); the
  `isConfigured()` gate checks `://` instead of `@` — the default user-agent
  carries a URL but no `@` symbol (`e262372`).

### Changed

- SV-4.5: static per-host concurrency limiting in `MusicBrainzApi` via a
  Swoole Channel semaphore (`MAX_CONCURRENT_PER_HOST = 2`), falling back to
  per-instance rate limiting outside a coroutine context (`6bfc227`); composer
  lock churn (`74581e5`); `detain/phlix-shared` requirement moves to
  `^0.21.0` (`224094f`).

## 0.2.0 — 2026-07-10 (annotated tag `v0.2.0`, `ed37ee5`)

### Added

- `ConfigurableInterface` support with enriched per-setting help text (#3,
  `ed37ee5`).

### Fixed

- Manifest `type` corrected to `metadata-provider` — the previous invalid
  `metadata` failed the catalog install schema validation (`3ae0622`);
  `MusicBrainzApi::applyRateLimiting()` int cast with unit tests (`ec0975b`).

### Changed

- Static-analysis and CI posture from the 2026-07-10 audit: `phpstan.neon`
  with baseline and an updated CI workflow (#1, `a1f4666`); over-long lines
  wrapped to satisfy PSR-12 phpcs, making CI green (#2, `7526dba`); the
  `detain/phlix-shared` constraint set to `^0.17.0` (`3fcf5dd`).

## 0.1.0 — 2026-07-09 (lightweight tag `v0.1.0`, `dc5e736`)

### Added

- Initial release (P7-S2): MusicBrainz metadata enrichment for the music
  library. The plugin skeleton ships as `MusicBrainzPlugin` (lifecycle +
  settings), `MusicBrainzApi` (entity lookups and search), `MetadataEnricher`
  with `MetadataEnrichmentResult`, `MusicBrainzSettings`, and `HttpClient`
  behind `HttpClientInterface`; plus the `plugin.json` metadata-provider
  manifest, README, LICENSE, PHPUnit configuration, the CI test workflow and
  the first unit tests (`dc5e736`, 17 files / +1,749 lines).
