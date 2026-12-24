<?php

/**
 * Async cooperative-wait leg tests — hermetic.
 *
 * src/HttpClient.php takes the non-blocking path only when the venue gate of
 * [phlix-musicbrainz-001] admits it: a resident Workerman\Http\Client AND a
 * coroutine-carrying context on the one event loop whose runtime drives the
 * coroutine wait — and never for https on that loop, whose TLS reads
 * stall after the handshake (the estate event-loop TLS law the host
 * centralises in EventLoopTls and OMDb restates in-plugin). The bootstrap
 * installs guarded presence-doubles, so class_exists alone can never drive
 * selection on a bench. The two test-only constructor seams — the same
 * doctrine as {@see MusicBrainzApi::$sleeper} — let these cases drive the
 * real getAsync flow: the fence shape it hands the library, the deadline
 * math, and post-abandonment callback inertness; the venue-selection tests
 * at the foot of this file pin the gate itself. Nothing here dials an
 * external host.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use PHPUnit\Framework\TestCase;
use Phlix\Plugin\MusicBrainz\HttpClient;
use Phlix\Plugin\MusicBrainz\HttpResponse;

/**
 * Drives HttpClient::getAsync() — the leg the venue gate keeps off bare
 * benches — through injected transport and sleeper seams.
 */
final class HttpClientAsyncWaitTest extends TestCase
{
    /**
     * PSR-7-shaped response the async success callback actually reads
     * (status code, body, lower-cased header lines) — duck-typed stand-in.
     *
     * @param array<string, string> $headers
     */
    private function makeResponse(int $status = 200, string $body = '', array $headers = []): object
    {
        return new class ($status, $body, $headers) {
            /**
             * @param array<string, string> $headers
             */
            public function __construct(
                private readonly int $status,
                private readonly string $body,
                private readonly array $headers
            ) {
            }

            public function getStatusCode(): int
            {
                return $this->status;
            }

            public function getBody(): string
            {
                return $this->body;
            }

            public function getHeaderLine(string $name): string
            {
                foreach ($this->headers as $key => $value) {
                    if (strcasecmp($key, $name) === 0) {
                        return $value;
                    }
                }

                return '';
            }
        };
    }

    /**
     * Scripted transport: request() records the option bag it was handed and
     * resolves per disposition — 'respond' delivers $response synchronously
     * (standing in for the event loop), 'error' fires the error callback,
     * 'error_then_respond' fires the error callback and THEN the success
     * callback in the same dispatch (the completion-once probe),
     * 'success_then_error' fires the mirrored order — success first, then
     * error [S-musicbrainz-13 fix1], 'hang' delivers nothing.
     */
    private function scriptClient(string $disposition, ?object $response = null): object
    {
        return new class ($disposition, $response) {
            /** @var list<array{url: string, options: array<string, mixed>}> */
            public array $dials = [];

            public function __construct(
                private readonly string $disposition,
                private readonly ?object $response
            ) {
            }

            /**
             * @param array<string, mixed> $options
             */
            public function request(string $url, array $options = []): void
            {
                $this->dials[] = ['url' => $url, 'options' => $options];

                if ($this->disposition === 'error') {
                    /** @var callable(\Throwable): void $error */
                    $error = $options['error'];
                    $error(new \RuntimeException('scripted async failure'));

                    return;
                }

                if ($this->disposition === 'error_then_respond' && $this->response !== null) {
                    /** @var callable(\Throwable): void $error */
                    $error = $options['error'];
                    $error(new \RuntimeException('first completion wins'));
                    /** @var callable(object): void $success */
                    $success = $options['success'];
                    $success($this->response);

                    return;
                }

                if ($this->disposition === 'success_then_error' && $this->response !== null) {
                    /** @var callable(object): void $success */
                    $success = $options['success'];
                    $success($this->response);
                    /** @var callable(\Throwable): void $error */
                    $error = $options['error'];
                    $error(new \RuntimeException('late error on a completed exchange'));

                    return;
                }

                if ($this->disposition === 'respond' && $this->response !== null) {
                    /** @var callable(object): void $success */
                    $success = $options['success'];
                    $success($this->response);
                }
            }
        };
    }

    /**
     * Transport double whose error leg carries a caller-chosen Throwable —
     * the shape the [phlix-musicbrainz-051] fence must scrub whatever the
     * library (or a hostile venue) hands it.
     */
    private function scriptErrorClient(\Throwable $cause): object
    {
        return new class ($cause) {
            /** @var list<array{url: string, options: array<string, mixed>}> */
            public array $dials = [];

            public function __construct(private readonly \Throwable $cause)
            {
            }

            /**
             * @param array<string, mixed> $options
             */
            public function request(string $url, array $options = []): void
            {
                $this->dials[] = ['url' => $url, 'options' => $options];
                /** @var callable(\Throwable): void $error */
                $error = $options['error'];
                $error($this->cause);
            }
        };
    }

    /**
     * @param array<string, mixed> $options
     * @param (callable(string, array<string, string>): void)|null $sink
     *   Transport-diagnostic recorder for the [051] legs; defaults to a
     *   silent sink so unrelated cases never touch error_log.
     * @param (callable(): int)|null $clock
     *   Monotonic-ns clock seam [musicbrainz-065]: a scripted clock lets a
     *   case bound the give-up on the reads the wait itself makes, instead
     *   of on wall-clock scheduling headroom. Production default (null) is
     *   the real hrtime.
     */
    private function getAsync(
        object $client,
        string $url,
        array $options,
        int $timeout = 15,
        ?callable $sink = null,
        ?callable $clock = null
    ): HttpResponse {
        $httpClient = new HttpClient(
            $timeout,
            static fn (array $config): object => $client,
            static function (int $microseconds): void {
                // No-op sleeper: the deadline must come from the monotonic
                // clock, never from how long each iteration happens to sleep.
                unset($microseconds);
            },
            false,
            $sink ?? static function (string $event, array $context): void {
                unset($event, $context);
            },
            $clock
        );

        // MBS-2: the fence lives in get(); an injected factory selects the
        // async leg, so the whole path is exercised through the public API.
        return $httpClient->get(
            $url,
            ['User-Agent' => 'phlix-async-test/1.0 (https://example.invalid/ua)'],
            [],
            $options
        );
    }

    public function testAsyncLegCarriesTheRedirectFenceToTheTransport(): void
    {
        $client = $this->scriptClient('respond', $this->makeResponse());
        $result = $this->getAsync($client, 'https://coverartarchive.org/release/mbid-1', ['followRedirects' => false]);

        $this->assertSame(200, $result->status);
        $this->assertCount(1, $client->dials);
        $this->assertSame(
            ['max' => 0],
            $client->dials[0]['options']['allow_redirects'] ?? null,
            'followRedirects=false must reach the async transport as max=>0 (the cover-art walk depends on it).'
        );

        $following = $this->scriptClient('respond', $this->makeResponse());
        $this->getAsync($following, 'https://coverartarchive.org/release/mbid-1b', []);
        $this->assertSame(
            ['max' => 0],
            $following->dials[0]['options']['allow_redirects'] ?? null,
            'MBS-2: the library never auto-follows; get() re-gates every hop itself.'
        );
    }

