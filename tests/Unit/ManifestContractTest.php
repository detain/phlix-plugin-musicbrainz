<?php

/**
 * Manifest-to-contract pins for the MusicBrainz plugin (S-mb-006).
 *
 * The example plugin's AGENTS prescription — "the manifest is load-bearing,
 * and it is cheap to prove it in CI" — lands here as this repo's first
 * ManifestContractTest counterpart (the drift line AGENTS.md §Known drift
 * recorded until this step): a class rename, a dropped interface, an
 * events-alias typo or a manifest `type` drift used to ship green, because
 * the README mirror test pins setting cells only, never the contract trio
 * the host PluginLoader consults.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use Phlix\Plugin\MusicBrainz\MusicBrainzPlugin;
use Phlix\Shared\Metadata\MetadataSourceInterface;
use Phlix\Shared\Plugin\ConfigurableInterface;
use Phlix\Shared\Plugin\EventNameMap;
use Phlix\Shared\Plugin\LifecycleInterface;
use Phlix\Shared\Plugin\ManifestType;
use PHPUnit\Framework\TestCase;

/**
 * Proves the shipped `plugin.json` and the entry class agree on every field
 * the host actually reads: `entry` names the class PluginLoader
 * instantiates, the three shared interfaces decide what the loader does
 * with that instance (lifecycle hooks, settings delivery through
 * `configure()`, registration into the metadata SourceRegistry), the
 * declared `events` aliases must equal what `subscribedEvents()` really
 * subscribes, `type` must be a real case of the shipped `ManifestType`
 * enum, and `name` must keep the `phlix-plugin-` prefix the installer and
 * catalog key off.
 */
final class ManifestContractTest extends TestCase
{
    private const MANIFEST_PATH = __DIR__ . '/../../plugin.json';

    /**
     * Decode the shipped manifest. Every test starts from this parse, so
     * an unreadable or malformed manifest fails loudly here instead of
     * degrading into confusing per-key misses downstream.
     *
     * @return array<string, mixed> The manifest as a keyed array.
     */
    private function manifest(): array
    {
        $raw = file_get_contents(self::MANIFEST_PATH);

        $this->assertIsString(
            $raw,
            'plugin.json must sit next to composer.json — the host installs through it',
        );

        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($decoded, 'plugin.json must decode to a JSON object');

        return $decoded;
    }

    public function testManifestEntryNamesTheLoadablePluginClass(): void
    {
        $entry = $this->manifest()['entry'] ?? null;

        $this->assertIsString($entry, 'plugin.json must carry a string "entry" FQCN');

        $this->assertTrue(
            class_exists($entry),
            "manifest entry '{$entry}' must resolve through the Composer autoloader",
        );

        $this->assertSame(
            MusicBrainzPlugin::class,
            $entry,
            'the manifest and the entry class must name each other',
        );
    }

    public function testManifestEntryImplementsTheShippedContracts(): void
    {
        $entry = $this->manifest()['entry'] ?? null;

        $this->assertIsString($entry);

        // The use-imports below resolve from detain/phlix-shared via the
        // autoloader — there are no local contract stubs on the classpath,
        // so conformance here is conformance to the real contracts.
        $contracts = [
            LifecycleInterface::class,
            ConfigurableInterface::class,
            MetadataSourceInterface::class,
        ];

        foreach ($contracts as $contract) {
            $this->assertTrue(
                is_subclass_of($entry, $contract),
                "the manifest entry must implement {$contract}; the host silently"
                    . ' skips what it does not find (no lifecycle hooks, no settings'
                    . ' delivery, no metadata-source registration into the'
                    . ' SourceRegistry — the instanceof gate in PluginLoader::wire())',
            );
        }
    }

