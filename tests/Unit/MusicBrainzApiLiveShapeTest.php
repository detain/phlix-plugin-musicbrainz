<?php

/**
 * Live ws/2 shape goldens: sanitized real-API captures pinned against the parsers.
 *
 * The goldens under tests/Fixture/live/ are sanitized captures of the four
 * endpoints this plugin consumes (/recording search, /release lookup,
 * /artist lookup, Cover Art Archive listing). They exist because the two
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
}