    /**
     * [S-mb-020 / musicbrainz-031] Conditional request headers bind to the
     * origin that issued the validator: at each hop transition the walk must
     * drop If-None-Match / If-Modified-Since (either spelling — the strip is
     * case-insensitive) so a replayed ETag never asks the next target to
     * revalidate bytes it never handed out, and never leaks the old ETag to
     * whoever the trust set admitted as a hop. Every other header (UA,
     * Accept) legitimately follows the walk.
     */
    public function testConditionalHeadersAreStrippedAtEachHop(): void
    {
        $hop = $this->makeResponse(302, '', ['location' => 'https://coverartarchive.org/final']);
        $final = $this->makeResponse(200, 'done');

        $client = new class ($hop, $final) {
            /** @var list<array{url: string, headers: array<string, string>}> */
            public array $dials = [];

            public function __construct(
                private readonly object $first,
                private readonly object $second
            ) {
            }

            /**
             * @param array<string, mixed> $options
             */
            public function request(string $url, array $options = []): void
            {
                /** @var array<string, string> $headers */
                $headers = $options['headers'];
                $this->dials[] = ['url' => $url, 'headers' => $headers];

                $response = count($this->dials) === 1 ? $this->first : $this->second;
                /** @var callable(object): void $success */
                $success = $options['success'];
                $success($response);
            }
        };

        $http = new HttpClient(
            1,
            static fn (array $config): object => $client,
            static function (int $microseconds): void {
                unset($microseconds);
            },
            false,
            static function (string $event, array $context): void {
                unset($event, $context);
            }
        );

        $result = $http->get('https://coverartarchive.org/release/mbid-1', [
            'User-Agent' => 'phlix-async-test/1.0 (https://example.invalid/ua)',
            'Accept' => 'application/json',
            'If-None-Match' => '"v1"',
            'if-modified-since' => 'Wed, 01 Jan 2025 00:00:00 GMT',
        ]);

        $this->assertSame(200, $result->status);
        $this->assertCount(2, $client->dials, 'The walk must actually take the hop.');
        $this->assertSame('https://coverartarchive.org/final', $client->dials[1]['url']);

        $lowerFirst = array_change_key_case($client->dials[0]['headers'], CASE_LOWER);
        $lowerSecond = array_change_key_case($client->dials[1]['headers'], CASE_LOWER);

        $this->assertArrayHasKey('if-none-match', $lowerFirst, 'The initial dial keeps the caller conditionals.');
        $this->assertArrayHasKey('if-modified-since', $lowerFirst);
        $this->assertArrayNotHasKey('if-none-match', $lowerSecond, 'A hop transition dials a different resource.');
        $this->assertArrayNotHasKey('if-modified-since', $lowerSecond);
        $this->assertSame(
            'phlix-async-test/1.0 (https://example.invalid/ua)',
            $lowerSecond['user-agent'],
            'Non-conditional headers follow the walk.'
        );
        $this->assertSame('application/json', $lowerSecond['accept']);
    }

    /**
     * [S-mb-021 / phlix-musicbrainz-032] End-to-end through the public get():
     * a JSON-leg auto-follow onto archive.org is admitted ONLY inside the
     * release the exchange was bound to. The scripted two-leg client stands
     * in for the loop (nothing here dials a socket): the second leg is
     * recorded only if the transport fence actually admits the hop, so the
     * dials list IS the refusal proof.
     *
     * @param array<string, mixed>  $options   transport option bag
     * @param array<string, object> $responses URL => canned response
     *
     * @return array{0: HttpResponse, 1: list<string>} result + dialed URLs
     */
    private function walkWithBinding(array $options, array $responses): array
    {
        $client = new class ($responses) {
            /** @var list<string> */
            public array $dialed = [];

            /** @param array<string, object> $responses */
            public function __construct(private readonly array $responses)
            {
            }

            /**
             * @param array<string, mixed> $options
             */
            public function request(string $url, array $options = []): void
            {
                $this->dialed[] = $url;

                /** @var callable(object): void $success */
                $success = $options['success'];
                $success($this->responses[$url]);
            }
        };

        $http = new HttpClient(
            1,
            static fn (array $config): object => $client,
            static function (int $microseconds): void {
                unset($microseconds);
            },
            false,
            static function (string $event, array $context): void {
                unset($event, $context);
            }
        );

        $result = $http->get(
            'https://coverartarchive.org/release/' . self::BOUND_MBID,
            ['User-Agent' => 'phlix-async-test/1.0 (https://example.invalid/ua)'],
            [],
            $options
        );

        return [$result, $client->dialed];
    }

    /** The release every binding walk below asks for, and a decoy item owner. */
    private const BOUND_MBID = 'f1409172-1d05-42d5-83ea-f703bb3beedb';
    private const FOREIGN_MBID = '0a0b0c0d-0e0f-40a1-8b2c-3d4e5f607182';

    public function testBoundWalkFollowsArchiveOrgHopOfTheRequestedRelease(): void
    {
        $item = 'https://archive.org/download/mbid-' . self::BOUND_MBID . '/image.bin';
        [$result, $dialed] = $this->walkWithBinding(
            [HttpClient::OPTION_ARCHIVE_ORG_MBID => self::BOUND_MBID],
            [
                'https://coverartarchive.org/release/' . self::BOUND_MBID
                    => $this->makeResponse(302, '', ['location' => $item]),
                $item => $this->makeResponse(200, 'ITEM-BYTES'),
            ]
        );

        $this->assertSame(200, $result->status);
        $this->assertSame('ITEM-BYTES', $result->body);
        $this->assertSame(
            ['https://coverartarchive.org/release/' . self::BOUND_MBID, $item],
            $dialed,
            'The bound hop must be followed.'
        );
    }

    public function testBoundWalkRefusesArchiveOrgHopOfAForeignRelease(): void
    {
        // The acceptance leg: a compromised CAA reply steering the auto-
        // follow onto ANOTHER release's item dies at the fence — the 3xx is
        // handed back undialed, no socket is opened for the foreign item.
        $foreign = 'https://archive.org/download/mbid-' . self::FOREIGN_MBID . '/image.bin';
        [$result, $dialed] = $this->walkWithBinding(
            [HttpClient::OPTION_ARCHIVE_ORG_MBID => self::BOUND_MBID],
            [
                'https://coverartarchive.org/release/' . self::BOUND_MBID
                    => $this->makeResponse(302, '', ['location' => $foreign]),
            ]
        );

        $this->assertSame(302, $result->status, 'The refused hop hands the completed 3xx back.');
        $this->assertSame('', $result->body, 'A foreign item must never be dialed.');
        $this->assertSame(
            ['https://coverartarchive.org/release/' . self::BOUND_MBID],
            $dialed,
            'Exactly one dial: the fence refused the second leg.'
        );
    }

