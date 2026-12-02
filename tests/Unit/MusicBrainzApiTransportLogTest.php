<?php

/**
 * What the API layer writes to the log on failure (M-MUSICBRAINZ-38/40,
 * phlix-musicbrainz-007).
 *
 * Two halves of one operator-facing law. Loudness (38): both shipped
 * transports report a never-completed exchange (DNS/connect/timeout) as a
 * status-null HttpResponse — neither throws — so the old silent collapse
 * hid infrastructure outages behind the same nothing as a genuine miss,
 * while four docblocks promised transport failures ARE logged. Every
 * failed exchange now leaves exactly one warning naming its target.
 *
 * Loudness, widened (007): a COMPLETED error answer hid just as well — a
 * permanent 400 (the singular-genre incident, M-MUSICBRAINZ-11) zeroed
 * every lookup with no line at all. Now every completed status >= 400 the
 * server actually answers leaves one funnel warning carrying its status
 * and path while the caller-visible shapes collapse byte-identically; the
 * negative-memoized 404 miss keeps its established silence.
 *
 * Hygiene (40): refused MBIDs, dialed image URLs and remote Location
 * headers are attacker-influenced at the boundary — the same inputs the
 * gate and the allowlist exist to police — so every untrusted value
 * reaching log context is scrubbed (C0/C1/format characters removed, a
 * newline must not forge an adjacent log line) and length-capped,
 * mirroring the discipline MetadataEnricher::strValue() applies to
 * persisted values.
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
use Phlix\Plugin\MusicBrainz\MusicBrainzApi;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class MusicBrainzApiTransportLogTest extends TestCase
{
    private const ARTIST_MBID = '03ee8da9-ff5a-4a42-a758-07cbd0caca2b';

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
     * @param \Closure(int, string): HttpResponse $responder
     */
    private function api(\Closure $responder, LoggerInterface $logger): MusicBrainzApi
    {
        $test = $this;
        $client = new class ($responder, $test) implements HttpClientInterface {
            /** @var list<string> */
            public array $dialed = [];

            /** @param \Closure(int, string): HttpResponse $responder */
            public function __construct(private \Closure $responder, private object $test)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->dialed[] = $url;

                return ($this->responder)(count($this->dialed), $url);
            }
        };

        return new MusicBrainzApi(
            $client,
            'PhlixTest/1.0 (https://example.com/contact)',
            0,
            $logger,
            static function (int $ms): void {
                // No-op pacing seam: these legs are about log lines, not waits.
                unset($ms);
            }
        );
    }

    public function testTransportFailureIsLoggedLoudOncePerExchange(): void
    {
        // M-MUSICBRAINZ-38: status null IS the shipped transports' shape for
        // "never completed" (no throw), and the collapse law keeps the
        // return value silent — the log is the only diagnostic channel.
        // One line per failed exchange; transport failures are not
        // negative-memoized, so a persistent outage stays loud.
        $logger = $this->recordingLogger();
        $api = $this->api(static fn (int $n): HttpResponse => HttpResponse::failure(), $logger);

        $this->assertNull($api->getArtist(self::ARTIST_MBID));

        $failures = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => str_contains($r['message'], 'transport failure')
        ));
        $this->assertCount(1, $failures, 'A never-completed exchange must leave exactly one warning.');
        $this->assertSame('warning', $failures[0]['level']);

        // Path only — no header or body echo (the finding's explicit law).
        $context = $failures[0]['context'];
        $this->assertSame(['target'], array_keys($context), 'The warning carries its target and nothing else.');
        $this->assertStringContainsString('/artist/' . self::ARTIST_MBID, (string)$context['target']);
        $this->assertStringNotContainsString('User-Agent', (string)$context['target']);
        $this->assertStringNotContainsString('PhlixTest/1.0', (string)$context['target']);

        $api->getArtist(self::ARTIST_MBID);
        $failures = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => str_contains($r['message'], 'transport failure')
        ));
        $this->assertCount(
            2,
            $failures,
            'Every failed exchange is its own event — silence on retry would re-hide the outage.'
        );
    }

    /**
     * @return array<string, array{int}>
     */
    public static function completedErrorStatuses(): array
    {
        return ['400' => [400], '401' => [401], '403' => [403], '500' => [500]];
    }

    #[DataProvider('completedErrorStatuses')]
    public function testCompletedHttpFailureIsLoggedLoudOncePerExchange(int $status): void
    {
        // phlix-musicbrainz-007: the header's widened law. A server that
        // ANSWERS an error status used to collapse into total silence —
        // the exact shape that hid M-MUSICBRAINZ-11's live 400 forever.
        // One warning per failed exchange, carrying status plus the
        // scrubbed path; the never-completed leg's transport line is a
        // different message and must not fire here.
        $logger = $this->recordingLogger();
        $api = $this->api(
            static fn (int $n): HttpResponse => new HttpResponse($status, null),
            $logger
        );

        $this->assertNull(
            $api->getArtist(self::ARTIST_MBID),
            'The collapse law holds: a completed failure still reads as a miss to callers.'
        );

        $failures = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => str_contains($r['message'], 'HTTP failure')
        ));
        $this->assertCount(1, $failures, 'A completed error answer must leave exactly one warning.');
        $this->assertCount(1, $logger->records, 'The funnel speaks once per exchange — no stacked lines.');
        $this->assertSame('warning', $failures[0]['level']);

        $context = $failures[0]['context'];
        $this->assertSame(
            ['status', 'target'],
            array_keys($context),
            'Status and path only — never headers, bodies, or the User-Agent.'
        );
        $this->assertSame($status, $context['status']);
        $this->assertStringContainsString('/artist/' . self::ARTIST_MBID, (string)$context['target']);
        $this->assertStringNotContainsString('User-Agent', (string)$context['target']);
        $this->assertStringNotContainsString('PhlixTest/1.0', (string)$context['target']);

        $transport = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => str_contains($r['message'], 'transport failure')
        ));
        $this->assertCount(0, $transport, 'A completed answer is not a never-completed one.');
    }

    public function testTransportSizeAbortStaysASingleTotalRecord(): void
    {
        // phlix-musicbrainz-007 regression shield: the size-refusal leg's
        // early return (the transport size abort in requestCached) is what
        // keeps a 413-shaped exchange at ONE line now the funnel speaks for
        // every completed status >= 400. A message-filtered count cannot see
        // a stacked second line, so this counts ALL records: delete the
        // early return and the funnel piles 'HTTP failure' onto the size
        // abort's own line, reddening exactly here.
        $logger = $this->recordingLogger();
        $api = $this->api(
            static fn (int $n): HttpResponse => HttpResponse::contentTooLarge(),
            $logger
        );

        $this->assertNull($api->getArtist(self::ARTIST_MBID));

        $this->assertCount(
            1,
            $logger->records,
            'A size abort leaves one line total — the funnel must not stack onto it.'
        );
        $this->assertStringContainsString('transport size abort', $logger->records[0]['message']);
        $this->assertSame('warning', $logger->records[0]['level']);
    }

    public function testCompletedHttpFailureKeepsTheListCollapseByteIdentical(): void
    {
        // Caller contract (finding acceptance): list legs keep returning
        // [] on error statuses exactly as before the cure — the log line
        // changes what operators see, not what callers get.
        $logger = $this->recordingLogger();
        $api = $this->api(static fn (int $n): HttpResponse => new HttpResponse(500, null), $logger);

        $this->assertSame([], $api->searchArtists('tool'));

        $failures = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => str_contains($r['message'], 'HTTP failure')
        ));
        $this->assertCount(1, $failures, 'One exchange, one line — search legs are no louder.');
    }

    public function testNotFoundMissStaysSilentAtTheApiLayer(): void
    {
        // phlix-musicbrainz-007's deliberate exception, inherited from
        // M-MUSICBRAINZ-04: the 404 IS the genuine-absent shape — it is
        // negative-memoized precisely because it is expected, and warning
        // on every miss would drown the error line this funnel exists to
        // make readable. The memo leg must not even re-dial.
        $logger = $this->recordingLogger();
        $calls = 0;
        $api = $this->api(
            function (int $n) use (&$calls): HttpResponse {
                $calls++;

                return new HttpResponse(404, null);
            },
            $logger
        );

        $this->assertNull($api->getArtist(self::ARTIST_MBID));
        $this->assertSame([], $logger->records, 'A completed 404 miss stays silent (M-MUSICBRAINZ-04).');

        $this->assertNull($api->getArtist(self::ARTIST_MBID));
        $this->assertSame(1, $calls, 'The repeat miss answers from the negative memo, undialed.');
        $this->assertSame([], $logger->records, 'The memo leg adds no line either.');
    }

    public function testRefusedMbidIsScrubbedAndCappedInLogContext(): void
    {
        // M-MUSICBRAINZ-40: the refused candidate is attacker-influenced by
        // construction (crafted file metadata). The old line echoed it raw
        // past the length bound's first 96 bytes — control bytes included.
        $logger = $this->recordingLogger();
        $api = $this->api(static fn (int $n): HttpResponse => HttpResponse::failure(), $logger);

        $poison = "\x1b[31mred\x1b[0m\r\nFAKE LINE \x00tail " . str_repeat('a', 400);
        $this->assertNull($api->getArtist($poison));

        $refused = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => str_contains($r['message'], 'refused malformed MBID')
        ));
        $this->assertNotEmpty($refused, 'The gate still leaves its refusal line.');
        $logged = (string)$refused[0]['context']['mbid'];

        $this->assertSame(
            0,
            preg_match('/[\x00-\x1F\x7F\p{Cf}]/u', $logged) ?: 0,
            'No control byte survives into log context.'
        );
        $this->assertLessThanOrEqual(96, mb_strlen($logged), 'The MBID echo stays within its bound.');
    }

    private function poisonMessage(): string
    {
        // phlix-musicbrainz-031 fixture: a transport exception quoting the
        // hostile bytes it tripped on — ANSI noise, a forged log line, a
        // NUL, and far past any cap.
        return "\x1b[31mboom\x1b[0m\r\n2026-01-01 ERROR forged \x00" . str_repeat('p', 400);
    }

    public function testImageUrlOnTheExceptionPathIsScrubbedAndCapped(): void
    {
        // The finding's "worse" half: the fetchImage catch branch logged the
        // full URL argument RAW — no cap at all — while the refusal branch
        // 14 lines above capped to 256. A listing naming a huge (or
        // control-byte-laden) on-allowlist path bloated the sink freely.
        // phlix-musicbrainz-031 widens the same law to the catch's OTHER
        // field: the exception text is now fenced too.
        $hugePath = 'https://coverartarchive.org/release/' . str_repeat('x', 5000) . '/image.bin';
        $listing = json_encode(['images' => [['front' => true, 'image' => $hugePath]]], JSON_THROW_ON_ERROR);

        $poison = $this->poisonMessage();
        $logger = $this->recordingLogger();
        $client = new class ($listing, $hugePath, $poison) implements HttpClientInterface {
            public function __construct(private string $listing, private string $hugePath, private string $poison)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                if (str_contains($url, '/release/f1409172-1d05-42d5-83ea-f703bb3beedb')) {
                    return HttpResponse::fromBody($this->listing);
                }

                throw new \RuntimeException($this->poison);
            }
        };
        $api = new MusicBrainzApi(
            $client,
            'PhlixTest/1.0 (https://example.com/contact)',
            0,
            $logger,
            static function (int $ms): void {
                unset($ms);
            }
        );

        $this->assertNull($api->getFrontCover('f1409172-1d05-42d5-83ea-f703bb3beedb'));

        $caught = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => str_contains($r['message'], 'failed to fetch image')
        ));
        $this->assertNotEmpty($caught, 'The exception path keeps its line.');
        $logged = (string)$caught[0]['context']['url'];

        $this->assertLessThanOrEqual(
            256,
            mb_strlen($logged),
            'The exception-path URL echo is capped like the refusal branch.'
        );
        $this->assertStringStartsWith('https://coverartarchive.org/', $logged);

        $error = (string)$caught[0]['context']['error'];
        $this->assertSame(
            0,
            preg_match('/[\x00-\x1F\x7F\p{Cf}]/u', $error) ?: 0,
            'The transport exception text is fenced, not echoed raw.'
        );
        $this->assertSame(256, mb_strlen($error), 'The error field shares the 256-codepoint cap.');
        $this->assertStringContainsString('boom', $error);
    }

    public function testCoverArtExceptionIsScrubbedAndCapped(): void
    {
        // phlix-musicbrainz-031: the getCoverArt catch logged getMessage()
        // raw. A poisoned archive URL surfacing through the transport must
        // arrive at the sink fenced like every other untrusted field.
        $logger = $this->recordingLogger();
        $poison = $this->poisonMessage();
        $api = $this->api(
            function (int $n, string $url) use ($poison): HttpResponse {
                throw new \RuntimeException($poison);
            },
            $logger
        );

        $this->assertNull($api->getCoverArt('f1409172-1d05-42d5-83ea-f703bb3beedb'));

        $caught = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => str_contains($r['message'], 'failed to fetch cover art')
        ));
        $this->assertCount(1, $caught, 'The cover-art catch leaves exactly its one line.');

        $error = (string)$caught[0]['context']['error'];
        $this->assertSame(
            0,
            preg_match('/[\x00-\x1F\x7F\p{Cf}]/u', $error) ?: 0,
            'A raw getMessage() would leave ESC/CR/LF/NUL in the sink.'
        );
        $this->assertSame(256, mb_strlen($error), 'The error field shares the 256-codepoint cap.');
    }

    public function testFunnelExceptionIsScrubbedAndCapped(): void
    {
        // phlix-musicbrainz-031: the get() funnel catch logged getMessage()
        // raw on the every-lookup path — the highest-volume line in the
        // plugin's sink. Same fence law, measured through a search leg.
        $logger = $this->recordingLogger();
        $poison = $this->poisonMessage();
        $api = $this->api(
            function (int $n, string $url) use ($poison): HttpResponse {
                throw new \RuntimeException($poison);
            },
            $logger
        );

        $this->assertSame([], $api->searchArtists('tool'), 'The collapse law is untouched by the fence.');

        $caught = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => str_contains($r['message'], 'API request failed')
        ));
        $this->assertCount(1, $caught, 'The funnel catch leaves exactly its one line.');

        $error = (string)$caught[0]['context']['error'];
        $this->assertSame(
            0,
            preg_match('/[\x00-\x1F\x7F\p{Cf}]/u', $error) ?: 0,
            'The funnel must not launder the transport text into the sink raw.'
        );
        $this->assertSame(256, mb_strlen($error), 'The error field shares the 256-codepoint cap.');
    }

    public function testDefaultLoggerKeepsTheLoudLegQuiet(): void
    {
        // NullLogger stays NullLogger: constructing without a sink must not
        // fatal when the loud leg fires (the whole API surface keeps
        // degrading quietly for embedders that do not pass a logger).
        $api = $this->api(
            static fn (int $n): HttpResponse => HttpResponse::failure(),
            new NullLogger()
        );

        $this->assertNull($api->getArtist(self::ARTIST_MBID));
    }
}
