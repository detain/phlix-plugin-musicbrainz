<?php

/**
 * README settings table mirrors plugin.json verbatim.
 *
 * The admin UI renders the manifest `description` strings; the README table
 * is the human-facing copy of the same facts. They drifted independently
 * (the README gained a fallback-truth clause the manifest never carried, and
 * reworded the User-Agent policy in its own voice), so the two sources of
 * truth disagreed about actual behavior. The mirror law: every README
 * Description cell must be byte-identical to the manifest description, and
 * the manifest itself must state the fallback behavior the settings layer
 * implements. This test is the tripwire against re-drift.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use PHPUnit\Framework\TestCase;
use Phlix\Plugin\MusicBrainz\MusicBrainzSettings;

final class PluginManifestReadmeMirrorTest extends TestCase
{
    private const MANIFEST = __DIR__ . '/../../plugin.json';
    private const README = __DIR__ . '/../../README.md';

    /**
     * @return array<string, array<string, mixed>>
     */
    private function manifestSettings(): array
    {
        $decoded = json_decode((string)file_get_contents(self::MANIFEST), true);
        $this->assertIsArray($decoded);
        $settings = $decoded['settings'] ?? null;
        $this->assertIsArray($settings);

        return $settings;
    }

    /**
     * Parse the README "## Settings" markdown table into key => description.
     *
     * @return array<string, string>
     */
    private function readmeDescriptions(): array
    {
        $readme = (string)file_get_contents(self::README);
        $rows = [];

        foreach (preg_split('/\R/', $readme) ?: [] as $line) {
            if (!preg_match('/^\|\s*`([a-z_]+)`\s*\|/', $line, $m)) {
                continue;
            }

            $cells = array_map(
                static fn (string $cell): string => trim($cell),
                explode('|', trim($line, '|'))
            );
            $this->assertCount(4, $cells, "Settings row for {$m[1]} must have 4 columns.");
            $rows[$m[1]] = $cells[3];
        }

        return $rows;
    }

    public function testEveryManifestSettingHasAReadmeRow(): void
    {
        $rows = $this->readmeDescriptions();

        foreach (array_keys($this->manifestSettings()) as $key) {
            $this->assertArrayHasKey((string)$key, $rows, "README settings table is missing row `{$key}`.");
        }
    }

    public function testReadmeDescriptionCellsMatchManifestVerbatim(): void
    {
        $rows = $this->readmeDescriptions();

        foreach ($this->manifestSettings() as $key => $definition) {
            $this->assertIsArray($definition);
            $description = $definition['description'] ?? null;
            $this->assertIsString($description);

            $this->assertSame(
                $description,
                $rows[(string)$key] ?? null,
                "README description for `{$key}` must be byte-identical to plugin.json."
            );
        }
    }

    public function testRateLimitRowDisclosesFallbackBehavior(): void
    {
        $description = (string)($this->manifestSettings()['rate_limit_delay']['description'] ?? '');

        $this->assertStringContainsString(
            'fall back to the 1100 ms default',
            $description,
            'The manifest must state the non-integer/<=0 fallback the settings layer actually performs.'
        );
    }

    /**
     * M-MUSICBRAINZ-39 manifest truth: the admin-UI copy must state the
     * bounds the settings layer enforces — floor AND ceiling — and it must
     * state the SAME numbers the code parses to. A hand-edited digit in
     * either surface re-drifts the mirror silently otherwise.
     */
    public function testRateLimitRowDisclosesBothBoundsAndMatchesTheCodeConstants(): void
    {
        $description = (string)($this->manifestSettings()['rate_limit_delay']['description'] ?? '');

        $this->assertStringContainsString(
            'raised to the ' . MusicBrainzSettings::MIN_RATE_LIMIT_DELAY_MS . ' ms ToS floor',
            $description,
            'The manifest must state the floor from the same constant the parse uses.'
        );
        $this->assertStringContainsString(
            'capped at the ' . MusicBrainzSettings::MAX_RATE_LIMIT_DELAY_MS . ' ms ceiling',
            $description,
            'The manifest must state the ceiling from the same constant the parse uses.'
        );
    }

    public function testUserAgentLinkIsRenderedBelowTheTable(): void
    {
        $readme = (string)file_get_contents(self::README);
        $link = (string)($this->manifestSettings()['user_agent']['link'] ?? '');
        $linkText = (string)($this->manifestSettings()['user_agent']['link_text'] ?? '');
        $this->assertNotSame('', $link);

        $this->assertStringContainsString(
            '[' . $linkText . '](' . $link . ')',
            $readme,
            'The manifest link fields must stay rendered in the README (below the table).'
        );
    }

    /**
     * musicbrainz-023 UA-parity arm: the User-Agent default's version
     * literal lives on three surfaces — the plugin.json `user_agent`
     * default, the MusicBrainzSettings::DEFAULT_USER_AGENT constant and the
     * README settings-table Default cell — and a version bump must move all
     * three together. The Description-cell mirror never looked at the
     * Default column, so the README cell could silently stale out. Compare
     * the literal across all three surfaces: a mutation on any one of them
     * reddens this arm.
     */
    public function testUserAgentDefaultIsIdenticalAcrossAllThreeSurfaces(): void
    {
        $manifestDefault = $this->manifestSettings()['user_agent']['default'] ?? null;
        $this->assertIsString($manifestDefault);

        $this->assertSame(
            MusicBrainzSettings::DEFAULT_USER_AGENT,
            $manifestDefault,
            'The plugin.json user_agent default must equal the single-source constant.'
        );

        $rows = $this->readmeDefaultCells();
        $this->assertArrayHasKey('user_agent', $rows, 'README settings table must carry a user_agent row.');

        $readmeDefault = $rows['user_agent'];
        $this->assertSame(
            '`' . MusicBrainzSettings::DEFAULT_USER_AGENT . '`',
            $readmeDefault,
            'The README user_agent Default cell must show the full constant verbatim in backticks — '
            . 'no ellipsis truncation (the literal is load-bearing for the :// gate and version parity).'
        );
    }

    /**
     * Parse the README "## Settings" markdown table into key => Default cell
     * (column 3, backticks included, untrimmed of nothing else).
     *
     * @return array<string, string>
     */
    private function readmeDefaultCells(): array
    {
        $readme = (string)file_get_contents(self::README);
        $rows = [];

        foreach (preg_split('/\R/', $readme) ?: [] as $line) {
            if (!preg_match('/^\|\s*`([a-z_]+)`\s*\|/', $line, $m)) {
                continue;
            }

            $cells = array_map(
                static fn (string $cell): string => trim($cell),
                explode('|', trim($line, '|'))
            );
            $this->assertCount(4, $cells, "Settings row for {$m[1]} must have 4 columns.");
            $rows[$m[1]] = $cells[2];
        }

        return $rows;
    }
}
