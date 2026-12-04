<?php

/**
 * Cover-art fetch shape tests (M-MUSICBRAINZ-29).
 *
 * resolveFrontCover() pre-fix always dialed the row's full-size `image`
 * blob even when the Cover Art Archive row carried a thumbnail — the plugin
 * keeps the body base64 in memory, and the fetched blob only ever feeds a
 * presence marker, so the largest rendition was the worst choice. It now
 * prefers thumbnails.large, then thumbnails.small, then the original, and
 * fetchImage() enforces a hard 10 MiB byte cap before encoding. Every
 * candidate URL — thumbnail rows included — is network-supplied input and
 * must still clear the https + coverartarchive.org-subdomain allowlist.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use PHPUnit\Framework\TestCase;
use Phlix\Plugin\MusicBrainz\HttpClientInterface;
use Phlix\Plugin\MusicBrainz\HttpResponse;
use Phlix\Plugin\MusicBrainz\MusicBrainzApi;

final class MusicBrainzCoverArtTest extends TestCase
{
    public const RELEASE_MBID = '8f8e2c56-7d6b-4f0e-9a5c-1e2d3c4b5a6f';
    public const HOST = 'https://coverartarchive.org/release/' . self::RELEASE_MBID;

    protected function setUp(): void
    {
        parent::setUp();
        MusicBrainzApi::clearProcessState();
    }

    /**
     * Transport that answers the CAA listing (exact URL) plus per-fragment
     * image bodies, and records every dialed URL for pinning.
     *
     * @param list<array<string, mixed>> $listing
     * @param array<string, string>      $bodies URL fragment => 200 body
     * @param bool                       $listingFails answer the listing with a transport failure
     */
    private function api(array $listing, array $bodies = [], bool $listingFails = false): object
    {
        $client = new class ($listing, $bodies, $listingFails) implements HttpClientInterface {
            /** @var list<string> */
            public array $dialed = [];

            /**
             * @param list<array<string, mixed>> $listing
             * @param array<string, string>      $bodies
             */
            public function __construct(
                private array $listing,
                private array $bodies,
                private bool $listingFails = false
            ) {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->dialed[] = $url;
                if ($url === MusicBrainzCoverArtTest::HOST) {
                    if ($this->listingFails) {
                        return HttpResponse::failure();
                    }
                    return HttpResponse::fromBody(json_encode(['images' => $this->listing], JSON_THROW_ON_ERROR));
                }

                foreach ($this->bodies as $fragment => $body) {
                    if (str_contains($url, $fragment)) {
                        return HttpResponse::fromBody($body);
                    }
                }

                return HttpResponse::failure();
            }
        };

        return (object) [
            'api' => new MusicBrainzApi($client, 'PhlixTest/1.0 (https://example.com/contact)', 0),
            'client' => $client,
        ];
    }

    public function testFrontCoverPrefersLargeThumbnail(): void
    {
        $harness = $this->api([[
            'front' => true,
            'image' => self::HOST . '/full.jpg',
            'thumbnails' => ['small' => self::HOST . '/thumb-250.jpg', 'large' => self::HOST . '/thumb-1200.jpg'],
        ]], ['/thumb-1200.jpg' => 'PNG']);

        $this->assertSame(base64_encode('PNG'), $harness->api->getFrontCover(self::RELEASE_MBID));
        $this->assertSame(
            [self::HOST, self::HOST . '/thumb-1200.jpg'],
            $harness->client->dialed,
            'the smallest sufficient rendition, not the full-size blob.'
        );
    }

    public function testFallsBackToSmallThumbnailWhenLargeAbsent(): void
    {
        $harness = $this->api([[
            'front' => true,
            'image' => self::HOST . '/full.jpg',
            'thumbnails' => ['small' => self::HOST . '/thumb-250.jpg'],
        ]], ['/thumb-250.jpg' => 'SMALL']);

        $this->assertSame(base64_encode('SMALL'), $harness->api->getFrontCover(self::RELEASE_MBID));
        $this->assertSame([self::HOST, self::HOST . '/thumb-250.jpg'], $harness->client->dialed);
    }

    public function testFallsBackToOriginalImageWhenNoThumbnails(): void
    {
        $harness = $this->api([[
            'front' => true,
            'image' => self::HOST . '/full.jpg',
        ]], ['/full.jpg' => 'FULL']);

        $this->assertSame(base64_encode('FULL'), $harness->api->getFrontCover(self::RELEASE_MBID));
        $this->assertSame([self::HOST, self::HOST . '/full.jpg'], $harness->client->dialed);
    }

    public function testOffAllowlistThumbnailIsRefused(): void
    {
        $harness = $this->api([[
            'front' => true,
            'image' => self::HOST . '/full.jpg',
            'thumbnails' => ['large' => 'https://evil.example/photon.jpg'],
        ]]);

        $this->assertNull(
            $harness->api->getFrontCover(self::RELEASE_MBID),
            'thumbnail URLs are network input: the allowlist gate is not bypassed.'
        );
        $this->assertSame([self::HOST], $harness->client->dialed, 'the hostile URL must never be dialed.');
    }

    public function testNonHttpsThumbnailIsRefused(): void
    {
        $harness = $this->api([[
            'front' => true,
            'image' => self::HOST . '/full.jpg',
            'thumbnails' => ['large' => 'http://covers.coverartarchive.org/plain.jpg'],
        ]]);

        $this->assertNull($harness->api->getFrontCover(self::RELEASE_MBID));
        $this->assertSame([self::HOST], $harness->client->dialed);
    }

    public function testOversizedBodyIsRefusedBeforeEncoding(): void
    {
        $payload = str_repeat('A', 10 * 1024 * 1024 + 1);
        $harness = $this->api([[
            'front' => true,
            'image' => self::HOST . '/giant.jpg',
        ]], ['/giant.jpg' => $payload]);

        $this->assertNull(
            $harness->api->getFrontCover(self::RELEASE_MBID),
            'a body past the 10 MiB cap must never reach base64_encode.'
        );
        $this->assertSame([self::HOST, self::HOST . '/giant.jpg'], $harness->client->dialed);
    }

    public function testBodyAtCapIsAccepted(): void
    {
        $payload = str_repeat('B', 10 * 1024 * 1024);
        $harness = $this->api([[
            'front' => true,
            'image' => self::HOST . '/exact.jpg',
        ]], ['/exact.jpg' => $payload]);

        $this->assertSame(base64_encode($payload), $harness->api->getFrontCover(self::RELEASE_MBID));
    }

    public function testEmptyImageListMeansNoArt(): void
    {
        $harness = $this->api([]);

        $this->assertNull($harness->api->getFrontCover(self::RELEASE_MBID));
        $this->assertSame([self::HOST], $harness->client->dialed);
    }

    /* ---------------------------------------------------------------------
     * hasCoverArt() — the presence leg (phlix-musicbrainz-015). The
     * enrichment path answers "is there art?" from the listing alone; every
     * test below pins ZERO image-byte dials. getFrontCover() keeps its full
     * blob contract above for callers that genuinely want the rendition.
     * ------------------------------------------------------------------ */

    public function testHasCoverArtAnswersFromListingWithoutByteDial(): void
    {
        $harness = $this->api([[
            'front' => true,
            'image' => self::HOST . '/full.jpg',
            'thumbnails' => ['small' => self::HOST . '/thumb-250.jpg', 'large' => self::HOST . '/thumb-1200.jpg'],
        ]], ['/thumb-1200.jpg' => 'PNG']);

        $this->assertTrue($harness->api->hasCoverArt(self::RELEASE_MBID));
        $this->assertSame(
            [self::HOST],
            $harness->client->dialed,
            'presence is answered from the listing — not a single image byte is requested.'
        );
    }

    public function testHasCoverArtPrimaryRowMeansArt(): void
    {
        $harness = $this->api([[
            'front' => false,
            'types' => ['Primary'],
            'image' => self::HOST . '/full.jpg',
        ]]);

        $this->assertTrue($harness->api->hasCoverArt(self::RELEASE_MBID));
        $this->assertSame([self::HOST], $harness->client->dialed);
    }

    public function testHasCoverArtEmptyListingMeansNoArt(): void
    {
        $harness = $this->api([]);

        $this->assertFalse($harness->api->hasCoverArt(self::RELEASE_MBID));
        $this->assertSame([self::HOST], $harness->client->dialed);
    }

    public function testHasCoverArtRefusesMalformedMbidWithoutAnyDial(): void
    {
        $harness = $this->api([['front' => true, 'image' => self::HOST . '/full.jpg']]);

        // MBS-5 shape gate at the entry: a format refusal is answered before
        // the network is touched (no junk key can churn anything).
        $this->assertFalse($harness->api->hasCoverArt('not-an-mbid'));
        $this->assertSame([], $harness->client->dialed);
    }

    public function testHasCoverArtListingFailureCollapsesToFalse(): void
    {
        // M-MUSICBRAINZ-04 indistinguishable-null shape: a failed fetch reads
        // as "no art seen". The persisted marker is monotone
        // (MusicBrainzPlugin::persist()), so a transient miss can never erase
        // a previously-seen true.
        $harness = $this->api([], [], true);

        $this->assertFalse($harness->api->hasCoverArt(self::RELEASE_MBID));
        $this->assertSame([self::HOST], $harness->client->dialed);
    }
}
