<?php

/**
 * MetadataEnrichmentResult unit tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use PHPUnit\Framework\TestCase;
use Phlix\Plugin\MusicBrainz\MetadataEnrichmentResult;

final class MetadataEnrichmentResultTest extends TestCase
{

    protected function setUp(): void
    {
        parent::setUp();

        // Drop the process-wide backoff/memo state so each test starts clean.
        \Phlix\Plugin\MusicBrainz\MusicBrainzApi::clearProcessState();
    }
    public function testHasDataReturnsFalseForEmptyResult(): void
    {
        $result = new MetadataEnrichmentResult();

        $this->assertFalse($result->hasData());
    }

    public function testHasDataReturnsTrueWhenArtistDataPresent(): void
    {
        $result = new MetadataEnrichmentResult(
            artistData: ['name' => 'Test Artist']
        );

        $this->assertTrue($result->hasData());
    }

    public function testHasDataReturnsTrueWhenAlbumDataPresent(): void
    {
        $result = new MetadataEnrichmentResult(
            albumData: ['title' => 'Test Album']
        );

        $this->assertTrue($result->hasData());
    }

    public function testHasDataReturnsTrueWhenTrackDataPresent(): void
    {
        $result = new MetadataEnrichmentResult(
            trackData: [['title' => 'Track 1']]
        );

        $this->assertTrue($result->hasData());
    }

    public function testHasDataReturnsTrueWhenAlbumArtPresent(): void
    {
        $result = new MetadataEnrichmentResult(
            hasAlbumArt: true
        );

        $this->assertTrue($result->hasData());
    }

    public function testToArrayContainsAllFields(): void
    {
        $artistData = ['name' => 'Artist'];
        $albumData = ['title' => 'Album'];
        $trackData = [['title' => 'Track']];

        $result = new MetadataEnrichmentResult(
            artistData: $artistData,
            albumData: $albumData,
            trackData: $trackData,
            hasAlbumArt: true
        );

        $array = $result->toArray();

        $this->assertSame($artistData, $array['artist']);
        $this->assertSame($albumData, $array['album']);
        $this->assertSame($trackData, $array['tracks']);
        $this->assertTrue($array['album_art'], 'presence marker, never pixels (phlix-musicbrainz-015).');
        $this->assertArrayNotHasKey('acoustid', $array);
    }

    public function testEmptyResultToArrayHasEmptyArrays(): void
    {
        $result = new MetadataEnrichmentResult();

        $array = $result->toArray();

        $this->assertSame([], $array['artist']);
        $this->assertSame([], $array['album']);
        $this->assertSame([], $array['tracks']);
        $this->assertFalse($array['album_art']);
    }
}