    /**
     * The manifest's declared `events` aliases must equal the aliases the
     * entry class's `subscribedEvents()` keys canonicalize to through the
     * shipped `EventNameMap` — the manifest declares, the class subscribes,
     * and one-sided drift (an alias declared without a subscription, a
     * subscription the manifest never admits, or an FQCN the map has no
     * alias for) reddens here the way the host's fail-fast check would at
     * install.
     */
    public function testManifestEventsMatchTheEntryClassSubscriptions(): void
    {
        $manifest = $this->manifest();

        $entry = $manifest['entry'] ?? null;
        $this->assertIsString($entry);

        $declared = $manifest['events'] ?? null;
        $this->assertIsArray(
            $declared,
            'plugin.json must carry an "events" array — this plugin subscribes,',
        );

        $declaredAliases = [];
        foreach ($declared as $alias) {
            $this->assertIsString(
                $alias,
                'every declared "events" entry must be a string alias the host can'
                    . ' validate against Phlix\Shared\Plugin\EventNameMap',
            );
            $declaredAliases[] = $alias;
        }

        // Zero-argument construction is part of the entry contract: every
        // constructor parameter is optional, so the subscription set is
        // reachable without host context.
        $entryInstance = new $entry();
        $this->assertInstanceOf(
            LifecycleInterface::class,
            $entryInstance,
            'subscribedEvents() is a lifecycle-contract method — a manifest entry'
                . ' that does not implement LifecycleInterface has no subscriptions'
                . ' to compare the declared set against',
        );

        $subscribed = array_keys($entryInstance->subscribedEvents());

        // Canonicalize the subscription side before comparing: the keys
        // are event-class FQCNs, the manifest speaks aliases.
        $canonical = array_map([EventNameMap::class, 'toAlias'], $subscribed);

        $this->assertNotContains(
            null,
            $canonical,
            'every subscribedEvents() key must be a shared event class that'
                . ' Phlix\Shared\Plugin\EventNameMap can canonicalize to a'
                . ' manifest alias — an unknown or mistyped FQCN can never'
                . ' be honestly declared in plugin.json',
        );

        sort($declaredAliases);
        sort($canonical);

        $this->assertSame(
            $declaredAliases,
            $canonical,
            'the manifest "events" alias set must equal the subscribedEvents()'
                . ' key set once canonicalized through'
                . ' Phlix\Shared\Plugin\EventNameMap::toAlias()',
        );
    }

    /**
     * The manifest's `type` must be a real case of the shared
     * `ManifestType` enum and round-trip through `tryFrom` byte-for-byte —
     * the same vocabulary the bundled manifest schema mirrors, so
     * kebab-case drift (`metadata_provider`, `MetadataProvider`) fails here
     * the way host schema validation would fail it at install.
     */
    public function testManifestTypeRoundTripsThroughTheSharedManifestTypeEnum(): void
    {
        $type = $this->manifest()['type'] ?? null;

        $this->assertIsString($type, 'plugin.json must declare a string "type"');

        $case = ManifestType::tryFrom($type);

        $this->assertNotNull(
            $case,
            "the manifest type '{$type}' must be one of the shipped"
                . ' Phlix\Shared\Plugin\ManifestType cases',
        );

        $this->assertSame(
            $type,
            $case->value,
            "the resolved case '{$case->name}' must carry the manifest string"
                . ' verbatim, so kebab-case drift cannot slip between the'
                . ' manifest and the schema vocabulary',
        );

        $this->assertSame(
            'metadata-provider',
            $type,
            'this plugin IS a metadata-provider — the declared type is what'
                . ' the host pipeline categories key off',
        );
    }

    public function testManifestNameKeepsThePhlixPluginPrefix(): void
    {
        $name = $this->manifest()['name'] ?? null;

        $this->assertIsString($name, 'plugin.json must declare a string "name"');

        $this->assertTrue(
            str_starts_with($name, 'phlix-plugin-'),
            "plugin name '{$name}' must start with the 'phlix-plugin-' prefix"
                . ' the installer and catalog key off',
        );
    }

    /**
     * The metadata-source identity pin added with S-mb-006: the source
     * name is a persisted ordering key (priority lists, the
     * `plugin_enriched` ledger stamp), so it must be the lowercase slug
     * grammar the shared contract demands, and the live instance must
     * answer with the constant — never a drifting literal. The media-type
     * claim must stay non-empty and lowercase-slug too, or the host
     * registry indexes a source it can never consult.
     */
    public function testSourceIdentityIsTheCanonicalSlug(): void
    {
        $plugin = new MusicBrainzPlugin();

        $this->assertSame(
            'musicbrainz',
            MusicBrainzPlugin::SOURCE_NAME,
            'the canonical source name is a persisted ordering key — renaming'
                . ' it silently orphans every priority-map entry that names it',
        );

        $this->assertSame(
            MusicBrainzPlugin::SOURCE_NAME,
            $plugin->sourceName(),
            'the live identity must answer from the constant, not a copy',
        );

        $this->assertSame(
            1,
            preg_match('/^[a-z0-9][a-z0-9-]*$/', $plugin->sourceName()),
            'sourceName() must be a lowercase slug-style ASCII identifier per the shared contract',
        );

        $types = $plugin->supportedMediaTypes();
        $this->assertNotEmpty($types, 'a source with an empty media-type claim is never consulted');
        foreach ($types as $type) {
            $this->assertIsString($type);
            $this->assertSame(
                1,
                preg_match('/^[a-z][a-z0-9_]*$/', $type),
                "media type '{$type}' must be a lowercase host media_items.type slug",
            );
        }
    }
}