    public function testUnboundWalkKeepsTheCoarseShapeLaw(): void
    {
        // The option only ever TIGHTENS: with no binding the pre-032 coarse
        // law stands and any /download/mbid-* item is dialed (the API
        // layer's cover-art gate binds the image walk separately).
        $foreign = 'https://archive.org/download/mbid-' . self::FOREIGN_MBID . '/image.bin';
        [$result, $dialed] = $this->walkWithBinding(
            [],
            [
                'https://coverartarchive.org/release/' . self::BOUND_MBID
                    => $this->makeResponse(302, '', ['location' => $foreign]),
                $foreign => $this->makeResponse(200, 'COARSE'),
            ]
        );

        $this->assertSame(200, $result->status);
        $this->assertCount(2, $dialed, 'Without a binding the shape law alone gates the hop.');
    }

    public function testMalformedBindingBindsNothingAndKeepsTheCoarseLaw(): void
    {
        // A junk option value must not open the fence (it matches no item
        // directory) and must not close it either — it is read as absent.
        $foreign = 'https://archive.org/download/mbid-' . self::FOREIGN_MBID . '/image.bin';
        [$result, $dialed] = $this->walkWithBinding(
            [HttpClient::OPTION_ARCHIVE_ORG_MBID => 'not-an-mbid/../'],
            [
                'https://coverartarchive.org/release/' . self::BOUND_MBID
                    => $this->makeResponse(302, '', ['location' => $foreign]),
                $foreign => $this->makeResponse(200, 'COARSE'),
            ]
        );

        $this->assertSame(200, $result->status);
        $this->assertCount(2, $dialed, 'A malformed binding degrades to the coarse law, never to a refusal.');
    }

    public function testBoundWalkRefusesDotSegmentHopToAForeignItem(): void
    {
        // [S-mb-021 / r1-major] The escape class the identity law exists to
        // close: the Location BEGINS inside the bound item but carries a dot
        // segment, so the raw prefix test passed while libcurl removed the
        // segment and the server received the FOREIGN item's path. The hop
        // must die at the fence, not on the wire.
        $escape = 'https://archive.org/download/mbid-' . self::BOUND_MBID
            . '/../mbid-' . self::FOREIGN_MBID . '/image.bin';
        [$result, $dialed] = $this->walkWithBinding(
            [HttpClient::OPTION_ARCHIVE_ORG_MBID => self::BOUND_MBID],
            [
                'https://coverartarchive.org/release/' . self::BOUND_MBID
                    => $this->makeResponse(302, '', ['location' => $escape]),
                $escape => $this->makeResponse(200, 'FOREIGN-BYTES'),
            ]
        );

        $this->assertSame(302, $result->status, 'A foldable hop is refused before it is dialed.');
        $this->assertNotSame('FOREIGN-BYTES', $result->body);
        $this->assertSame(
            ['https://coverartarchive.org/release/' . self::BOUND_MBID],
            $dialed,
            'Exactly one dial: the dot-segment escape never reaches the socket.'
        );
    }

    public function testBoundWalkRefusesDotSegmentEscapeOutOfTheItemTree(): void
    {
        // Two folds reach a namespace the coarse law itself forbids
        // (/services/…), so this row escapes BOTH promises at once.
        $escape = 'https://archive.org/download/mbid-' . self::BOUND_MBID . '/../../services/x.jpg';
        [$result, $dialed] = $this->walkWithBinding(
            [HttpClient::OPTION_ARCHIVE_ORG_MBID => self::BOUND_MBID],
            [
                'https://coverartarchive.org/release/' . self::BOUND_MBID
                    => $this->makeResponse(302, '', ['location' => $escape]),
                $escape => $this->makeResponse(200, 'ESCAPED-BYTES'),
            ]
        );

        $this->assertSame(302, $result->status);
        $this->assertCount(1, $dialed, 'The fence refuses the foldable path outright.');
    }

    public function testUnboundWalkRefusesDotSegmentEscapeUnderTheCoarseLaw(): void
    {
        // The veto is on the leg, not on the binding arm: with no release
        // named, a dot-segment path still folds out of /download/mbid-* and
        // so still refuses, while an ordinary mbid item still rides the
        // coarse law (pinned by testUnboundWalkKeepsTheCoarseShapeLaw).
        $escape = 'https://archive.org/download/mbid-' . self::BOUND_MBID . '/../../services/x.jpg';
        [$result, $dialed] = $this->walkWithBinding(
            [],
            [
                'https://coverartarchive.org/release/' . self::BOUND_MBID
                    => $this->makeResponse(302, '', ['location' => $escape]),
                $escape => $this->makeResponse(200, 'ESCAPED-BYTES'),
            ]
        );

        $this->assertSame(302, $result->status);
        $this->assertCount(1, $dialed, 'The coarse law is a path promise too, not only a prefix one.');
    }

    public function testAsyncLegConvertsResponseStatusAndSurfacesHeaders(): void
    {
        $client = $this->scriptClient('respond', $this->makeResponse(304, '', ['etag' => '"v1"']));
        $result = $this->getAsync($client, 'https://coverartarchive.org/release/mbid-2', []);

        $this->assertSame(304, $result->status, 'The async leg must keep 3xx statuses intact.');
        $this->assertSame('"v1"', $result->etag(), 'ETag must be read from the async response headers.');
    }

    public function testAsyncLegRefusesOverBudgetBodyFromEitherBelt(): void
    {
        // The async leg has no pre-buffer abort (the library owns
        // buffering); the Content-Length hint is its first belt and the
        // converted body length the second. Both must land on the shared
        // 413 shape the API layer already refuses.
        $byHint = $this->scriptClient('respond', $this->makeResponse(200, 'small', ['content-length' => '20000000']));
        $hintResult = $this->getAsync(
            $byHint,
            'https://coverartarchive.org/release/mbid-3',
            ['maxResponseBytes' => 4096]
        );
        $this->assertTrue($hintResult->isTooLarge(), 'A declared size past the budget must refuse.');

        // The hint lies (claims 4 bytes); the converted body is the catch.
        $byBody = $this->scriptClient(
            'respond',
            $this->makeResponse(200, str_repeat('x', 5000), ['content-length' => '4'])
        );
        $bodyResult = $this->getAsync(
            $byBody,
            'https://coverartarchive.org/release/mbid-4',
            ['maxResponseBytes' => 4096]
        );
        $this->assertTrue($bodyResult->isTooLarge(), 'A body past the budget must refuse even when the hint lies.');
    }

