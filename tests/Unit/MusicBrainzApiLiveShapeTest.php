<?php

/**
 * Live ws/2 shape goldens: sanitized real-API captures pinned against the parsers.
 *
 * The goldens under tests/Fixture/live/ are sanitized captures of the four
 * endpoints this plugin consumes (/recording search, /release lookup,
 * /artist lookup, Cover Art Archive listing). Provenance, per golden: the
 * three ws/2 entity captures are anchored to the 2026-11-20 capture recorded
 * in recording.json's own `created` field; the cover-art listing was
 * re-anchored 2026-12-23 against the live ws/2 CAA shape (phlix-musicbrainz-002
 * spelling: image and thumbnail values are ABSOLUTE archive.org URLs bound to
 * the release's own /download/mbid-<release>/ item, numeric image ids, `edit`
 * keys, and a thumbnails roster that is not uniform across rows). MBIDs and
 * every name in them are sanitized; the wire SHAPE is verbatim. They exist because the two
 * ugliest incidents in this plugin's history — the label that silently lived
 * in a nested `label-info[].label.name` (the parser had been reading a flat
 * key that the live API never emits) and the dead `media_format` field (live
 * media rows carry `media[].format`, not `media-format`) — were invisible to
 * hand-shaped fixtures: synthetic rows reproduced the parsers' assumptions
 * instead of the wire's. Every leg here flows through the real decode path
 * (searchRows/list parsing via decodeRows, the release leg through
 * fetchAlbumData, credit lists through artistCredits) and fossilizes the
 * persisted flat record shapes end to end.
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
use Phlix\Plugin\MusicBrainz\MusicBrainzSettings;

final class MusicBrainzApiLiveShapeTest extends TestCase
{
    private const RECORDING_MBID = '8f8c3b2a-1d4e-4f5a-9b6c-7d8e9f0a1b2c';
    private const RELEASE_MBID = 'b312f914-3d4c-4b9f-9a9d-3a1d9f68a4b1';
    // Public: the anonymous stub transports below cannot read a private
    // constant of the enclosing class (same reason MusicBrainzCoverArtTest
    // keeps its HOST public).
    public const COVER_LISTING = 'https://coverartarchive.org/release/' . self::RELEASE_MBID;
    /** Live CAA item directory the golden's absolute URLs bind to (phlix-musicbrainz-002). */
    private const ARCHIVE_ITEM = 'https://archive.org/download/mbid-' . self::RELEASE_MBID . '/';
    private const ARTIST_MBID = 'f27ec819-2610-4f3e-8d96-7c644dc40c1f';
    private const GUEST_MBID = '6c80d9c9-3c1f-4b1c-9b1a-2e3d4c5b6a79';

    protected function setUp(): void
    {
        parent::setUp();
        MusicBrainzApi::clearProcessState();
    }

    private function fixture(string $name): string
    {
        $path = __DIR__ . '/../Fixture/live/' . $name . '.json';
        $body = file_get_contents($path);
        $this->assertIsString($body, "Live golden {$name} must be readable.");

        return $body;
    }

    /**
     * Route order matters: the Cover Art Archive URL shares the /release/
     * fragment with the MusicBrainz release lookup, so its host-specific
     * fragment must be registered first.
     */
    private function enricher(): MetadataEnricher
    {
        $responses = [
            'coverartarchive.org/release' => $this->fixture('coverart'),
            '/recording' => $this->fixture('recording'),
            '/release/' . self::RELEASE_MBID => $this->fixture('release'),
            '/artist/' . self::ARTIST_MBID => $this->fixture('artist'),
        ];

        $client = new class ($responses) implements HttpClientInterface {
            /** @param array<string, string> $responses */
            public function __construct(private array $responses)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                foreach ($this->responses as $pattern => $body) {
                    if (str_contains($url, $pattern)) {
                        return HttpResponse::fromBody($body);
                    }
                }

                return HttpResponse::failure();
            }
        };

        return new MetadataEnricher(
            new MusicBrainzApi($client, 'PhlixTest/1.0 (https://example.com/contact)', 0),
            new MusicBrainzSettings(),
        );
    }

    public function testLiveRecordingCaptureDecodesOneFlatTrackRecord(): void
    {
        $track = $this->enricher()->enrich('Northbound Ferry', 'Harbor Lights')->trackData;

        $this->assertSame(self::RECORDING_MBID, $track['mbid'], 'Canonical capture MBIDs pass the shape gate.');
        $this->assertSame('Northbound Ferry', $track['title']);
        $this->assertSame(246373, $track['duration_ms'], 'Live `length` is milliseconds and stays milliseconds.');
        $this->assertSame(
            'USLG12345678',
            $track['isrc'],
            'isrc carries the FIRST live isrcs[] row.'
        );
        $this->assertNull(
            $track['position'],
            'Fossil: /recording SEARCH rows carry no position — the key exists, null.'
        );
        $this->assertNull($track['number']);
        $this->assertSame(self::ARTIST_MBID, $track['artist_mbid']);
        $this->assertSame('Harbor Lights', $track['artist_name']);
    }

    public function testLiveRecordingCaptureFossilizesOrderedArtistCredits(): void
    {
        $track = $this->enricher()->enrich('Northbound Ferry', 'Harbor Lights')->trackData;

        $this->assertSame(
            [
                ['name' => 'Harbor Lights', 'mbid' => self::ARTIST_MBID, 'joinphrase' => ' feat. '],
                ['name' => 'Marlow Jane', 'mbid' => self::GUEST_MBID, 'joinphrase' => null],
            ],
            $track['artist_credits'],
            'Full ordered credit list (featured artists and joinphrases), not just row zero.'
        );
        $this->assertSame('Harbor Lights feat. Marlow Jane', $track['artist_credit_display']);
    }

    public function testLiveReleaseCaptureDecodesNestedLabelInfoAndMediaRows(): void
    {
        $releaseBody = $this->fixture('release');
        $this->assertStringNotContainsString(
            '"media-format"',
            $releaseBody,
            'Tripwire: the golden models the live shape, which never carries the flat legacy key '
                . '(the parser keeps a separate hand-pinned fallback arm for that legacy shape — '
                . 'MediaFormatTest legacy-fixture coverage; retention rationale in the lane register).'
        );
        $decoded = json_decode($releaseBody, true);
        $this->assertIsArray($decoded);
        $this->assertArrayNotHasKey(
            'name',
            $decoded['label-info'][0],
            'Tripwire: live label-info rows nest the name under .label, never flat on the row.'
        );

        $album = $this->enricher()->enrich('Northbound Ferry', 'Harbor Lights')->albumData;

        $this->assertSame(self::RELEASE_MBID, $album['mbid']);
        $this->assertSame('Slack Water', $album['title']);
        $this->assertSame('2019-04-12', $album['date']);
        $this->assertSame('US', $album['country']);
        $this->assertSame('0123456789012', $album['barcode']);
        $this->assertSame('B01MTG72QQ', $album['asin']);
        $this->assertSame(
            'Slackwater Records',
            $album['label'],
            'Nested label-info[].label.name is the live primary source.'
        );
        $this->assertSame('SLACK-013', $album['catalog_number']);
        $this->assertSame(
            'CD',
            $album['media_format'],
            'First non-empty media[].format wins; the format-less second row must not shadow it.'
        );
        $this->assertSame('Harbor Lights feat. Marlow Jane', $album['artist_credit_display']);
    }

    public function testLiveArtistCaptureDecodesProfileAndVocabularyLists(): void
    {
        $artist = $this->enricher()->enrich('Northbound Ferry', 'Harbor Lights')->artistData;

        $this->assertSame(self::ARTIST_MBID, $artist['mbid']);
        $this->assertSame('Harbor Lights', $artist['name']);
        $this->assertSame('Harbor Lights', $artist['sort_name']);
        $this->assertSame('Group', $artist['type']);
        $this->assertSame('US', $artist['country']);
        $this->assertSame('2014-02-14', $artist['begin_date'], 'Dates come from life-span.begin, not the begin-area.');
        $this->assertNull($artist['end_date']);
        $this->assertFalse($artist['ended']);
        $this->assertSame('Portland', $artist['begin_area']);
        $this->assertNull($artist['end_area']);
        $this->assertSame(['The Harbor Lights'], $artist['aliases']);
        $this->assertSame(['indie folk', 'chamber pop'], $artist['tags']);
        $this->assertSame(['indie folk'], $artist['genres']);
    }

    public function testLiveCoverArtCaptureYieldsBooleanPresenceMarkerAndExactStoredShape(): void
    {
        $result = $this->enricher()->enrich('Northbound Ferry', 'Harbor Lights');

        $this->assertTrue($result->hasAlbumArt, 'A non-empty live images[] listing marks presence.');
        $stored = $result->toArray();
        $this->assertSame(
            ['artist', 'album', 'tracks', 'album_art'],
            array_keys($stored),
            'The persisted musicbrainz object is exactly these four sections (see README "Stored Metadata").'
        );
        $this->assertTrue($stored['album_art'], 'album_art is a boolean marker; no image bytes are stored.');
        $this->assertNotEmpty($stored['tracks'], 'tracks holds the single flat recording record, not a list.');
        $this->assertArrayNotHasKey(
            0,
            $stored['tracks'],
            'Fossil: the legacy plural key must never become a numeric list.'
        );
    }

    /* ---------------------------------------------------------------------
     * Cover-art selection over the live golden (phlix-musicbrainz-020).
     * The listing used to carry relative `attachment/…` values the trust
     * gate could never dial, and resolveFrontCover's Primary arm plus
     * coverArtSource's thumbnail→image fallback were pinned only by
     * hand-made rows elsewhere — so a live-shape drift (thumbnails
     * roster, front flags, URL spelling) kept these goldens green while
     * real cover resolution broke. Every test below flows through the
     * real getFrontCover() path over a stub transport that records the
     * dial order.
     * ------------------------------------------------------------------ */

    /**
     * Stub transport for the cover-art leg: answers the CAA listing with
     * $listingBody and every other dial (an image rendition) with a body
     * naming the file it was served for, so the returned base64 identifies
     * the exact URL that won. The listing URL shares the /release/ fragment
     * with the release lookup, so it is matched exactly, not by pattern.
     */
    private function coverArtApi(string $listingBody): object
    {
        $client = new class ($listingBody) implements HttpClientInterface {
            /** @var list<string> */
            public array $dialed = [];

            public function __construct(private string $listingBody)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->dialed[] = $url;
                if ($url === MusicBrainzApiLiveShapeTest::COVER_LISTING) {
                    return HttpResponse::fromBody($this->listingBody);
                }

                return HttpResponse::fromBody('IMG ' . basename($url));
            }
        };

        return (object) [
            'api' => new MusicBrainzApi($client, 'PhlixTest/1.0 (https://example.com/contact)', 0),
            'client' => $client,
        ];
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function coverArtRows(): array
    {
        $decoded = json_decode($this->fixture('coverart'), true);
        $this->assertIsArray($decoded);
        $this->assertIsArray($decoded['images'] ?? null);

        return $decoded['images'];
    }

    public function testLiveCoverArtGoldenCarriesAbsoluteTrustSetUrlsAndBothArms(): void
    {
        $rows = $this->coverArtRows();

        $frontArms = array_values(array_filter(
            $rows,
            static fn (array $row): bool => ($row['front'] ?? false) === true
        ));
        $primaryArms = array_values(array_filter(
            $rows,
            static fn (array $row): bool => in_array('Primary', $row['types'] ?? [], true)
        ));
        $this->assertNotEmpty($frontArms, 'Golden must carry a front:true arm.');
        $this->assertNotEmpty($primaryArms, 'Golden must carry a Primary-type arm.');

        // The falsifiable core: the live ws/2 shape names ABSOLUTE
        // archive.org URLs path-bound to the requested release's own item
        // directory — a relative "attachment/…" value (the pre-020 golden)
        // could never clear isSafeCoverArtUrl(), so the golden was
        // unfalsifiable for the fetch leg.
        foreach ($rows as $row) {
            $urls = array_merge(
                [(string) ($row['image'] ?? '')],
                array_map('strval', array_values($row['thumbnails'] ?? []))
            );
            foreach ($urls as $url) {
                $this->assertStringStartsWith(
                    self::ARCHIVE_ITEM,
                    $url,
                    'Live CAA rows name absolute archive.org URLs bound to the release item (phlix-musicbrainz-002 spelling).'
                );
            }
        }

        // The thumbnails roster is NOT uniform across rows: the Primary arm
        // carries only 250/500 keys — no large/small — which is exactly
        // what makes coverArtSource's image fallback reachable over the
        // live shape rather than only over hand-made rows.
        $this->assertIsArray($primaryArms[0]['thumbnails'] ?? null);
        $this->assertArrayNotHasKey('large', $primaryArms[0]['thumbnails']);
        $this->assertArrayNotHasKey('small', $primaryArms[0]['thumbnails']);
    }

    public function testLiveFrontCoverSelectionDialsGoldenLargeThumbnailEndToEnd(): void
    {
        $rows = $this->coverArtRows();
        $front = $rows[0];
        $this->assertTrue($front['front'] ?? false, 'Golden row zero is the front arm.');

        $harness = $this->coverArtApi($this->fixture('coverart'));
        $art = $harness->api->getFrontCover(self::RELEASE_MBID);

        $large = (string) $front['thumbnails']['large'];
        $this->assertStringEndsWith('-500.jpg', $large, 'The live large rendition is the 500px one.');
        $this->assertSame(
            base64_encode('IMG ' . basename($large)),
            $art,
            'resolveFrontCover→coverArtSource picked thumbnails.large (the 500px rendition) over the raw 250/1200 keys, the small alias and the full-size original.'
        );
        $this->assertSame(
            [self::COVER_LISTING, $large],
            $harness->client->dialed,
            'Listing, then exactly one image leg — the selected rendition.'
        );
    }

    public function testLivePrimaryArmFallsBackToFullSizeImageWhenNoNamedThumbnail(): void
    {
        $rows = $this->coverArtRows();
        // Drop the front row: the second resolveFrontCover arm must select
        // the Primary-type row, and that row's thumbnails carry no
        // large/small keys, so coverArtSource must fall through to the
        // full-size original — the thumbnail→image fallback end to end.
        $rowsWithoutFront = array_values(array_filter(
            $rows,
            static fn (array $row): bool => ($row['front'] ?? false) !== true
        ));
        $primary = $rowsWithoutFront[0];
        $this->assertContains('Primary', $primary['types']);

        $harness = $this->coverArtApi((string) json_encode([
            'images' => $rowsWithoutFront,
            'release' => self::RELEASE_MBID,
        ]));
        $art = $harness->api->getFrontCover(self::RELEASE_MBID);

        $image = (string) $primary['image'];
        $this->assertSame(
            [self::COVER_LISTING, $image],
            $harness->client->dialed,
            'Primary arm selected; no large/small thumbnail on the row, so the original image URL is dialed.'
        );
        $this->assertSame(base64_encode('IMG ' . basename($image)), $art);
    }

    public function testLiveFirstImageFallbackDialsBackRowLargeThumbnail(): void
    {
        $rows = $this->coverArtRows();
        // No front flag and no Primary type anywhere: the third arm takes
        // row zero unconditionally, and coverArtSource picks its large
        // rendition from the live roster.
        $rowsWithoutArmedFront = array_values(array_filter(
            $rows,
            static fn (array $row): bool => ($row['front'] ?? false) !== true
                && !in_array('Primary', $row['types'] ?? [], true)
        ));
        $this->assertCount(1, $rowsWithoutArmedFront, 'Only the back row survives the filter.');

        $harness = $this->coverArtApi((string) json_encode([
            'images' => $rowsWithoutArmedFront,
            'release' => self::RELEASE_MBID,
        ]));
        $art = $harness->api->getFrontCover(self::RELEASE_MBID);

        $large = (string) $rowsWithoutArmedFront[0]['thumbnails']['large'];
        $this->assertSame([self::COVER_LISTING, $large], $harness->client->dialed);
        $this->assertSame(base64_encode('IMG ' . basename($large)), $art);
    }
}
