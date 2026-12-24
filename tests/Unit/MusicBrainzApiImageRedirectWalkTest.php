<?php

/**
 * Cover-art redirect walk (trust boundary, part 2).
 *
 * The image URLs arrive from a network response body, and every hop the
 * server answers with a `Location` is network-supplied input too. Letting
 * the transport auto-follow redirects means only the FIRST hop is ever
 * checked against the cover-art trust gate — a legitimate listing
 * pointing at an on-trust host could 302 to an internal address and the
 * transport would fetch it silently. fetchImage() therefore asks the
 * transport to hand back 3xx responses instead of following them,
 * re-validates every resolved Location through the same gate — the trust
 * set since phlix-musicbrainz-002 being coverartarchive.org plus
 * archive.org path-bound to the requested release — and
 * bounds the chain; the hostile hop must never be dialed at all.
 *
 * These tests script the hop chain through the transport interface, so the
 * dials below are the mock's view of the API layer's policy. The transport
 * primitives (real curl honoring the fence options) are pinned separately
 * in HttpClientTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use PHPUnit\Framework\TestCase;
use Phlix\Plugin\MusicBrainz\HttpClient;
use Phlix\Plugin\MusicBrainz\HttpClientInterface;
use Phlix\Plugin\MusicBrainz\HttpResponse;
use Phlix\Plugin\MusicBrainz\MusicBrainzApi;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class MusicBrainzApiImageRedirectWalkTest extends TestCase
{
    private const MBID = 'f1409172-1d05-42d5-83ea-f703bb3beedb';
    // Public: the anonymous-class transport below compares against them —
    // an anonymous class does not inherit the enclosing class's private scope.
    public const LISTING = 'https://coverartarchive.org/release/' . self::MBID;
    public const IMAGE = self::LISTING . '/image.bin';

    /** The fence fetchImage must request from the transport on every image hop. */
    private const FENCE = ['followRedirects' => false, 'maxResponseBytes' => 10485760];

    protected function setUp(): void
    {
        parent::setUp();
        MusicBrainzApi::clearProcessState();
    }

    /**
     * @param array<string, HttpResponse> $script exact URL => response
     * @param LoggerInterface|null $logger sink for refusal logs
     *
     * @return object{api: MusicBrainzApi, client: HttpClientInterface}
     */
    private function harness(array $script, ?LoggerInterface $logger = null): object
    {
        $client = new class ($script) implements HttpClientInterface {
            /** @var list<array{url: string, options: array<string, mixed>}> */
            public array $dials = [];

            /** @param array<string, HttpResponse> $script */
            public function __construct(private array $script)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->dials[] = ['url' => $url, 'options' => $options];

                if ($url === MusicBrainzApiImageRedirectWalkTest::LISTING) {
                    return HttpResponse::fromBody(json_encode([
                        'images' => [['front' => true, 'image' => MusicBrainzApiImageRedirectWalkTest::IMAGE]],
                    ], JSON_THROW_ON_ERROR));
                }

                return $this->script[$url] ?? HttpResponse::failure();
            }
        };

        return (object) [
            'api' => new MusicBrainzApi(
                $client,
                'PhlixTest/1.0 (https://example.com/contact)',
                0,
                $logger ?? new NullLogger()
            ),
            'client' => $client,
        ];
    }

    /** @param list<array{url: string, options: array<string, mixed>}> $dials */
    private function urls(array $dials): array
    {
        return array_column($dials, 'url');
    }

    private function redirect(string $location): HttpResponse
    {
        return new HttpResponse(302, '', ['location' => $location]);
    }

    public function testLegitCrossSubdomainRedirectFetchesArt(): void
    {
        $real = 'https://covers.coverartarchive.org/release/' . self::MBID . '/real.bin';
        $harness = $this->harness([
            self::IMAGE => $this->redirect($real),
            $real => HttpResponse::fromBody('PNG'),
        ]);

        $this->assertSame(base64_encode('PNG'), $harness->api->getFrontCover(self::MBID));
        $this->assertSame([self::LISTING, self::IMAGE, $real], $this->urls($harness->client->dials));
    }

    public function testRelativeLocationResolvesAgainstOrigin(): void
    {
        $harness = $this->harness([
            self::IMAGE => $this->redirect('/release/' . self::MBID . '/thumb.jpg'),
            self::LISTING . '/thumb.jpg' => HttpResponse::fromBody('T'),
        ]);

        $this->assertSame(base64_encode('T'), $harness->api->getFrontCover(self::MBID));
        $this->assertSame(
            [self::LISTING, self::IMAGE, self::LISTING . '/thumb.jpg'],
            $this->urls($harness->client->dials)
        );
    }

    public function testProtocolRelativeLocationInheritsBaseScheme(): void
    {
        $target = 'https://covers.coverartarchive.org/x.bin';
        $harness = $this->harness([
            self::IMAGE => $this->redirect('//covers.coverartarchive.org/x.bin'),
            $target => HttpResponse::fromBody('X'),
        ]);

        $this->assertSame(base64_encode('X'), $harness->api->getFrontCover(self::MBID));
        $this->assertSame([self::LISTING, self::IMAGE, $target], $this->urls($harness->client->dials));
    }

    public function testOffAllowlistRedirectTargetIsNeverDialed(): void
    {
        $harness = $this->harness([
            self::IMAGE => $this->redirect('https://169.254.169.254/latest/image.bin'),
        ]);

        $this->assertNull($harness->api->getFrontCover(self::MBID));
        $this->assertSame([self::LISTING, self::IMAGE], $this->urls($harness->client->dials));
    }

    public function testSchemeDowngradeRedirectIsRefused(): void
    {
        $harness = $this->harness([
            self::IMAGE => $this->redirect('http://covers.coverartarchive.org/plain.jpg'),
        ]);

        $this->assertNull($harness->api->getFrontCover(self::MBID));
        $this->assertSame([self::LISTING, self::IMAGE], $this->urls($harness->client->dials));
    }

    public function testLookalikeHostRedirectIsRefused(): void
    {
        $harness = $this->harness([
            self::IMAGE => $this->redirect('https://coverartarchive.org.evil.example/image.bin'),
        ]);

        $this->assertNull($harness->api->getFrontCover(self::MBID));
        $this->assertSame([self::LISTING, self::IMAGE], $this->urls($harness->client->dials));
    }

    public function testFileSchemeRedirectIsRefused(): void
    {
        $harness = $this->harness([
            self::IMAGE => $this->redirect('file:///etc/passwd'),
        ]);

        $this->assertNull($harness->api->getFrontCover(self::MBID));
        $this->assertSame([self::LISTING, self::IMAGE], $this->urls($harness->client->dials));
    }

    /**
     * [S-mb-020 / musicbrainz-033] The walk now folds onto the transport's
     * shared resolver (HttpClient::resolveLocation), so its refusals are the
     * shared grammar's: a path-relative Location is refused rather than
     * guessed, and a scheme carrying no `//` authority (mailto:) resolves
     * to null instead of passing through — the hop is never dialed either
     * way, and the chain dies at the 302 with its refusal log.
     */
    public function testPathRelativeLocationIsRefusedNotGuessed(): void
    {
        $harness = $this->harness([
            self::IMAGE => $this->redirect('thumb.jpg'),
        ]);

        $this->assertNull($harness->api->getFrontCover(self::MBID));
        $this->assertSame([self::LISTING, self::IMAGE], $this->urls($harness->client->dials));
    }

    public function testSingleColonSchemeLocationIsRefused(): void
    {
        $harness = $this->harness([
            self::IMAGE => $this->redirect('mailto:leak@example.invalid'),
        ]);

        $this->assertNull($harness->api->getFrontCover(self::MBID));
        $this->assertSame([self::LISTING, self::IMAGE], $this->urls($harness->client->dials));
    }

    public function testRedirectWithoutLocationIsRefused(): void
    {
        $harness = $this->harness([
            self::IMAGE => new HttpResponse(302, '', []),
        ]);

        $this->assertNull($harness->api->getFrontCover(self::MBID));
        $this->assertSame([self::LISTING, self::IMAGE], $this->urls($harness->client->dials));
    }

    public function testRedirectChainIsBoundedAndRefused(): void
    {
        $origin = 'https://covers.coverartarchive.org';
        $h1 = $origin . '/h1.bin';
        $h2 = $origin . '/h2.bin';
        $h3 = $origin . '/h3.bin';
        $harness = $this->harness([
            self::IMAGE => $this->redirect($h1),
            $h1 => $this->redirect($h2),
            $h2 => $this->redirect($h3),
            $h3 => $this->redirect($h1),
            $origin . '/h4.bin' => HttpResponse::fromBody('NEVER'),
        ]);

        $this->assertNull($harness->api->getFrontCover(self::MBID));
        $this->assertSame([self::LISTING, self::IMAGE, $h1, $h2, $h3], $this->urls($harness->client->dials));
    }

    public function testEveryImageHopRequestsTheFenceOptions(): void
    {
        $real = 'https://covers.coverartarchive.org/release/' . self::MBID . '/real.bin';
        $harness = $this->harness([
            self::IMAGE => $this->redirect($real),
            $real => HttpResponse::fromBody('PNG'),
        ]);
        $harness->api->getFrontCover(self::MBID);

        $imageDials = [];
        foreach ($harness->client->dials as $dial) {
            if ($dial['url'] === self::LISTING) {
                // The listing is a JSON leg: no redirect fence (its URL is
                // from the API docs, not remote data) but the MBS-3 JSON
                // byte budget every requestCached() exchange carries — plus,
                // since S-mb-021, the release binding that tightens the
                // transport's own archive.org hops to this release
                // (phlix-musicbrainz-032).
                $this->assertSame(
                    [
                        'maxResponseBytes' => 16777216,
                        HttpClient::OPTION_ARCHIVE_ORG_MBID => self::MBID,
                    ],
                    $dial['options'],
                    'The listing leg carries the JSON byte budget and the release binding.'
                );

                continue;
            }

            $imageDials[] = $dial;
        }

        $this->assertCount(2, $imageDials, 'Both hops of the legit chain must be dialed.');
        foreach ($imageDials as $dial) {
            $this->assertSame(self::FENCE, $dial['options'], 'Image hops must ask the transport NOT to auto-follow.');
        }
    }

    public function testTransportSizeAbortIsRefusedAndLogged(): void
    {
        $logger = new class implements LoggerInterface {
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

        $harness = $this->harness([
            self::IMAGE => HttpResponse::contentTooLarge(),
        ], $logger);

        $this->assertNull($harness->api->getFrontCover(self::MBID));

        $refused = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => str_contains($r['message'], 'oversized')
        ));
        $this->assertNotEmpty($refused, 'A size-aborted image fetch must leave a refusal log line.');
        // MBS-24: the transport-abort leg names itself, distinct from the
        // delivered-over-budget belt below.
        $this->assertCount(1, $refused);
        $this->assertStringContainsString('transport size abort', $refused[0]['message']);
        $this->assertStringNotContainsString('delivered over budget', $refused[0]['message']);
        $this->assertSame(self::FENCE['maxResponseBytes'], $refused[0]['context']['cap']);
    }

    /**
     * MBS-24: a transport that ignores the byte budget and hands back an
     * over-cap body anyway is refused by the belt — and that refusal line
     * must be distinguishable from the transport-abort line, carrying the
     * received byte count and the hop it came from.
     */
    public function testOverBudgetImageBodyDeliveredAnywayIsRefusedWithDistinctLog(): void
    {
        $logger = $this->recordingLogger();
        $cap = self::FENCE['maxResponseBytes'];
        $harness = $this->harness([
            self::IMAGE => HttpResponse::fromBody(str_repeat('x', $cap + 1)),
        ], $logger);

        $this->assertNull($harness->api->getFrontCover(self::MBID));

        $refused = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => str_contains($r['message'], 'oversized')
        ));
        $this->assertCount(1, $refused);
        $this->assertSame('warning', $refused[0]['level']);
        $this->assertStringContainsString('delivered over budget', $refused[0]['message']);
        $this->assertStringNotContainsString('transport size abort', $refused[0]['message']);
        $this->assertSame($cap + 1, $refused[0]['context']['bytes']);
        $this->assertSame($cap, $refused[0]['context']['cap']);
        $this->assertSame(self::IMAGE, $refused[0]['context']['url']);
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
     * M-MUSICBRAINZ-40: a refused hop's Location is remote data. The
     * refusal line capped it to 256 bytes but echoed control characters
     * RAW — a CR/LF inside a server answer could forge an adjacent line in
     * a flat log sink. Every untrusted log value now passes the shared
     * scrub+cap parse.
     */
    public function testRefusedRedirectLocationIsScrubbedInLogContext(): void
    {
        $logger = $this->recordingLogger();
        $harness = $this->harness([
            self::IMAGE => $this->redirect("https://evil.example/\x1b[31m\r\nFORGED-LINE"),
        ], $logger);

        $this->assertNull($harness->api->getFrontCover(self::MBID));

        $refused = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => str_contains($r['message'], 'refused image redirect')
        ));
        $this->assertNotEmpty($refused, 'The off-allowlist hop still leaves its refusal line.');

        $this->assertGreaterThan(0, count($refused[0]['context']));
        foreach ($refused[0]['context'] as $key => $value) {
            $this->assertIsString($value, "Refusal context['{$key}'] stays a plain string.");
            $this->assertSame(
                0,
                preg_match('/[\x00-\x1F\x7F]/', (string)$value),
                "No control byte may survive into log context['{$key}']."
            );
            $this->assertLessThanOrEqual(256, mb_strlen((string)$value));
        }
    }

    /**
     * The live redirect status of the Cover Art Archive service as of
     * 2026-11-22 (phlix-musicbrainz-002): a 307 Temporary Redirect from
     * coverartarchive.org straight onto the release's archive.org item.
     * Golden shape pinned verbatim — the walk must yield bytes across it.
     */
    private function redirect307(string $location): HttpResponse
    {
        return new HttpResponse(307, '', ['location' => $location]);
    }

    /**
     * phlix-musicbrainz-002 golden pin: the LIVE service shape — listing
     * under coverartarchive.org names the release image, the image hop
     * answers 307 onto the archive.org item of the SAME release, and the
     * bytes come back. Before the trust-set widening this exact chain
     * returned null on every release.
     */
    public function testLiveShapeThirtySevenHopOntoArchiveOrgItemYieldsBytes(): void
    {
        $item = 'https://archive.org/download/mbid-' . self::MBID . '/mbid-' . self::MBID . '_12345678_250.jpg';
        $harness = $this->harness([
            self::IMAGE => $this->redirect307($item),
            $item => HttpResponse::fromBody('JPEG'),
        ]);

        $this->assertSame(base64_encode('JPEG'), $harness->api->getFrontCover(self::MBID));
        $this->assertSame(
            [self::LISTING, self::IMAGE, $item],
            $this->urls($harness->client->dials),
            'The walk stops at the first successful hop; the item URL is dialed as given.'
        );
    }

    /**
     * The same 307 leg refused when it names a DIFFERENT release's item:
     * the hop never happens, the chain dies with null.
     */
    public function testThirtySevenHopToAnotherReleaseItemIsRefused(): void
    {
        $other = 'https://archive.org/download/mbid-0a0b0c0d-0e0f-40a1-8b2c-3d4e5f607182/image.bin';
        $harness = $this->harness([
            self::IMAGE => $this->redirect307($other),
        ]);

        $this->assertNull($harness->api->getFrontCover(self::MBID));
        $this->assertSame(
            [self::LISTING, self::IMAGE],
            $this->urls($harness->client->dials),
            'A mismatched archive.org hop must not be dialed.'
        );
    }

    /**
     * The 307 leg refused when it leaves the mbid item tree (here the
     * /details/ namespace on the otherwise-trusted host).
     */
    public function testThirtySevenHopToForeignArchiveOrgPathIsRefused(): void
    {
        $harness = $this->harness([
            self::IMAGE => $this->redirect307('https://archive.org/details/some-book/image.bin'),
        ]);

        $this->assertNull($harness->api->getFrontCover(self::MBID));
        $this->assertSame([self::LISTING, self::IMAGE], $this->urls($harness->client->dials));
    }

    /**
     * Off-trust hosts still refuse on the 307 status too (not just the 302
     * the older pins used): link-local metadata stays undialed.
     */
    public function testThirtySevenHopOffTrustIsRefused(): void
    {
        $harness = $this->harness([
            self::IMAGE => $this->redirect307('https://169.254.169.254/latest/image.bin'),
        ]);

        $this->assertNull($harness->api->getFrontCover(self::MBID));
        $this->assertSame([self::LISTING, self::IMAGE], $this->urls($harness->client->dials));
    }
}