    public function testAsyncLegErrorCallbackResolvesAsTransportFailure(): void
    {
        $client = $this->scriptClient('error');
        $result = $this->getAsync($client, 'https://musicbrainz.org/ws/2/artist/mbid-5', []);

        $this->assertNull($result->status, 'An async error resolves as a transport failure.');
        $this->assertFalse($result->ok());
        $this->assertFalse($result->notFound(), 'A transport error is not a "known absent" verdict.');
    }

    /**
     * [phlix-musicbrainz-051] leg one: the error arrival must classify — the
     * transport logs the cause identity (class + message, through the shared
     * Log fence) instead of dropping it, and completes the exchange exactly
     * once. A duplicate arrival afterwards changes nothing, logs nothing.
     */
    public function testAsyncErrorCallbackClassifiesCauseAndCompletesOnce(): void
    {
        $records = [];
        $sink = static function (string $event, array $context) use (&$records): void {
            $records[] = ['event' => $event, 'context' => $context];
        };

        $client = $this->scriptClient('error');
        $result = $this->getAsync(
            $client,
            'https://musicbrainz.org/ws/2/artist/mbid-51a',
            [],
            15,
            $sink
        );

        $this->assertNull($result->status);
        $this->assertCount(1, $records, 'The transport reports the error arrival exactly once.');
        $this->assertSame('MusicBrainz: async transport error', $records[0]['event']);
        $this->assertSame('RuntimeException', $records[0]['context']['cause']);
        $this->assertSame('scripted async failure', $records[0]['context']['error']);
        $this->assertSame(
            'https://musicbrainz.org/ws/2/artist/mbid-51a',
            $records[0]['context']['target'],
            'The dial target rides the diagnostic line through the fence.'
        );

        // A duplicate arrival on the completed exchange is inert state-wise;
        // assert against a SEPARATE fresh exchange that the shared client
        // still answers cleanly (the per-exchange record law, MBS-13).
        $error = $client->dials[0]['options']['error'];
        $error(new \RuntimeException('late duplicate'));
        $this->assertCount(1, $records, 'Completion-once: a duplicate error arrival neither re-completes nor re-logs.');
    }

    /**
     * [phlix-musicbrainz-051] completion seam in the hostile direction: when
     * the library dispatches error THEN success on one exchange, the first
     * completion wins — the success leg may not resurrect a response for a
     * caller the error leg already answered.
     */
    public function testAsyncErrorThenSuccessSameDispatchCompletesOnce(): void
    {
        $records = [];
        $sink = static function (string $event, array $context) use (&$records): void {
            $records[] = ['event' => $event, 'context' => $context];
        };

        $client = $this->scriptClient(
            'error_then_respond',
            $this->makeResponse(200, 'should-never-win')
        );
        $result = $this->getAsync(
            $client,
            'https://musicbrainz.org/ws/2/release/mbid-51b',
            [],
            15,
            $sink
        );

        $this->assertNull($result->status, 'The success leg is inert after the error already completed the exchange.');
        $this->assertNotSame('should-never-win', $result->body);
        $this->assertCount(1, $records, 'Exactly the one completing error is classified.');
    }

    /**
     * [phlix-musicbrainz-051] completion seam in the mirrored direction
     * [S-musicbrainz-13 fix1]: the library dispatches SUCCESS THEN ERROR on
     * one exchange — the success leg itself lands on the classified failure
     * (its conversion throws), and the error arrival afterwards must be fully
     * inert: the failure stands, and the exchange keeps exactly the one log
     * record the contained throw earned it — no second transport-error line.
     */
    public function testAsyncSuccessThenErrorSameDispatchCompletesOnce(): void
    {
        $records = [];
        $sink = static function (string $event, array $context) use (&$records): void {
            $records[] = ['event' => $event, 'context' => $context];
        };

        $response = new class () {
            public function getStatusCode(): int
            {
                return 200;
            }

            public function getBody(): string
            {
                throw new \LogicException('hostile body on the mirrored seam');
            }

            public function getHeaderLine(string $name): string
            {
                unset($name);

                return '';
            }
        };

        $client = $this->scriptClient('success_then_error', $response);
        $result = $this->getAsync(
            $client,
            'https://musicbrainz.org/ws/2/release/mbid-51e',
            [],
            15,
            $sink
        );

        $this->assertNull($result->status, 'The classified failure stands after the late error arrival.');
        $this->assertNull($result->body);
        $this->assertCount(1, $records, 'Only the contained success throw logs; the inert error logs nothing.');
        $this->assertSame('MusicBrainz: async success callback threw', $records[0]['event']);
        $this->assertSame('LogicException', $records[0]['context']['cause']);
    }

    /**
     * [phlix-musicbrainz-051] leg two: a throw from any conversion leg of
     * the SUCCESS callback (here the body read) must not escape the
     * completion seam into the library's dispatch context. It lands on the
     * shared transport-failure shape and surfaces with its cause identity
     * on the transport's own line.
     */
    public function testAsyncSuccessCallbackThrowIsContainedAndClassified(): void
    {
        $records = [];
        $sink = static function (string $event, array $context) use (&$records): void {
            $records[] = ['event' => $event, 'context' => $context];
        };

        $response = new class () {
            public function getStatusCode(): int
            {
                return 200;
            }

            public function getBody(): string
            {
                throw new \LogicException('hostile body leg exploded');
            }

            public function getHeaderLine(string $name): string
            {
                unset($name);

                return '';
            }
        };

        $client = $this->scriptClient('respond', $response);
        $result = $this->getAsync(
            $client,
            'https://musicbrainz.org/ws/2/artist/mbid-51c',
            [],
            15,
            $sink
        );

        $this->assertNull($result->status, 'A contained success-callback throw reads as the shared transport failure.');
        $this->assertNull($result->body);
        $this->assertCount(1, $records, 'The contained throw is reported exactly once.');
        $this->assertSame('MusicBrainz: async success callback threw', $records[0]['event']);
        $this->assertSame('LogicException', $records[0]['context']['cause']);
        $this->assertSame('hostile body leg exploded', $records[0]['context']['error']);

        // The sealed exchange leaves the shared client perfectly usable:
        // the next exchange completes normally through the same paths.
        $fresh = $this->scriptClient('respond', $this->makeResponse(200, 'clean-slate'));
        $second = $this->getAsync(
            $fresh,
            'https://musicbrainz.org/ws/2/artist/mbid-51d',
            [],
            15,
            $sink
        );
        $this->assertSame(200, $second->status);
        $this->assertSame('clean-slate', $second->body);
        $this->assertCount(1, $records, 'The clean exchange logs nothing.');
    }

