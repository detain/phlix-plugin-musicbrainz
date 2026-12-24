<?php

/**
 * MetadataSourceInterface triad behavior tests (S-mb-006).
 *
 * The entry class now stands before the host PluginLoader's
 * `instanceof MetadataSourceInterface` gate (registration is pinned by
 * ManifestContractTest); these tests pin what the triad itself does on the
 * bench: the config gate declines WITHOUT HTTP, search rows carry a usable
 * id or drop, getDetails builds by omission, and getImages hands the host
 * only URLs that pass the cover-art trust gate — the same law the dial leg
 * obeys, restated for the emission surface (a poisoned listing can name no
 * foreign bytes, and must not name foreign display URLs either).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use PHPUnit\Framework\TestCase;
use Phlix\Plugin\MusicBrainz\HttpClientInterface;
use Phlix\Plugin\MusicBrainz\HttpResponse;
use Phlix\Plugin\MusicBrainz\MetadataEnricher;
use Phlix\Plugin\MusicBrainz\MusicBrainzApi;
use Phlix\Plugin\MusicBrainz\MusicBrainzPlugin;
use Phlix\Plugin\MusicBrainz\MusicBrainzSettings;
use Psr\Log\NullLogger;

final class MusicBrainzPluginMetadataSourceTest extends TestCase
{
    private const VALID_UA = 'PhlixTest/1.0 (https://example.com/contact)';

    private const RELEASE_MBID = 'f1409172-1d05-42d5-83ea-f703bb3beedb';

    protected function setUp(): void
    {
        parent::setUp();

        // Drop the process-wide backoff/memo state so each test starts clean.
        MusicBrainzApi::clearProcessState();
    }

    /**
     * @param array<string, string> $responses
     */
    private function countingClient(array $responses = []): HttpClientInterface
    {
        return new class ($responses) implements HttpClientInterface {
            public int $calls = 0;

            /** @param array<string, string> $responses */
            public function __construct(private array $responses)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->calls++;
                foreach ($this->responses as $pattern => $body) {
                    if (str_contains($url, $pattern)) {
                        return HttpResponse::fromBody($body);
                    }
                }
                return HttpResponse::failure();
            }
        };
    }

    /**
     * A configured plugin whose API legs run on the injected fake client
     * (pacing disabled: delay 0 is the explicit caller seam).
     */
    private function configuredPlugin(HttpClientInterface $client): MusicBrainzPlugin
    {
        $plugin = new MusicBrainzPlugin();
        $plugin->configure([
            'enabled' => true,
            'user_agent' => self::VALID_UA,
            'rate_limit_delay' => 1100,
        ]);

        $api = new MusicBrainzApi($client, self::VALID_UA, 0);
        $ref = new \ReflectionObject($plugin);
        $ref->getProperty('api')->setValue($plugin, $api);
        $ref->getProperty('enricher')->setValue(
            $plugin,
            new MetadataEnricher($api, $ref->getProperty('settings')->getValue($plugin), new NullLogger()),
        );

        return $plugin;
    }

    /**
     * An UNconfigured plugin (default settings: enabled=false, no
     * contact-URL UA) whose API legs are nonetheless wired to the
     * injected fake client. Without the wiring the plugin would hold the
     * production HttpClient and `calls === 0` would be true by
     * construction — a regressed config gate would dial the real network
     * and still pass the pin (S-mb-006 r1).
     */
    private function unconfiguredPlugin(HttpClientInterface $client): MusicBrainzPlugin
    {
        $plugin = new MusicBrainzPlugin();
        $ref = new \ReflectionObject($plugin);
        $ref->getProperty('api')->setValue($plugin, new MusicBrainzApi($client, self::VALID_UA, 0));

        return $plugin;
    }

    // --- config gate: decline without HTTP -----------------------------------

    public function testSearchDeclinesWithoutHttpWhenUnconfigured(): void
    {
        $client = $this->countingClient();
        $plugin = $this->unconfiguredPlugin($client);
        // Default settings: enabled=false — the triad must not dial.
        $this->assertSame([], $plugin->search('Daft Punk'));
        $this->assertSame([], $plugin->getDetails(self::RELEASE_MBID));
        $this->assertSame([], $plugin->getImages(self::RELEASE_MBID));
        $this->assertSame(0, $client->calls, 'an unconfigured source must answer [] without any HTTP');
    }

    public function testSearchIgnoresBlankQuery(): void
    {
        $client = $this->countingClient();
        $plugin = $this->configuredPlugin($client);

        $this->assertSame([], $plugin->search('   '));
        $this->assertSame(0, $client->calls, 'a blank query must not reach the API');
    }

    // --- search(): row shaping ------------------------------------------------

    public function testSearchShapesReleaseRowsWithIdTitleAndArtistCredit(): void
    {
        $body = (string) json_encode([
            'releases' => [
                [
                    'id' => self::RELEASE_MBID,
                    'title' => 'Discovery',
                    'artist-credit' => [
                        ['name' => 'Daft', 'joinphrase' => ' & ', 'artist' => []],
                        ['name' => 'Punk', 'joinphrase' => '', 'artist' => []],
                    ],
                ],
                ['title' => 'no id — must drop'],
                'not-an-array',
                ['id' => '', 'title' => 'empty id — must drop'],
                ['id' => 'other-1', 'title' => 42, 'artist-credit' => 'junk'],
            ],
        ]);
        $client = $this->countingClient(['/release' => $body]);
        $plugin = $this->configuredPlugin($client);

        $rows = $plugin->search(' discovery ');

        $this->assertCount(2, $rows, 'rows without a usable non-empty id must drop');
        $this->assertSame(self::RELEASE_MBID, $rows[0]['id']);
        $this->assertSame('Discovery', $rows[0]['title']);
        $this->assertSame('Daft, Punk', $rows[0]['overview'], 'artist credit flattens as the advisory overview');
        $this->assertSame('', $rows[1]['title'], 'a non-string title degrades to empty, never a cast of junk');
        $this->assertArrayNotHasKey('overview', $rows[1], 'a junk artist-credit leaves the key absent');
    }

    public function testSearchTrimsQueryAndPassesLimit(): void
    {
        $seen = null;
        $client = new class () implements HttpClientInterface {
            /** @var array<string, mixed>|null */
            public ?array $lastQuery = null;

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->lastQuery = $query;

                return HttpResponse::fromBody((string) json_encode(['releases' => []]));
            }
        };
        $plugin = $this->configuredPlugin($client);

        $this->assertSame([], $plugin->search('  Random Access  ', ['limit' => 5, 'year' => 2013]));

        $this->assertIsArray($client->lastQuery);
        $this->assertSame('Random Access', $client->lastQuery['query'], 'the query must reach the API trimmed');
        $this->assertSame(5, $client->lastQuery['limit'], 'the limit hint rides through');
        $this->assertArrayNotHasKey('year', $client->lastQuery, 'unknown option keys are ignored, never forwarded');
    }

    // --- getDetails(): built by omission ---------------------------------------

    public function testGetDetailsEmitsOnlyUsableKeys(): void
    {
        $body = (string) json_encode([
            'id' => self::RELEASE_MBID,
            'title' => 'Discovery',
            'date' => '2001-03-12',
            'barcode' => '07777-87341-2',
            'artist-credit' => [['name' => 'Daft Punk', 'artist' => []]],
            'status' => 'Official',
        ]);
        $client = $this->countingClient(['/release' => $body]);
        $plugin = $this->configuredPlugin($client);

        $details = $plugin->getDetails(self::RELEASE_MBID);

        $this->assertSame(self::RELEASE_MBID, $details['external_ids']['musicbrainz']);
        $this->assertSame('Discovery', $details['title']);
        $this->assertSame(2001, $details['year']);
        $this->assertSame('Daft Punk', $details['overview'], 'the artist credit rides the consumed canonical slot, like the search rows');
        $this->assertArrayNotHasKey('artist', $details, 'an inert key the host mapper never reads does not cross the boundary');
        $this->assertArrayNotHasKey('barcode', $details, 'barcode has no consumer on the canonical surface; the drain still persists it its own way');
        $this->assertArrayNotHasKey('status', $details, 'keys with no consumer on the canonical surface are not emitted');
    }

    public function testGetDetailsOmitsFragmentaryDateAndBlankFields(): void
    {
        $body = (string) json_encode([
            'id' => self::RELEASE_MBID,
            'title' => '   ',
            'date' => '2001-1',
            'barcode' => '',
            'artist-credit' => [],
        ]);
        $client = $this->countingClient(['/release' => $body]);
        $plugin = $this->configuredPlugin($client);

        $details = $plugin->getDetails(self::RELEASE_MBID);

        // '2001-1' is not a ws/2 date shape (the grammar is YYYY,
        // YYYY-MM or YYYY-MM-DD) — the regex refuses it rather than
        // coercing a fragment. '2001-13' WOULD yield 2001: the year leg
        // is complete there, and only the year is read.
        $this->assertArrayNotHasKey('year', $details);
        $this->assertArrayNotHasKey('title', $details, 'a blank title leaves the key absent, never present-but-empty');
        $this->assertArrayNotHasKey('barcode', $details);
        $this->assertArrayNotHasKey('overview', $details, 'a blank artist credit leaves the slot absent, never present-but-empty');
        $this->assertArrayNotHasKey('artist', $details);
        $this->assertSame(['musicbrainz' => self::RELEASE_MBID], $details['external_ids']);
    }

    public function testGetDetailsDegradesToEmptyOnFailedLookup(): void
    {
        $client = $this->countingClient(); // every pattern misses -> failure
        $plugin = $this->configuredPlugin($client);

        $this->assertSame([], $plugin->getDetails(self::RELEASE_MBID));
        $this->assertSame([], $plugin->getDetails('not-an-mbid'), 'the MBID gate refuses before the memo or network');
    }

    // --- getImages(): trust-gated emission -------------------------------------

    public function testGetImagesEmitsPosterGroupOrderedFrontFirst(): void
    {
        $body = (string) json_encode([
            'images' => [
                [
                    'image' => 'https://coverartarchive.org/release/' . self::RELEASE_MBID . '/image-500.jpg',
                    'thumbnails' => ['small' => 'https://coverartarchive.org/release/' . self::RELEASE_MBID . '/image-250.jpg'],
                    'types' => ['Back'],
                ],
                [
                    'image' => 'https://archive.org/download/mbid-' . self::RELEASE_MBID . '/mbid-' . self::RELEASE_MBID . '_500.jpg',
                    'front' => true,
                    'types' => ['Front'],
                ],
            ],
        ]);
        $client = $this->countingClient(['/release' => $body]);
        $plugin = $this->configuredPlugin($client);

        $images = $plugin->getImages(self::RELEASE_MBID);

        $this->assertArrayHasKey('poster', $images);
        $this->assertCount(2, $images['poster']);
        $this->assertSame(
            'https://archive.org/download/mbid-' . self::RELEASE_MBID . '/mbid-' . self::RELEASE_MBID . '_500.jpg',
            $images['poster'][0]['url'],
            'the front row leads the group',
        );
        $this->assertSame(
            'https://coverartarchive.org/release/' . self::RELEASE_MBID . '/image-250.jpg',
            $images['poster'][1]['url'],
            'the smallest sufficient rendition wins, like the dial leg',
        );
    }

    public function testGetImagesRefusesUntrustedAndUsablelessRows(): void
    {
        $body = (string) json_encode([
            'images' => [
                ['image' => 'http://coverartarchive.org/release/x.jpg'], // scheme downgrade
                ['image' => 'https://evil.example/cover.jpg'], // foreign host
                ['image' => 'https://evil.com\\.coverartarchive.org/x'], // authority terminator
                ['image' => 'https://user:pass@coverartarchive.org/release/x.jpg'], // userinfo smuggle
                ['image' => 'https://archive.org/download/mbid-deadbeef-0000-0000-0000-000000000000/other.jpg'], // foreign release
                ['image' => 'https://coverartarchive.org/release/' . self::RELEASE_MBID . '/ok.jpg'],
            ],
        ]);
        $client = $this->countingClient(['/release' => $body]);
        $plugin = $this->configuredPlugin($client);

        $images = $plugin->getImages(self::RELEASE_MBID);

        $this->assertSame(
            [['url' => 'https://coverartarchive.org/release/' . self::RELEASE_MBID . '/ok.jpg']],
            $images['poster'],
            'only a pinned-https URL inside the cover-art trust set for THIS release crosses the boundary',
        );
    }

    public function testGetImagesEmptyWhenNoArtOrBadId(): void
    {
        $client = $this->countingClient();
        $plugin = $this->configuredPlugin($client);

        $this->assertSame([], $plugin->getImages(self::RELEASE_MBID), 'a failed listing yields no group');
        $this->assertSame([], $plugin->getImages('junk'), 'the MBID gate refuses at the entry');
    }

    // --- contract identity -----------------------------------------------------

    public function testSourceNameIsTheStableMusicbrainzSlug(): void
    {
        $plugin = new MusicBrainzPlugin();

        $this->assertSame('musicbrainz', $plugin->sourceName());
        $this->assertSame(
            ['track', 'album', 'music', 'audio'],
            $plugin->supportedMediaTypes(),
            'the media-type claim equals the drain\'s MUSIC_TYPES vocabulary',
        );
    }

    public function testTriadRunsOnDefaultSettingsObjectWithoutCrashing(): void
    {
        // The settings intake law (parse, never cast) must hold on the triad
        // path too: an unconfigured plugin answers the empty shape, not an
        // exception, whatever the host passes.
        $plugin = new MusicBrainzPlugin(new MusicBrainzSettings());

        $this->assertSame([], $plugin->search('anything'));
        $this->assertSame([], $plugin->getDetails('anything'));
        $this->assertSame([], $plugin->getImages('anything'));
    }
}
