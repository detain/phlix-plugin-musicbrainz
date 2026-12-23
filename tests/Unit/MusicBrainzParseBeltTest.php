<?php

/**
 * Parse-belt sweep tests (S-mb-023): four hostile-shape guards at the
 * remote decode boundary, each mutation-toothed — remove the belt and the
 * matching assertion goes red.
 *
 *   musicbrainz-026  decodeRows() caps a parsed list at 1000 rows and logs
 *                    the dropped tail (the 16 MiB byte budget still admits
 *                    ~10^5 tiny rows that every downstream leg would walk).
 *   musicbrainz-066  date fields persist only on the YYYY[-MM[-DD]] grammar
 *                    (an edit-mask string like '20xx-xx-xx' used to ship
 *                    verbatim).
 *   musicbrainz-067  intField() refuses scientific notation and overlong
 *                    digit runs (both saturated to PHP_INT_MAX, poisoning
 *                    selectBestRecording's distance score).
 *   musicbrainz-068  mediaFormat() scans a bounded first-N of the media
 *                    rows rather than the whole (hostile) array.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phlix\Plugin\MusicBrainz\HttpClientInterface;
use Phlix\Plugin\MusicBrainz\HttpResponse;
use Phlix\Plugin\MusicBrainz\MetadataEnricher;
use Phlix\Plugin\MusicBrainz\MusicBrainzApi;
use Phlix\Plugin\MusicBrainz\MusicBrainzSettings;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class MusicBrainzParseBeltTest extends TestCase
{
    private const ARTIST_MBID = 'f27ec819-2610-4f3e-8d96-7c644dc40c1f';
    private const RELEASE_MBID = 'b312f914-3d4c-4b9f-9a9d-3a1d9f68a4b1';

    protected function setUp(): void
    {
        parent::setUp();
        MusicBrainzApi::clearProcessState();
    }

    /**
     * PSR-3 sink capturing every record verbatim (level, message, context).
     */
    private function recordingLogger(): LoggerInterface
    {
        return new class () implements LoggerInterface {
            /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
            public array $records = [];

            public function emergency($message, array $context = []): void
            {
                $this->log('emergency', $message, $context);
            }

            public function alert($message, array $context = []): void
            {
                $this->log('alert', $message, $context);
            }

            public function critical($message, array $context = []): void
            {
                $this->log('critical', $message, $context);
            }

            public function error($message, array $context = []): void
            {
                $this->log('error', $message, $context);
            }

            public function warning($message, array $context = []): void
            {
                $this->log('warning', $message, $context);
            }

            public function notice($message, array $context = []): void
            {
                $this->log('notice', $message, $context);
            }

            public function info($message, array $context = []): void
            {
                $this->log('info', $message, $context);
            }

            public function debug($message, array $context = []): void
            {
                $this->log('debug', $message, $context);
            }

            public function log($level, $message, array $context = []): void
            {
                $this->records[] = ['level' => (string)$level, 'message' => (string)$message, 'context' => $context];
            }
        };
    }

    /**
     * An API whose every exchange answers with one fixed body.
     */
    private function fixedApi(string $body, ?LoggerInterface $logger = null): MusicBrainzApi
    {
        $client = new class ($body) implements HttpClientInterface {
            public function __construct(private string $body)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                return HttpResponse::fromBody($this->body);
            }
        };

        return new MusicBrainzApi(
            $client,
            'PhlixTest/1.0 (https://example.com/contact)',
            0,
            $logger ?? new NullLogger(),
            static function (int $ms): void {
                unset($ms);
            }
        );
    }

    /**
     * @param array<string, string> $responses pattern => body
     */
    private function enricher(array $responses): MetadataEnricher
    {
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

    /**
     * Recording-route body carrying a given `length` value verbatim.
     */
    private function recordingBodyWithLength(mixed $length): string
    {
        return (string)json_encode([
            'recordings' => [[
                'id' => 'rec-1',
                'title' => 'Heroes',
                'score' => 100,
                'length' => $length,
                'artist-credit' => [
                    ['name' => 'David Bowie', 'artist' => ['id' => self::ARTIST_MBID]],
                ],
                'releases' => [],
            ]],
        ], JSON_THROW_ON_ERROR);
    }

    // ---------------------------------------------------------------- musicbrainz-026

    public function testDecodeRowsCapsParsedListAt1000AndLogsDroppedTail(): void
    {
        $rows = [];
        for ($i = 0; $i < 1500; $i++) {
            $rows[] = ['id' => 'rec-' . $i, 'title' => 'Row ' . $i];
        }

        $logger = $this->recordingLogger();
        $api = $this->fixedApi((string)json_encode(['recordings' => $rows], JSON_THROW_ON_ERROR), $logger);

        $parsed = $api->searchRecordings('Heroes', 100);

        $this->assertCount(1000, $parsed, 'A hostile reply ignoring limit must be bounded at the decode boundary.');

        $caps = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => str_contains($r['message'], 'row cap')
        ));
        $this->assertCount(1, $caps, 'The dropped tail is logged exactly once.');
        $this->assertSame('warning', $caps[0]['level']);
        $this->assertSame(1000, $caps[0]['context']['cap']);
        $this->assertSame(500, $caps[0]['context']['dropped_rows'], 'The dropped-tail count must be reported.');
    }

    public function testDecodeRowsLeavesAWithinCapListUnlogged(): void
    {
        $rows = [];
        for ($i = 0; $i < 1000; $i++) {
            $rows[] = ['id' => 'rec-' . $i];
        }

        $logger = $this->recordingLogger();
        $api = $this->fixedApi((string)json_encode(['recordings' => $rows], JSON_THROW_ON_ERROR), $logger);

        $this->assertCount(1000, $api->searchRecordings('Heroes', 100), 'A list exactly at the cap is kept whole.');

        foreach ($logger->records as $record) {
            $this->assertStringNotContainsString('row cap', $record['message'], 'A within-cap list must never trip the warning.');
        }
    }

    // ---------------------------------------------------------------- musicbrainz-066

    /**
     * @return array<string, array{string|null, string|null}>
     */
    public static function dateShapes(): array
    {
        return [
            'full date' => ['1976-10-08', '1976-10-08'],
            'year-month' => ['1976-10', '1976-10'],
            'year only' => ['1976', '1976'],
            'edit mask' => ['20xx-xx-xx', null],
            'text junk' => ['not-a-date', null],
            'trailing junk' => ['1976-10-08-extra', null],
            'two digit year' => ['76', null],
        ];
    }

    #[DataProvider('dateShapes')]
    public function testReleaseDatePersistsOnlyOnGrammar(?string $wire, ?string $expected): void
    {
        $release = ['id' => self::RELEASE_MBID, 'title' => 'Heroes'];
        if ($wire !== null) {
            $release['date'] = $wire;
        }

        $result = $this->enricher($this->releaseRoutes($release))->enrich('Heroes', 'David Bowie');

        $this->assertSame($expected, $result->albumData['date'] ?? null);
    }

    #[DataProvider('dateShapes')]
    public function testArtistBeginDatePersistsOnlyOnGrammar(?string $wire, ?string $expected): void
    {
        $artist = ['id' => self::ARTIST_MBID, 'name' => 'David Bowie'];
        if ($wire !== null) {
            $artist['life-span'] = ['begin' => $wire];
        }

        $result = $this->enricher($this->artistRoutes($artist))->enrich('Heroes', 'David Bowie');

        $this->assertSame($expected, $result->artistData['begin_date'] ?? null);
    }

    /**
     * @return array<string, string>
     */
    private function releaseRoutes(array $release): array
    {
        return [
            '/recording' => (string)json_encode([
                'recordings' => [[
                    'id' => 'rec-1',
                    'title' => 'Heroes',
                    'score' => 100,
                    'artist-credit' => [
                        ['name' => 'David Bowie', 'artist' => ['id' => self::ARTIST_MBID]],
                    ],
                    'releases' => [['id' => self::RELEASE_MBID]],
                ]],
            ], JSON_THROW_ON_ERROR),
            '/release/' . self::RELEASE_MBID => (string)json_encode($release, JSON_THROW_ON_ERROR),
            '/artist/' . self::ARTIST_MBID => (string)json_encode(
                ['id' => self::ARTIST_MBID, 'name' => 'David Bowie'],
                JSON_THROW_ON_ERROR
            ),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function artistRoutes(array $artist): array
    {
        return [
            '/recording' => (string)json_encode([
                'recordings' => [[
                    'id' => 'rec-1',
                    'title' => 'Heroes',
                    'score' => 100,
                    'artist-credit' => [
                        ['name' => 'David Bowie', 'artist' => ['id' => self::ARTIST_MBID]],
                    ],
                    'releases' => [],
                ]],
            ], JSON_THROW_ON_ERROR),
            '/artist/' . self::ARTIST_MBID => (string)json_encode($artist, JSON_THROW_ON_ERROR),
        ];
    }

    // ---------------------------------------------------------------- musicbrainz-067

    /**
     * @return array<string, array{mixed, int|null}>
     */
    public static function intShapes(): array
    {
        return [
            'real int' => [180000, 180000],
            'plain digit string' => ['180000', 180000],
            'zero' => [0, 0],
            'scientific' => ['1e400', null],
            'overlong digits' => [str_repeat('9', 4000), null],
            '18 digit ceiling' => ['999999999999999999', 999999999999999999],
            '19 digit overflow' => ['9999999999999999999', null],
            'signed' => ['-5', null],
            'float' => [1.5, null],
            'boolean' => [true, null],
            'array' => [['not', 'a', 'number'], null],
        ];
    }

    #[DataProvider('intShapes')]
    public function testIntFieldGate(mixed $wire, ?int $expected): void
    {
        $result = $this->enricher(['/recording' => $this->recordingBodyWithLength($wire)])->enrich('Heroes');

        $this->assertArrayHasKey('duration_ms', $result->trackData, 'The unit-carrying key is always extracted.');
        $this->assertSame($expected, $result->trackData['duration_ms']);
    }

    // ---------------------------------------------------------------- musicbrainz-068

    public function testMediaFormatScanIsBoundedToFirstNRows(): void
    {
        // 50 no-format rows (indices 0..49) then a real format at index 50:
        // the first-N cap never reaches it, so media_format degrades to null.
        $media = [];
        for ($i = 0; $i < 50; $i++) {
            $media[] = ['position' => $i];
        }
        $media[] = ['format' => 'Vinyl'];

        $release = ['id' => self::RELEASE_MBID, 'title' => 'Heroes', 'media' => $media];

        $result = $this->enricher($this->releaseRoutes($release))->enrich('Heroes', 'David Bowie');

        $this->assertNull(
            $result->albumData['media_format'] ?? null,
            'A format beyond the first-N scan window must not be found (mutation-toothed: remove the cap and this returns "Vinyl").'
        );
    }

    public function testMediaFormatWithinScanWindowStillFound(): void
    {
        // Same shape, but the usable format sits inside the window (index 49).
        $media = [];
        for ($i = 0; $i < 49; $i++) {
            $media[] = ['position' => $i];
        }
        $media[] = ['format' => 'Vinyl'];

        $release = ['id' => self::RELEASE_MBID, 'title' => 'Heroes', 'media' => $media];

        $result = $this->enricher($this->releaseRoutes($release))->enrich('Heroes', 'David Bowie');

        $this->assertSame('Vinyl', $result->albumData['media_format'] ?? null);
    }
}