    /**
     * The diagnostic leg must sanitize the library's exception text through
     * the shared Log fence (S-musicbrainz-12): control/format characters can
     * forge adjacent log lines, and an unbounded hostile message must not
     * bloat the sink. The fence caps codepoints and scrubs \p{Cc}\p{Cf}.
     */
    public function testAsyncTransportLogCausePassesThroughTheSharedLogFence(): void
    {
        $records = [];
        $sink = static function (string $event, array $context) use (&$records): void {
            $records[] = ['event' => $event, 'context' => $context];
        };

        $hostile = "forged\nsecond\x00nul \u{200E}mark " . str_repeat('x', 600);
        $client = $this->scriptErrorClient(new \RuntimeException($hostile));
        $result = $this->getAsync(
            $client,
            "https://musicbrainz.org/ws/2/artist/mbid-fence\tforge",
            [],
            15,
            $sink
        );

        $this->assertNull($result->status);
        $this->assertCount(1, $records);
        $error = $records[0]['context']['error'];
        $target = $records[0]['context']['target'];

        $this->assertSame(
            0,
            preg_match('/[\p{Cc}\p{Cf}]/u', $error) ?? 0,
            'Control/format characters must never reach the sink (log-forging fence).'
        );
        $this->assertSame(0, preg_match('/[\p{Cc}\p{Cf}]/u', $target) ?? 0);
        $this->assertStringContainsString('forged', $error);
        $this->assertLessThanOrEqual(256, mb_strlen($error), 'The fence caps codepoints, not bytes.');
        $this->assertSame(\Phlix\Plugin\MusicBrainz\Log::VALUE_MAX_CHARS, mb_strlen($error));
    }

    /**
     * [S-musicbrainz-13 fix1] tooth for the advertised best-effort emit law:
     * a throwing sink (host log path failing) must never re-open the
     * completion seam. The exchange stays completed once as the classified
     * transport failure, and the sink's throw never escapes into the
     * dispatch context.
     */
    public function testAsyncTransportLogSinkThrowCannotEscapeTheCompletedExchange(): void
    {
        $sink = static function (string $event, array $context): void {
            unset($event, $context);

            throw new \RuntimeException('sink on fire');
        };

        $client = $this->scriptClient('error');
        $result = $this->getAsync(
            $client,
            'https://musicbrainz.org/ws/2/artist/mbid-51f',
            [],
            15,
            $sink
        );

        $this->assertNull($result->status, 'A throwing sink cannot undo the classified completion.');
        $this->assertFalse($result->ok());
    }

    /**
     * [S-musicbrainz-13 fix1] tooth for the non-Throwable coercion: a hostile
     * venue handing the error leg a raw string must still land a NAMED cause
     * on the fence (the coercion wrapper), never a type crash and never a
     * silently dropped identity.
     */
    public function testAsyncErrorCallbackCoercesNonThrowableArrivalForTheFence(): void
    {
        $records = [];
        $sink = static function (string $event, array $context) use (&$records): void {
            $records[] = ['event' => $event, 'context' => $context];
        };

        $client = new class () {
            /** @var list<array{url: string, options: array<string, mixed>}> */
            public array $dials = [];

            /**
             * @param array<string, mixed> $options
             */
            public function request(string $url, array $options = []): void
            {
                $this->dials[] = ['url' => $url, 'options' => $options];
                $error = $options['error'];
                $error('raw string cause from a hostile venue');
            }
        };

        $result = $this->getAsync(
            $client,
            'https://musicbrainz.org/ws/2/artist/mbid-51g',
            [],
            15,
            $sink
        );

        $this->assertNull($result->status, 'A non-throwable arrival still completes as the shared failure.');
        $this->assertCount(1, $records, 'The coerced cause is classified exactly once.');
        $this->assertSame('MusicBrainz: async transport error', $records[0]['event']);
        $this->assertSame(
            'RuntimeException',
            $records[0]['context']['cause'],
            'The coercion wrapper names the class that reaches the fence.'
        );
        $this->assertStringContainsString('non-throwable', $records[0]['context']['error']);
    }

    /**
     * The production default sink is live: with no seam injected, one
     * classified error arrival writes exactly one error_log line carrying
     * the event text and the scrubbed cause identity.
     */
    public function testDefaultTransportLogSinkWritesErrorLogLine(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'mb-s13-sink-');
        $this->assertIsString($file);
        /** @var string|false $previous */
        $previous = ini_get('error_log');

