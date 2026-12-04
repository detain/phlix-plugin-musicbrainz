<?php

/**
 * Additional MetadataEnricher tests for album-art presence coverage.
 *
 * phlix-musicbrainz-015: the enrichment art leg used to dial a full
 * rendition (up to 10 MiB through the paced 1 req/s limiter, base64-buffered)
 * only so a null/non-null test could survive to persistence, which stores a
 * boolean marker either way. The answer now comes from the Cover Art Archive
 * LISTING — any row (front or Primary) means art — and the path must never
 * request image bytes at all. These tests count dialed URLs to pin exactly
 * that economy.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use PHPUnit\Framework\TestCase;
use Phlix\Plugin\MusicBrainz\MetadataEnricher;
use Phlix\Plugin\MusicBrainz\MusicBrainzApi;
use Phlix\Plugin\MusicBrainz\MusicBrainzSettings;
use Phlix\Plugin\MusicBrainz\HttpClientInterface;
use Phlix\Plugin\MusicBrainz\HttpResponse;

final class MetadataEnricherAlbumArtTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Drop the process-wide backoff/memo state so each test starts clean.
        \Phlix\Plugin\MusicBrainz\MusicBrainzApi::clearProcessState();
    }

    /**
     * Transport that answers by URL-substring pattern and records every
     * dialed URL — the dial census is the whole point.
     *
     * IMPORTANT: Patterns are matched in the order they appear in the array.
     * The "coverartarchive.org" list pattern must precede
     * "/release/release-mbid-xxx": the list URL
     * "https://coverartarchive.org/release/mbid-xxx" contains the release
     * lookup's path substring. Listing rows keep their image URLs so a byte
     * dial would be observable in $dialed if the presence path ever regressed
     * to fetching one.
     *
     * @param array<string, string|callable> $responses Map of URL-substring pattern => response
     */
    private function harness(array $responses): object
    {
        $client = new class ($responses) implements HttpClientInterface {
            /** @var array<string, string|callable> */
            private array $responses;

            /** @var list<string> */
            public array $dialed = [];

            public function __construct(array $responses)
            {
                // Iterate in insertion order — caller must keep the ordering
                // law from the class docblock (coverart list before narrower
                // path patterns).
                $this->responses = $responses;
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->dialed[] = $url;
                foreach ($this->responses as $pattern => $response) {
                    if (str_contains($url, $pattern)) {
                        $resolved = is_callable($response) ? $response($url, $query) : $response;

                        return HttpResponse::fromBody(is_string($resolved) ? $resolved : null);
                    }
                }
                return HttpResponse::failure();
            }
        };

        return (object) [
            'api' => new MusicBrainzApi($client, 'Test/1.0 (test@example.com)', 0),
            'client' => $client,
        ];
    }

    /**
     * The dial census (phlix-musicbrainz-015): across the coverart host,
     * exactly ONE dial — the listing — and it must not carry an image path.
     *
     * @param list<string> $dialed
     */
    private static function assertArtLegDialedTheListingOnly(array $dialed): void
    {
        $coverart = array_values(array_filter(
            $dialed,
            static fn (string $url): bool => str_contains($url, 'coverartarchive.org')
        ));

        self::assertCount(1, $coverart, 'the CAA listing is the entire art leg.');
        self::assertStringNotContainsString(
            '/image-',
            $coverart[0] ?? '',
            'image bytes must never be requested for a presence answer.'
        );
    }

    public function testEnrichWithFetchAlbumArtMarksPresenceFromFrontRow(): void
    {
        $h = $this->harness([
            'coverartarchive.org' => json_encode([
                'images' => [
                    [
                        'front' => true,
                        'image' => 'https://covers.coverartarchive.org/release/'
                            . '637d898a-5a4e-d071-2d33-dcf07483d91d/image-132',
                        'types' => ['Front'],
                    ],
                ],
            ]),
            '/recording' => json_encode([
                'recordings' => [
                    [
                        'id' => 'rec-mbid-123',
                        'title' => 'Album Art Track',
                        'length' => 180000,
                        'score' => 100,
                        'artist-credit' => [
                            [
                                'name' => 'Art Artist',
                                'artist' => ['id' => '492458af-780c-a968-ab5e-e418342dcfbd', 'name' => 'Art Artist'],
                            ],
                        ],
                        'releases' => [
                            ['id' => '637d898a-5a4e-d071-2d33-dcf07483d91d'],
                        ],
                    ],
                ],
            ]),
            '/release/637d898a-5a4e-d071-2d33-dcf07483d91d' => json_encode([
                'id' => '637d898a-5a4e-d071-2d33-dcf07483d91d',
                'title' => 'Album With Cover',
                'artist-credit' => [
                    [
                        'name' => 'Art Artist',
                        'artist' => ['id' => '492458af-780c-a968-ab5e-e418342dcfbd', 'name' => 'Art Artist'],
                    ],
                ],
            ]),
        ]);

        $settings = new MusicBrainzSettings(searchDepth: 'fast', fetchAlbumArt: true);
        $enricher = new MetadataEnricher($h->api, $settings);

        $result = $enricher->enrich('Album Art Track', 'Art Artist');

        $this->assertTrue($result->hasData());
        $this->assertTrue($result->hasAlbumArt);
        $this->assertTrue(
            $result->toArray()['album_art'],
            'what hands off to persistence is the boolean presence marker itself.'
        );
        self::assertArtLegDialedTheListingOnly($h->client->dialed);
    }

    public function testEnrichWithFetchAlbumArtMarksPresenceFromPrimaryRow(): void
    {
        // No front=true flag: a "Primary" type row still means art exists —
        // the listing row count is the answer, rendition rules are the blob
        // path's business.
        $h = $this->harness([
            'coverartarchive.org' => json_encode([
                'images' => [
                    [
                        'front' => false,
                        'types' => ['Primary'],
                        'image' => 'https://covers.coverartarchive.org/release/'
                            . 'f284f9c7-4d16-9bd4-5870-8b77c976643e/image-133',
                    ],
                ],
            ]),
            '/recording' => json_encode([
                'recordings' => [
                    [
                        'id' => 'rec-mbid-456',
                        'title' => 'Primary Cover Track',
                        'length' => 180000,
                        'score' => 100,
                        'artist-credit' => [
                            [
                                'name' => 'Primary Artist',
                                'artist' => ['id' => '2739ba9f-73e0-4598-6db1-0b6876bf4fab', 'name' => 'Primary Artist'],
                            ],
                        ],
                        'releases' => [
                            ['id' => 'f284f9c7-4d16-9bd4-5870-8b77c976643e'],
                        ],
                    ],
                ],
            ]),
            '/release/f284f9c7-4d16-9bd4-5870-8b77c976643e' => json_encode([
                'id' => 'f284f9c7-4d16-9bd4-5870-8b77c976643e',
                'title' => 'Album With Primary Cover',
                'artist-credit' => [
                    [
                        'name' => 'Primary Artist',
                        'artist' => ['id' => '2739ba9f-73e0-4598-6db1-0b6876bf4fab', 'name' => 'Primary Artist'],
                    ],
                ],
            ]),
        ]);

        $settings = new MusicBrainzSettings(searchDepth: 'normal', fetchAlbumArt: true);
        $enricher = new MetadataEnricher($h->api, $settings);

        $result = $enricher->enrich('Primary Cover Track', 'Primary Artist');

        $this->assertTrue($result->hasData());
        $this->assertTrue($result->hasAlbumArt);
        self::assertArtLegDialedTheListingOnly($h->client->dialed);
    }

    public function testEnrichWithAlbumArtFetchFailsGracefully(): void
    {
        // Cover art listing throws an exception - should still return data
        // without art (the failure collapse; the monotone persist marker
        // protects any previously-seen true).
        $h = $this->harness([
            '/recording' => json_encode([
                'recordings' => [
                    [
                        'id' => 'rec-mbid-789',
                        'title' => 'Track Without Art Due To Error',
                        'length' => 180000,
                        'score' => 100,
                        'artist-credit' => [
                            [
                                'name' => 'Error Artist',
                                'artist' => ['id' => '0620fc6d-76d9-9505-a1d6-908b47536ec2', 'name' => 'Error Artist'],
                            ],
                        ],
                        'releases' => [
                            ['id' => 'f31fb230-8844-d496-bca3-07e3f94bdcfb'],
                        ],
                    ],
                ],
            ]),
            '/release/f31fb230-8844-d496-bca3-07e3f94bdcfb' => json_encode([
                'id' => 'f31fb230-8844-d496-bca3-07e3f94bdcfb',
                'title' => 'Album Without Art',
                'artist-credit' => [
                    [
                        'name' => 'Error Artist',
                        'artist' => ['id' => '0620fc6d-76d9-9505-a1d6-908b47536ec2', 'name' => 'Error Artist'],
                    ],
                ],
            ]),
            // Cover art listing fetch throws
            'coverartarchive.org' => static fn (): ?string => throw new \RuntimeException('Network error'),
        ]);

        $settings = new MusicBrainzSettings(searchDepth: 'fast', fetchAlbumArt: true);
        $enricher = new MetadataEnricher($h->api, $settings);

        $result = $enricher->enrich('Track Without Art Due To Error', 'Error Artist');

        // Should still have data from recording/release, just no art
        $this->assertTrue($result->hasData());
        $this->assertFalse($result->hasAlbumArt);
        self::assertArtLegDialedTheListingOnly($h->client->dialed);
    }

    public function testEnrichWithAlbumArtNoImagesReturnsFalse(): void
    {
        // Cover art listing answers with an empty images array: no art, and
        // still zero image-byte dials (the answer cost exactly the listing).
        $h = $this->harness([
            'coverartarchive.org' => json_encode(['images' => []]),
            '/recording' => json_encode([
                'recordings' => [
                    [
                        'id' => 'rec-mbid-000',
                        'title' => 'Track With No Cover',
                        'length' => 180000,
                        'score' => 100,
                        'artist-credit' => [
                            [
                                'name' => 'No Cover Artist',
                                'artist' => ['id' => '2725fa1a-5abd-3dbe-818c-3c6f9d0fa388', 'name' => 'No Cover Artist'],
                            ],
                        ],
                        'releases' => [
                            ['id' => 'cedf7b93-debc-3649-cd56-f0edbededc0c'],
                        ],
                    ],
                ],
            ]),
            '/release/cedf7b93-debc-3649-cd56-f0edbededc0c' => json_encode([
                'id' => 'cedf7b93-debc-3649-cd56-f0edbededc0c',
                'title' => 'Album Without Cover',
            ]),
        ]);

        $settings = new MusicBrainzSettings(searchDepth: 'fast', fetchAlbumArt: true);
        $enricher = new MetadataEnricher($h->api, $settings);

        $result = $enricher->enrich('Track With No Cover', 'No Cover Artist');

        $this->assertTrue($result->hasData());
        $this->assertFalse($result->hasAlbumArt);
        self::assertArtLegDialedTheListingOnly($h->client->dialed);
    }

    public function testEnrichWithAlbumArtDisabledNeverDialsTheArchive(): void
    {
        // The fetchAlbumArt=false gate stays a ZERO-request leg: not even the
        // listing is dialed.
        $h = $this->harness([
            '/recording' => json_encode([
                'recordings' => [
                    [
                        'id' => 'rec-mbid-321',
                        'title' => 'Gate Off Track',
                        'length' => 180000,
                        'score' => 100,
                        'artist-credit' => [
                            [
                                'name' => 'Gate Artist',
                                'artist' => ['id' => 'b7a2b5c6-1f0e-4d3c-9a8b-7c6d5e4f3a2b', 'name' => 'Gate Artist'],
                            ],
                        ],
                        'releases' => [
                            ['id' => 'a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d'],
                        ],
                    ],
                ],
            ]),
            '/release/a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d' => json_encode([
                'id' => 'a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d',
                'title' => 'Gate Off Album',
            ]),
        ]);

        $settings = new MusicBrainzSettings(searchDepth: 'fast', fetchAlbumArt: false);
        $enricher = new MetadataEnricher($h->api, $settings);

        $result = $enricher->enrich('Gate Off Track', 'Gate Artist');

        $this->assertTrue($result->hasData());
        $this->assertFalse($result->hasAlbumArt);
        foreach ($h->client->dialed as $url) {
            $this->assertStringNotContainsString('coverartarchive.org', $url, 'art-off gate dials nothing.');
        }
    }
}