        try {
            ini_set('error_log', $file);

            $client = $this->scriptClient('error');
            $http = new HttpClient(
                15,
                static fn (array $config): object => $client,
                static function (int $microseconds): void {
                    unset($microseconds);
                }
            );
            $result = $http->get('https://musicbrainz.org/ws/2/artist/mbid-default-sink');

            $this->assertNull($result->status);

            $written = (string) file_get_contents($file);
            $this->assertStringContainsString('MusicBrainz: async transport error', $written);
            $this->assertStringContainsString('RuntimeException', $written);
            $this->assertStringContainsString('scripted async failure', $written);
            $this->assertStringContainsString('mbid-default-sink', $written);
        } finally {
            ini_set('error_log', is_string($previous) ? $previous : '');
            unlink($file);
        }
    }

    public function testAsyncLegGiveUpWaitsTheRealDeadlineAndLateCallbacksStayInert(): void
    {
        // timeout=0 floors the nominal wait to one second. The old loop
        // counted iterations (0.001 per wake), so with a cheap sleeper it
        // returned after at most a millisecond-scale sprint; the deadline
        // must be derived from hrtime against the wall clock instead.
        //
        // [musicbrainz-065]: the CEILING is no longer a fixed 4000 ms of
        // wall clock. That bound measured the bench's scheduling latency
        // rather than the wait — a loaded CI runner could legitimately cross
        // it while the give-up behaved perfectly. The ceiling now derives
        // from the clock seam: the loop's own reads are watched (real
        // hrtime, wrapped) and the law is that it stops at the FIRST read at
        // or past the deadline — one read late is the entire overshoot,
        // whatever that costs in wall time. Tracked in O(1): the no-op
        // sleeper means a one-second wait reads the clock millions of times.
        $reads = 0;
        $baseNs = 0;
        $lastNs = 0;
        $lateReads = 0;
        $clock = static function () use (&$reads, &$baseNs, &$lastNs, &$lateReads): int {
            $now = hrtime(true);
            $reads++;

            if ($reads === 1) {
                $baseNs = $now;
            } elseif ($now >= $baseNs + 1_000_000_000 && $lastNs >= $baseNs + 1_000_000_000) {
                // A read past the deadline that was not the first one: the
                // loop kept deciding after it should already have given up.
                $lateReads++;
            }

            $lastNs = $now;

            return $now;
        };

        $start = hrtime(true);
        $client = $this->scriptClient('hang');
        $result = $this->getAsync($client, 'https://musicbrainz.org/ws/2/artist/mbid-6', [], 0, null, $clock);
        $elapsedMs = (int) ((hrtime(true) - $start) / 1000000);

        $this->assertNull($result->status, 'An abandoned async exchange resolves as a transport failure.');
        $this->assertGreaterThanOrEqual(800, $elapsedMs, 'The give-up must wait out the real deadline, not a count.');
        $this->assertGreaterThanOrEqual(2, $reads, 'The wait must decide on its own clock, not on how long each sleep happened to take.');
        $this->assertGreaterThanOrEqual(
            $baseNs + 1_000_000_000,
            $lastNs,
            'The give-up read must be at or past the deadline — the loop cannot return early.'
        );
        $this->assertSame(
            0,
            $lateReads,
            'At most one clock read may pass the deadline: the give-up is bounded by a single clock interval, seam-derived and load-independent.'
        );

        // A late arrival on the abandoned request must be inert: invoking
        // the captured success callback after give-up may not throw and may
        // not resurrect anything — the next exchange starts clean. (This
        // leg is structural: the abandoned state is unreachable by design,
        // so its green under any mutation is by construction, not evidence.)
        $success = $client->dials[0]['options']['success'];
        $this->assertTrue(is_callable($success));
        $success($this->makeResponse(200, 'late-arrival'));

        $fresh = $this->scriptClient('respond', $this->makeResponse(200, 'clean-slate'));
        $second = $this->getAsync($fresh, 'https://musicbrainz.org/ws/2/artist/mbid-7', [], 0);
        $this->assertSame(200, $second->status);
        $this->assertSame('clean-slate', $second->body);
    }

    /**
     * [musicbrainz-065]: the give-up boundary proven seam-side with a
     * scripted monotonic clock, so it is exact rather than statistical. The
     * seam advances 250 ms per read and timeout=0 floors the deadline at
     * base + 1 s, so the loop sleeps on each of the three reads below the
     * deadline and stops on the fourth that reaches it. No wall clock is
     * consulted anywhere in this case, which is what makes it green under
     * any bench load.
     */
    public function testAsyncLegGiveUpBoundaryIsExactlyOneClockIntervalPastTheDeadline(): void
    {
        $stepNs = 250_000_000;
        /** @var list<int> $reads */
        $reads = [];
        $clock = static function () use (&$reads, $stepNs): int {
            $reads[] = $stepNs * count($reads);

            return $reads[count($reads) - 1];
        };

        $spins = 0;
        $client = $this->scriptClient('hang');
        $http = new HttpClient(
            0,
            static fn (array $config): object => $client,
            static function (int $microseconds) use (&$spins): void {
                unset($microseconds);
                $spins++;
            },
            false,
            static function (string $event, array $context): void {
                unset($event, $context);
            },
            $clock
        );

        $result = $http->get('https://musicbrainz.org/ws/2/artist/mbid-clock-boundary');

        $this->assertNull($result->status, 'A give-up on the scripted clock is the same transport failure.');
        $this->assertSame(
            [0, $stepNs, 2 * $stepNs, 3 * $stepNs, 4 * $stepNs],
            $reads,
            'The loop reads its clock once per decision and stops at the first read at or past the 1 s deadline.'
        );
        $this->assertSame(
            3,
            $spins,
            'Three sleeps — one per read below the deadline, never a fourth after the read that reaches it.'
        );
    }

    /**
     * MBS-13: one HttpClient instance builds the async transport once and
     * reuses it across exchanges (keep-alive / TLS reuse), including across
     * a redirect walk and after an abandoned exchange.
     */
    public function testAsyncClientIsMemoizedPerInstanceAcrossExchanges(): void
    {
        $client = $this->scriptClient('respond', $this->makeResponse(200, 'ok'));
        $builds = 0;
        $http = new HttpClient(
            15,
            static function (array $config) use ($client, &$builds): object {
                $builds++;

                return $client;
            },
            static function (int $microseconds): void {
                unset($microseconds);
            }
        );

        $http->get('https://musicbrainz.org/ws/2/artist/a');
        $http->get('https://musicbrainz.org/ws/2/artist/b');

        $this->assertSame(1, $builds, 'The factory must run once per instance, not per request.');
        $this->assertCount(2, $client->dials, 'Both exchanges ride the one shared client.');
    }

    /**
     * [musicbrainz-029] The async leg mirrors the blocking leg's TLS floor:
     * the stream-context ssl section carries the MBS-17 verify trio AND a
     * crypto_method that floors the handshake at TLS 1.2, so a downgrade
     * MITM on the trust set cannot negotiate anything weaker on EITHER leg.
     * The factory receives the full config array, so this pins what the
     * transport actually hands the library (no network, no resident runtime).
     */
    public function testAsyncClientConfigMirrorsTheTlsFloor(): void
    {
        $client = $this->scriptClient('respond', $this->makeResponse(200, 'ok'));
        $config = null;
        $http = new HttpClient(
            15,
            static function (array $capturedConfig) use ($client, &$config): object {
                $config = $capturedConfig;

                return $client;
            },
            static function (int $microseconds): void {
                unset($microseconds);
            }
        );

        $http->get('https://musicbrainz.org/ws/2/artist/a');

        $this->assertIsArray($config, 'The factory must receive the transport config.');
        $ssl = $config['context']['ssl'] ?? null;
        $this->assertIsArray($ssl, 'The async leg asserts an ssl stream context (MBS-17).');
        $this->assertTrue($ssl['verify_peer'] ?? false, 'Peer-chain verification stays asserted.');
        $this->assertTrue($ssl['verify_peer_name'] ?? false, 'Peer-name verification stays asserted.');
        $this->assertFalse($ssl['allow_self_signed'] ?? true, 'Self-signed stays refused.');
        $this->assertSame(
            STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
            $ssl['crypto_method'] ?? null,
            'The TLS 1.2 floor is mirrored from the blocking leg (musicbrainz-029).'
        );
    }

    /**
     * [S-mb-016 / musicbrainz-035] The async budget is ONE number read at
     * two places: the timeout handed to the library config here, and the
     * (timeout + 1) s deadline the cooperative wait enforces — the give-up
     * cases above pin the second. This pins the first: a mutation dropping
     * (or altering) the config arm lets the library fall back to its own
     * default per-request timeout while the wait still bounds on the
     * constructor's number, silently splitting one budget into two — the
     * async half of the budget-coupling this belt exists to pin.
     */
    public function testAsyncClientConfigCarriesTheConstructorTimeout(): void
    {
        $client = $this->scriptClient('respond', $this->makeResponse(200, 'ok'));
        $config = null;
        $http = new HttpClient(
            7,
            static function (array $capturedConfig) use ($client, &$config): object {
                $config = $capturedConfig;

                return $client;
            },
            static function (int $microseconds): void {
                unset($microseconds);
            }
        );

        $http->get('https://musicbrainz.org/ws/2/artist/timeout-pin');

        $this->assertIsArray($config, 'The factory must receive the transport config.');
        $this->assertArrayHasKey(
            'timeout',
            $config,
            'The async transport timeout must be explicit, never a library default.'
        );
        $this->assertSame(
            7,
            $config['timeout'],
            'The dial budget handed the library and the wait deadline read the same constructor number.'
        );
    }

    public function testSharedAsyncClientKeepsAbandonedExchangeInertAndNextExchangeClean(): void
    {
        $client = $this->scriptClient('hang');
        $builds = 0;
        $http = new HttpClient(
            0,
            static function (array $config) use ($client, &$builds): object {
                $builds++;

                return $client;
            },
            static function (int $microseconds): void {
                unset($microseconds);
            }
        );

        $first = $http->get('https://musicbrainz.org/ws/2/artist/a');
        $this->assertNull($first->status);

        // Late arrival on the abandoned exchange, through the shared client.
        $late = $client->dials[0]['options']['success'];
        $this->assertTrue(is_callable($late));
        $late($this->makeResponse(200, 'late'));

        // The next exchange on the same instance resolves from its own record.
        $client->dials = [];
        $second = $http->get('https://musicbrainz.org/ws/2/artist/b');
        $this->assertNull($second->status, 'Still hanging: the late body never leaks into a later exchange.');
        $this->assertSame(1, $builds);
        $this->assertCount(1, $client->dials);
    }

    /**
     * M-MUSICBRAINZ-41: the async (production) transport used to hand the
     * URL straight to the host library with no check of its own — the
     * protocol lockdown existed only as curl options on the CLI/test
     * blocking fallback. The boundary law now mirrors that fence, tightened
     * to the plugin's actual trust set: https only, the two service hosts
     * (exact or true subdomain) only, no userinfo — and a refused target is
     * never dialed at all. These cases script a transport that WOULD answer,
     * so an un-fenced leg shows up as a recorded dial, not a silent miss.
     */
    public function testAsyncFenceRefusesNonHttpsTargetsWithoutDialing(): void
    {
        $targets = [
            'cleartext to a service host' => 'http://musicbrainz.org/ws/2/artist/x',
            'cleartext with port' => 'http://coverartarchive.org:8080/release/x',
            'file scheme' => 'file:///etc/passwd',
            'gopher scheme' => 'gopher://musicbrainz.org:70/',
        ];

        foreach ($targets as $label => $url) {
            $client = $this->scriptClient('respond', $this->makeResponse());
            $result = $this->getAsync($client, $url, []);

            $this->assertSame([], $client->dials, "Refused target must never reach the transport: {$label}.");
            $this->assertNull($result->status, "A fence refusal reads as a transport failure: {$label}.");
            $this->assertNull($result->body);
        }
    }

    public function testAsyncFenceRefusesOffAllowlistHostsWithoutDialing(): void
    {
        $targets = [
            'foreign host' => 'https://evil.example/ws/2/artist',
            'link-local metadata' => 'https://169.254.169.254/latest/meta-data/',
            'loopback' => 'https://127.0.0.1:9/anything',
            'suffix lookalike' => 'https://musicbrainz.org.evil.example/',
            'userinfo smuggle' => 'https://ops@coverartarchive.org/release/x',
            'userinfo on foreign host' => 'https://musicbrainz.org@evil.example/',
            'empty host' => 'https:///no-host',
        ];

        foreach ($targets as $label => $url) {
            $client = $this->scriptClient('respond', $this->makeResponse());
            $result = $this->getAsync($client, $url, []);

            $this->assertSame([], $client->dials, "Refused target must never reach the transport: {$label}.");
            $this->assertNull($result->status);
        }
    }

    public function testAsyncFenceAllowsTheServiceApexesAndSubdomains(): void
    {
        // The positive control: the fence must not break what production
        // actually dials — both service apexes and CAA's cover subdomain
        // (the redirect-walk suite pins that hop as legit).
        $targets = [
            'https://musicbrainz.org/ws/2/artist/ok',
            'https://test.musicbrainz.org/ws/2/artist/ok',
            'https://coverartarchive.org/release/ok',
            'https://covers.coverartarchive.org/release/ok/image.bin',
        ];

        foreach ($targets as $url) {
            $client = $this->scriptClient('respond', $this->makeResponse(200, 'fine'));
            $result = $this->getAsync($client, $url, []);

            $this->assertCount(1, $client->dials, "Legit service target must still dial: {$url}.");
            $this->assertSame(200, $result->status);
        }
    }

    public function testAsyncRedirectHopIsRegatedBeforeItIsDialed(): void
    {
        $dials = [];
        $factory = static function (array $config) use (&$dials): object {
            return new class ($dials) {
                /** @param list<string> $dials */
                public function __construct(private array &$dials)
                {
                }

                /** @param array<string, mixed> $options */
                public function request(string $url, array $options = []): void
                {
                    $this->dials[] = $url;
                    $loc = $url === 'https://musicbrainz.org/a' ? 'https://evil.example/x' : '';
                    $headers = $loc === '' ? [] : ['Location' => $loc];
                    $status = $loc === '' ? 200 : 302;
                    $response = new class ($status, $headers) {
                        /** @param array<string, string> $h */
                        public function __construct(private int $s, private array $h)
                        {
                        }

                        public function getStatusCode(): int
                        {
                            return $this->s;
                        }

                        public function getBody(): string
                        {
                            return '';
                        }

                        public function getHeaderLine(string $n): string
                        {
                            return $this->h[ucfirst($n)] ?? '';
                        }
                    };
                    ($options['success'])($response);
                }
            };
        };

        $client = new HttpClient(5, $factory, static function (int $us): void {
            unset($us);
        });
        $result = $client->get('https://musicbrainz.org/a');

        $this->assertSame(['https://musicbrainz.org/a'], $dials, 'An off-allowlist hop must never be dialed.');
        $this->assertSame(302, $result->status, 'The completed 3xx is handed back.');
    }

    public function testBlockingLegAppliesTheSameFenceWithoutDialing(): void
    {
        // The venue gate keeps a bare bench on the blocking transport
        // (phlix-musicbrainz-001), so default construction is cURL here.
        // Fixture posture is OFF: loopback/off-list never dial.
        $client = new HttpClient(1);
        foreach (['http://127.0.0.1:9/x', 'https://evil.example/', 'http://musicbrainz.org/x', 'file:///etc/passwd'] as $url) {
            $result = $client->get($url);
            $this->assertNull($result->status, "Blocking leg must refuse: {$url}");
        }
    }

    /**
     * [phlix-musicbrainz-001] venue-selection probes: the gate below is the
     * whole of the fix. tests/bootstrap.php installs a guarded presence
     * double for Workerman\Http\Client, so class_exists no longer
     * short-circuits selection on any bench — every verdict here is driven by
     * loop class and coroutine venue, never by the accident of an absent
     * class (the anti-vacuity tripwire the old bug hid behind).
     */
    private function selectsAsyncTransport(HttpClient $client, string $url): bool
    {
        $method = new \ReflectionMethod(HttpClient::class, 'selectsAsyncTransport');

        return (bool) $method->invoke($client, $url);
    }

    private function requiresBlockingCurl(HttpClient $client, string $url): bool
    {
        $method = new \ReflectionMethod(HttpClient::class, 'requiresBlockingCurl');

        return (bool) $method->invoke($client, $url);
    }

    /**
     * @param callable(): mixed $fn
     */
    private function withEventLoop(?string $loopClass, callable $fn): mixed
    {
        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = $loopClass;

        try {
            return $fn();
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }
    }

    /**
     * Run $fn inside a coroutine-carrying venue: a real nested Swoole
     * coroutine when the extension is loaded (entry contexts can carry
     * getCid() === 0, so create() one level in), or the bootstrap counter
     * double on extension-absent benches. Only values cross back out — every
     * assertion stays in the test body.
     *
     * @param callable(): mixed $fn
     */
    private function inCoroutineVenue(callable $fn): mixed
    {
        if (extension_loaded('swoole')) {
            $result = null;
            \Swoole\Coroutine\run(static function () use ($fn, &$result): void {
                \Swoole\Coroutine::create(static function () use ($fn, &$result): void {
                    $result = $fn();
                });
            });

            return $result;
        }

        \Swoole\Coroutine::$cid = 1;

        try {
            return $fn();
        } finally {
            \Swoole\Coroutine::$cid = -1;
        }
    }

    /**
     * Acceptance (a): Swoole loop + https is the exact production shape (the
     * fence admits only https), and the TLS stall law forces the bounded
     * blocking cURL leg — outside AND inside a coroutine.
     */
    public function testSwooleVenueWithHttpsSelectsBlockingCurl(): void
    {
        $client = new HttpClient(1);
        $https = 'https://musicbrainz.org/ws/2/recording/1';

        $bareBench = $this->withEventLoop(
            'Workerman\Events\Swoole',
            fn (): array => [
                $this->requiresBlockingCurl($client, $https),
                $this->requiresBlockingCurl($client, 'http://127.0.0.1:9/x'),
                $this->selectsAsyncTransport($client, $https),
            ]
        );
        $this->assertSame([true, false, false], $bareBench);

        $inCoroutine = $this->withEventLoop(
            'Workerman\Events\Swoole',
            fn (): bool => $this->inCoroutineVenue(fn (): bool => $this->selectsAsyncTransport($client, $https))
        );
        $this->assertFalse($inCoroutine, 'the TLS arm keeps https off the async leg even in the admissible loop class');
    }

    /**
     * Acceptance (b): cooperative wait is admissible only inside a coroutine
     * AND on the loop class whose hooks pump the wait spin — and only for
     * URLs the TLS arm clears.
     */
    public function testCooperativeWaitRequiresCoroutineAndSupportingLoop(): void
    {
        $client = new HttpClient(1, allowLoopbackHttp: true);
        $cleartext = 'http://127.0.0.1:9/x';

        $outsideCoroutine = $this->withEventLoop(
            'Workerman\Events\Swoole',
            fn (): bool => $this->selectsAsyncTransport($client, $cleartext)
        );
        $this->assertFalse($outsideCoroutine, 'a bare worker callback cannot pump the wait spin');

        $unclaimedLoop = $this->withEventLoop(
            null,
            fn (): bool => $this->inCoroutineVenue(fn (): bool => $this->selectsAsyncTransport($client, $cleartext))
        );
        $this->assertFalse($unclaimedLoop, 'an unclaimed loop class never hooks the sleep');

        $selectLoop = $this->withEventLoop(
            'Workerman\Events\Select',
            fn (): bool => $this->inCoroutineVenue(fn (): bool => $this->selectsAsyncTransport($client, $cleartext))
        );
        $this->assertFalse($selectLoop, 'plain Select leaves the spin raw — the loop never pumps');

        $swooleCleartext = $this->withEventLoop(
            'Workerman\Events\Swoole',
            fn (): bool => $this->inCoroutineVenue(fn (): bool => $this->selectsAsyncTransport($client, $cleartext))
        );
        $this->assertTrue($swooleCleartext, 'the one admissible venue: coroutine + hooked loop + TLS-cleared URL');

        $mbHttps = 'https://musicbrainz.org/ws/2/recording/1';
        $swooleHttps = $this->withEventLoop(
            'Workerman\Events\Swoole',
            fn (): bool => $this->inCoroutineVenue(fn (): bool => $this->selectsAsyncTransport($client, $mbHttps))
        );
        $this->assertFalse($swooleHttps, 'the estate TLS arm reroutes https to bounded blocking cURL');

        $seam = new HttpClient(1, static fn (array $config): object => new \stdClass());
        $this->assertTrue(
            $this->selectsAsyncTransport($seam, $mbHttps),
            'the scripted seam is a test-only door (M-MUSICBRAINZ-35) on a bare bench'
        );
    }

    /**
     * Acceptance (c): a plain CLI/PHPUnit bench selects blocking for every
     * URL shape even with the resident-client presence double installed.
     */
    public function testPlainCliVenueSelectsBlockingCurl(): void
    {
        $client = new HttpClient(1, allowLoopbackHttp: true);

        $nullLoop = $this->withEventLoop(
            null,
            fn (): array => [
                $this->selectsAsyncTransport($client, 'https://musicbrainz.org/ws/2/recording/1'),
                $this->selectsAsyncTransport($client, 'http://127.0.0.1:9/x'),
            ]
        );
        $this->assertSame([false, false], $nullLoop, 'unclaimed loop on a bare bench holds every dispatch to cURL');

        $fiberLoop = $this->withEventLoop(
            'Workerman\Events\Fiber',
            fn (): bool => $this->selectsAsyncTransport($client, 'http://127.0.0.1:9/x')
        );
        $this->assertFalse($fiberLoop, 'the Fiber adapter hooks Timer::sleep, not this spin\'s raw usleep');
    }

    /**
     * The admissible venue does not merely SELECT the async leg — it dials
     * it. The resident-client double carries no request() method, so a real
     * trip through getAsync on the production object path surfaces as an
     * Error naming that call: the only shape proving the leg reached the
     * library at all.
     */
    public function testAdmissibleVenueActuallyDialsTheAsyncLeg(): void
    {
        $message = $this->withEventLoop(
            'Workerman\Events\Swoole',
            fn (): string => $this->inCoroutineVenue(function (): string {
                $client = new HttpClient(1, allowLoopbackHttp: true);

                try {
                    $response = $client->get('http://127.0.0.1:9/x');

                    return 'no-dial:' . ($response->status ?? 'refused');
                } catch (\Error $error) {
                    return $error->getMessage();
                }
            })
        );

        $this->assertStringContainsString(
            'request',
            $message,
            'the admissible venue must reach the library call'
        );
    }
}
