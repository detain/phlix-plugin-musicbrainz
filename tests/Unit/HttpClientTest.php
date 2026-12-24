<?php

/**
 * HttpClient transport tests — hermetic.
 *
 * Exercises the real blocking cURL transport against a local `php -S`
 * server (tests/Fixture/transport_router.php), never an external host.
 * The two failure legs that deliberately do not reach the local server
 * (unresolvable host, refused connection) fail deterministically offline.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use PHPUnit\Framework\TestCase;
use Phlix\Plugin\MusicBrainz\HttpClient;
use Phlix\Plugin\MusicBrainz\MusicBrainzApi;
use RuntimeException;

/**
 * The venue gate of [phlix-musicbrainz-001] keeps a plain CLI/PHPUnit bench
 * on the blocking cURL transport; these tests drive that transport over a
 * real socket.
 */
final class HttpClientTest extends TestCase
{
    private const ROUTER = __DIR__ . '/../Fixture/transport_router.php';

    /**
     * The `php -S` startup banner, which reports the port the kernel handed
     * to the server's own bind (phlix-musicbrainz-050, see setUpBeforeClass).
     */
    private const STARTED_BANNER = '/Development Server \(http:\/\/127\.0\.0\.1:(\d{1,5})\) started/';

    /** @var resource|false|null */
    private static mixed $serverProcess = null;

    private static int $port = 0;

    private static string $serverLog = '';

    /**
     * phlix-musicbrainz-050: the old shape bound :0 only to LEARN a free
     * port, closed that probe socket, then asked `php -S` to re-bind the
     * same number — a close→re-bind window in which a parallel host could
     * steal the port, surfacing as flaky connection errors mis-diagnosable
     * as code. Here the server process itself binds :0 — the single bind of
     * the listening socket — and the test learns the kernel-assigned port
     * from the startup banner, so no handoff window exists at all.
     */
    public static function setUpBeforeClass(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'mb-transport-');
        if ($log === false) {
            throw new RuntimeException('Could not create the local test server log.');
        }
        self::$serverLog = (string)$log;

        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'a'],
            2 => ['file', self::$serverLog, 'a'],
        ];
        $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:0', self::ROUTER], $descriptors, $pipes);
        if (!is_resource($process)) {
            self::removeServerLog();

            throw new RuntimeException('Could not start the local transport test server.');
        }
        self::$serverProcess = $process;

        $port = 0;
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $banner = @file_get_contents(self::$serverLog);
            if (is_string($banner) && preg_match(self::STARTED_BANNER, $banner, $matches) === 1) {
                $port = (int)$matches[1];
                break;
            }
            $status = proc_get_status($process);
            if ($status['running'] === false) {
                break;
            }
            usleep(20000);
        }
        if ($port <= 0) {
            self::stopServer();
            self::removeServerLog();

            throw new RuntimeException('Local transport test server never reported its bound port.');
        }
        self::$port = $port;

        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($process);
            if ($status['running'] === false) {
                throw new RuntimeException('Local transport test server exited before becoming ready.');
            }
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if (is_resource($socket)) {
                fclose($socket);

                return;
            }
            usleep(50000);
        }

        self::stopServer();
        self::removeServerLog();
        throw new RuntimeException('Local transport test server did not become ready within 5s.');
    }

    public static function tearDownAfterClass(): void
    {
        self::stopServer();
        self::removeServerLog();
    }

    private static function stopServer(): void
    {
        if (is_resource(self::$serverProcess)) {
            proc_terminate(self::$serverProcess);
            proc_close(self::$serverProcess);
        }
        self::$serverProcess = null;
    }

    private static function removeServerLog(): void
    {
        if (self::$serverLog !== '') {
            @unlink(self::$serverLog);
            self::$serverLog = '';
        }
    }

    private static function endpoint(string $path): string
    {
        return 'http://127.0.0.1:' . self::$port . $path;
    }

    /**
     * Silent transport-diagnostic sink: tests that DELIBERATELY kill a
     * transfer assert the failure shape, and the [musicbrainz-008] cause
     * line they fire must not paint error_log (the async suite keeps the
     * same posture — "a silent sink so unrelated cases never touch
     * error_log"). Tests that pin the diagnostic itself pass a recorder.
     */
    private static function silentSink(): callable
    {
        return static function (string $event, array $context): void {
            unset($event, $context);
        };
    }

    public function testConstructorSetsTimeout(): void
    {
        $client = new HttpClient(30, null, null, true);
        $this->assertInstanceOf(HttpClient::class, $client);
    }

    public function testConstructorDefaultTimeout(): void
    {
        $client = new HttpClient(15, null, null, true);
        $this->assertInstanceOf(HttpClient::class, $client);
    }

    public function testGetWithNoQueryParameters(): void
    {
        $client = new HttpClient(10, null, null, true);
        $result = $client->get(self::endpoint('/get'));

        $this->assertSame(200, $result->status);
        $this->assertNotNull($result->body);
        $data = json_decode((string)$result->body, true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('url', $data);
    }

    public function testGetWithQueryParameters(): void
    {
        $client = new HttpClient(10, null, null, true);
        $result = $client->get(self::endpoint('/get'), [], ['foo' => 'bar', 'baz' => 'qux']);

        $this->assertSame(200, $result->status);
        $this->assertNotNull($result->body);
        $data = json_decode((string)$result->body, true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('args', $data);
        $this->assertSame('bar', $data['args']['foo']);
        $this->assertSame('qux', $data['args']['baz']);
    }

    public function testGetWithHeaders(): void
    {
        $client = new HttpClient(10, null, null, true);
        $result = $client->get(self::endpoint('/headers'), [
            'X-Custom-Header' => 'TestValue',
        ]);

        $this->assertSame(200, $result->status);
        $this->assertNotNull($result->body);
        $data = json_decode((string)$result->body, true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('headers', $data);
        $customHeader = null;
        foreach ($data['headers'] as $key => $value) {
            if (strcasecmp((string)$key, 'X-Custom-Header') === 0) {
                $customHeader = $value;
                break;
            }
        }
        $this->assertSame('TestValue', $customHeader);

        // The transport must surface response headers, lower-cased.
        $this->assertArrayHasKey('content-type', $result->headers);
    }

    /**
     * phlix-musicbrainz-035: the blocking leg's header collection is bounded
     * at the boundary. A reply carrying more distinct header names than the
     * cap admits is REFUSED whole (transport-failure shape) rather than
     * silently truncated, and the stored set never grows past the cap.
     */
    public function testHeaderFloodBelowCapIsDeliveredAndAboveCapIsRefused(): void
    {
        $cap = (new \ReflectionClass(HttpClient::class))->getConstant('MAX_RESPONSE_HEADERS');
        $this->assertIsInt($cap);
        $this->assertSame(64, $cap, 'Header-set boundary cap drifted (phlix-musicbrainz-035).');

        $client = new HttpClient(10, null, null, true);

        // Below the cap: every distinct name is retained and the exchange
        // behaves exactly like any normal reply (nothing is dropped).
        $ok = $client->get(self::endpoint('/headers/flood/40'));
        $this->assertSame(200, $ok->status);
        $this->assertSame('flood-body', $ok->body);
        $this->assertSame('"flood"', $ok->etag());
        $this->assertGreaterThanOrEqual(41, count($ok->headers));
        $this->assertLessThanOrEqual($cap, count($ok->headers));

        // Above the cap: refusal, nothing retained. The API layer sees the
        // same shape it already handles for a dead transport.
        $flooded = $client->get(self::endpoint('/headers/flood/2000'));
        $this->assertNull($flooded->status);
        $this->assertNull($flooded->body);
        $this->assertSame([], $flooded->headers);
    }

    /**
     * musicbrainz-010: the blocking leg's header collection is bounded per
     * VALUE, not just by name count. A reply whose single header value
     * exceeds the cap is REFUSED whole (transport-failure shape) rather than
     * stored unbounded or silently clipped, so one chatty endpoint cannot
     * inflate resident memory past the memo accounting above it.
     */
    public function testHeaderValueBelowCapIsDeliveredAndAboveCapIsRefused(): void
    {
        $cap = (new \ReflectionClass(HttpClient::class))->getConstant('MAX_RESPONSE_HEADER_VALUE_BYTES');
        $this->assertIsInt($cap);
        $this->assertSame(8192, $cap, 'Header-value boundary cap drifted (musicbrainz-010).');

        $client = new HttpClient(10, null, null, true);

        // Below the cap: the oversized-but-legal value is retained verbatim
        // and the exchange behaves like any normal reply.
        $ok = $client->get(self::endpoint('/headers/value/4096'));
        $this->assertSame(200, $ok->status);
        $this->assertSame('value-body', $ok->body);
        $this->assertSame('"valued"', $ok->etag());
        $this->assertArrayHasKey('x-big', $ok->headers);
        $this->assertSame(4096, strlen($ok->headers['x-big']));

        // Above the cap: refusal, nothing retained — the same transport-
        // failure shape the API layer already handles.
        $bloated = $client->get(self::endpoint('/headers/value/20000'));
        $this->assertNull($bloated->status);
        $this->assertNull($bloated->body);
        $this->assertSame([], $bloated->headers);
    }

    public function testGetReturnsNullOn404(): void
    {
        $client = new HttpClient(10, null, null, true);
        $result = $client->get(self::endpoint('/status/404'));

        $this->assertSame(404, $result->status);
        $this->assertNull($result->body);
    }

    public function testGetReturnsNullOn500(): void
    {
        $client = new HttpClient(10, null, null, true);
        $result = $client->get(self::endpoint('/status/500'));

        $this->assertSame(500, $result->status);
        $this->assertNull($result->body);
    }

    public function testEtagSurfacedAndConditionalGetReturns304(): void
    {
        $client = new HttpClient(10, null, null, true);
        $result = $client->get(self::endpoint('/etag'));

        $this->assertSame(200, $result->status);
        $this->assertSame('etag-body', $result->body);
        $this->assertSame('"v1"', $result->etag());

        $conditional = $client->get(self::endpoint('/etag'), ['If-None-Match' => '"v1"']);
        $this->assertSame(304, $conditional->status);
        $this->assertEmpty($conditional->body);
    }

    public function testFileUrlIsRejectedByProtocolPinning(): void
    {
        $client = new HttpClient(5, null, null, true);
        $result = $client->get('file:///etc/passwd');

        $this->assertNull($result->status);
        $this->assertNull($result->body);
        $this->assertFalse($result->ok());
    }

    public function testGetReturnsNullForUnresolvableHost(): void
    {
        $client = new HttpClient(5, null, null, true, self::silentSink());
        $result = $client->get('https://this-domain-does-not-exist-12345.com/');

        $this->assertNull($result->status);
        $this->assertNull($result->body);
    }

    public function testGetReturnsNullOnConnectionRefused(): void
    {
        $client = new HttpClient(5, null, null, true, self::silentSink());
        $result = $client->get('http://127.0.0.1:59999/');

        $this->assertNull($result->status);
        $this->assertNull($result->body);
    }

    public function testTransportSurfacesRedirectWhenAutoFollowIsDisabled(): void
    {
        // The cover-art walk asks for this fence: a 3xx must come back as a
        // completed exchange carrying its Location, never be silently
        // followed inside the transport.
        $client = new HttpClient(10, null, null, true);
        $result = $client->get(self::endpoint('/redirect'), [], [], ['followRedirects' => false]);

        $this->assertSame(302, $result->status);
        $this->assertFalse($result->ok());
        $this->assertSame('/final', $result->headers['location'] ?? null);
    }

    public function testDefaultAutoFollowRefusesPlainHttpRedirectTarget(): void
    {
        // CURLINFO-free proof that redirected-to protocols are pinned to
        // HTTPS: on this http fixture the follow attempt must ABORT at the
        // redirect hop (the 302 code survives as the last received one and
        // the /final body is never delivered).
        $client = new HttpClient(10, null, null, true);
        $result = $client->get(self::endpoint('/redirect'));

        $this->assertSame(302, $result->status);
        $this->assertNotSame('final-body', $result->body);
    }

    /**
     * [S-mb-020 / musicbrainz-033] One Location grammar for both walks: the
     * shared resolver is the single scheme declaration. Absolute URLs pass
     * through (the CALLER's fence decides schemes — the walk re-gates every
     * hop through isAllowedTarget, the cover-art walk through its trust
     * gate); protocol-relative inherit the base scheme; path-absolute
     * inherit scheme+authority; path-relative, scheme-without-authority
     * (mailto:) and unparseable bases resolve to null — never dialed raw.
     */
    public function testSharedResolverDeclaresTheGrammarOnce(): void
    {
        $base = 'https://coverartarchive.org/release/mbid-1/image.bin';

        $this->assertSame(
            'https://other.example/x',
            HttpClient::resolveLocation($base, 'https://other.example/x'),
            'Absolute passes through — scheme policy is the fence above.'
        );
        $this->assertSame(
            'file:///etc/passwd',
            HttpClient::resolveLocation($base, 'file:///etc/passwd'),
            'Even file: resolves as absolute: the refusal is the fence job, pinned end-to-end below.'
        );
        $this->assertSame(
            'https://other.example/x',
            HttpClient::resolveLocation($base, '//other.example/x')
        );
        $this->assertSame(
            'https://coverartarchive.org/z',
            HttpClient::resolveLocation($base, '/z')
        );
        $this->assertNull(HttpClient::resolveLocation($base, 'thumb.jpg'), 'Path-relative is refused, not guessed.');
        $this->assertNull(HttpClient::resolveLocation($base, 'mailto:a@b.example'), 'A scheme with no // authority never resolves.');
        $this->assertNull(HttpClient::resolveLocation('not a url', '/z'), 'An unparseable base resolves nothing.');
    }

    /**
     * [S-mb-020 / musicbrainz-033] End-to-end: a file: Location is refused
     * by the JSON walk's own fence — the 3xx comes back undialed (no passwd
     * bytes can ride the body of the reply).
     */
    public function testWalkRefusesFileSchemeHop(): void
    {
        $client = new HttpClient(10, null, null, true);
        $result = $client->get(self::endpoint('/redirect-file'));

        $this->assertSame(302, $result->status, 'The refused hop hands the completed 3xx back.');
        $this->assertSame('file:///etc/passwd', $result->headers['location'] ?? null);
        $this->assertSame('', $result->body, 'A file: hop must never be dialed.');
    }

    /**
     * [S-mb-020 / musicbrainz-039] CRLF belt mutation probe: a planted line
     * break in a header VALUE throws instead of reaching the wire — one
     * embedded CRLF in CURLOPT_HTTPHEADER is the request-splitting
     * primitive.
     */
    public function testBuildHeadersRefusesCrlfInValue(): void
    {
        $build = new \ReflectionMethod(HttpClient::class, 'buildHeaders');
        $transport = new HttpClient(5);

        $this->expectException(RuntimeException::class);
        $build->invoke($transport, ['X-Test' => "ok\r\nInjected: yes"]);
    }

    public function testBuildHeadersRefusesLoneLfInName(): void
    {
        $build = new \ReflectionMethod(HttpClient::class, 'buildHeaders');
        $transport = new HttpClient(5);

        $this->expectException(RuntimeException::class);
        $build->invoke($transport, ["Bad\rName" => 'x']);
    }

    public function testBuildHeadersPassesCleanHeaders(): void
    {
        $build = new \ReflectionMethod(HttpClient::class, 'buildHeaders');
        $transport = new HttpClient(5);

        $this->assertSame(
            ['User-Agent: phlix-test/1.0'],
            $build->invoke($transport, ['User-Agent' => 'phlix-test/1.0'])
        );
    }

    public function testFenceHonoringTransportNeverDialsTheRedirectTargetItself(): void
    {
        // Single-mutant pin for the fence itself (muD: FOLLOWLOCATION forced
        // true). An https Location on a dead loopback port is deliberately
        // chosen where the REDIR_PROTOCOLS floor cannot mask the fault — the
        // floor PERMITS https redirects, so a transport that stopped
        // honoring followRedirects=false actually dials it. Measured both
        // ways in this environment: honoring returns the completed 3xx with
        // its own (empty) body; dialing fails the connect and libcurl still
        // reports the first hop's 302 — the status alone would survive the
        // fault, but the destroyed transfer shows exactly in the body
        // (string "" vs null). The cover-art walk consumes the completed
        // 302 to re-gate the hop itself.
        $client = new HttpClient(10, null, null, true);
        $result = $client->get(
            self::endpoint('/redirect-dead-https'),
            [],
            [],
            ['followRedirects' => false]
        );

        $this->assertSame(302, $result->status, 'The fence must hand the 3xx back.');
        $this->assertSame('https://127.0.0.1:1/x', $result->headers['location'] ?? null);
        $this->assertSame(
            '',
            $result->body,
            'The 3xx exchange must COMPLETE — a null body here means the transport dialed the target itself.'
        );
    }

    public function testMaxResponseBytesAbortsBeforeBufferingTheBody(): void
    {
        $client = new HttpClient(10, null, null, true);
        $result = $client->get(self::endpoint('/bytes/262144'), [], [], ['maxResponseBytes' => 4096]);

        $this->assertTrue($result->isTooLarge(), 'A declared body past the byte budget must abort pre-buffer.');
        $this->assertNull($result->body);
    }

    public function testBodyWithinByteBudgetIsDeliveredIntact(): void
    {
        $client = new HttpClient(10, null, null, true);
        $result = $client->get(self::endpoint('/bytes/2048'), [], [], ['maxResponseBytes' => 4096]);

        $this->assertSame(200, $result->status);
        $this->assertSame(2048, strlen((string)$result->body));
    }

    /**
     * Transport trust gate, archive.org leg (phlix-musicbrainz-002): the
     * host is admitted ONLY on the /download/mbid-* item shape, initial dial
     * and redirect hop alike. Exact-host and true-subdomain; lookalikes and
     * every other path refuse. This is the COARSE law — a path merely in the
     * mbid tree passes it, and which release that tree may be is decided by
     * the API layer's cover-art gate (pinned in MusicBrainzApiImageTrustTest
     * and MusicBrainzApiImageRedirectWalkTest). Driven through reflection
     * because isAllowedTarget is the transport's private parse step.
     */
    public function testArchiveOrgIsAdmittedOnlyOnItemDownloadShape(): void
    {
        $gate = new \ReflectionMethod(HttpClient::class, 'isAllowedTarget');
        $transport = new HttpClient(5);

        $mbidItem = 'https://archive.org/download/mbid-0a0b0c0d-0e0f-40a1-8b2c-3d4e5f607182/'
            . 'mbid-0a0b0c0d-0e0f-40a1-8b2c-3d4e5f607182_12345678_250.jpg';

        $refusals = [
            'bare host root' => 'https://archive.org/',
            'other namespace' => 'https://archive.org/details/some-book',
            'non-item download path' => 'https://archive.org/download/other-item/y.jpg',
            'lookalike suffix' => 'https://archive.org.evil.example/download/mbid-x/y.jpg',
            'foreign host, mbid-shaped path' => 'https://evil.com/download/mbid-x/y.jpg',
            'scheme downgrade' => 'http://archive.org/download/mbid-x/y.jpg',
            'userinfo smuggle' => 'https://ops@archive.org/download/mbid-x/y.jpg',
            // [S-mb-021 / r1-major] The coarse promise is about the path the
            // socket NAMES, and libcurl removes dot segments before the
            // request line goes out: this shape matched the /download/mbid-*
            // prefix as raw text while the server received /services/x.jpg.
            'dot-segment escape (coarse law)'
                => 'https://archive.org/download/mbid-x/../../services/x.jpg',
            'percent-folded dot-segment escape (coarse law)'
                => 'https://archive.org/download/mbid-x/%2e%2e/%2e%2e/services/x.jpg',
        ];

        foreach ([false, true] as $isHop) {
            $posture = $isHop ? 'as a redirect hop' : 'as an initial dial';

            $this->assertTrue(
                $gate->invoke($transport, $mbidItem, $isHop),
                "The mbid item path is trusted {$posture}."
            );
            $this->assertTrue(
                $gate->invoke($transport, 'https://beije.us.archive.org/download/mbid-x/y.jpg', $isHop),
                "A true archive.org subdomain on the item shape is trusted {$posture}."
            );
            $this->assertTrue(
                $gate->invoke($transport, 'https://archive.org/download/MBID-X/y.jpg', $isHop),
                "The prefix match is case-insensitive {$posture}."
            );

            foreach ($refusals as $label => $refuse) {
                $this->assertFalse(
                    $gate->invoke($transport, $refuse, $isHop),
                    "archive.org {$label} must stay outside the transport trust {$posture}."
                );
            }
        }
    }

    /**
     * [S-mb-021 / phlix-musicbrainz-032] The bound arm of the same leg: once
     * a caller names the release, the coarse shape law tightens to an
     * identity law — only THAT release's item directory is dialable. A
     * foreign mbid item, which the coarse law above admits, must refuse;
     * and a malformed binding must bind nothing (the option only ever
     * tightens, never opens or closes the fence).
     */
    public function testBoundArchiveOrgLegAdmitsOnlyTheRequestedReleaseItem(): void
    {
        $gate = new \ReflectionMethod(HttpClient::class, 'isAllowedTarget');
        $transport = new HttpClient(5);

        $bound = '0a0b0c0d-0e0f-40a1-8b2c-3d4e5f607182';
        $foreign = 'f1409172-1d05-42d5-83ea-f703bb3beedb';

        $admitted = [
            'the bound item, apex host'
                => 'https://archive.org/download/mbid-' . $bound . '/image.bin',
            'the bound item, data-node subdomain'
                => 'https://beije.us.archive.org/download/mbid-' . $bound . '/image.bin',
            'the bound item, uppercase spelling'
                => 'https://archive.org/download/mbid-' . strtoupper($bound) . '/image.bin',
            'a nested file under the bound item'
                => 'https://archive.org/download/mbid-' . $bound . '/sub/dir/x.jpg',
        ];
        $refused = [
            'another release\'s item'
                => 'https://archive.org/download/mbid-' . $foreign . '/image.bin',
            'the bare bound item root'
                => 'https://archive.org/download/mbid-' . $bound,
            'outside the item tree'
                => 'https://archive.org/details/some-book/image.bin',
            'a prefix-superset lookalike item'
                => 'https://archive.org/download/mbid-' . $bound . 'deadbeef/image.bin',
            // [S-mb-021 / r1-major] The identity law's escape class: a path
            // that BEGINS inside the bound item but carries a dot segment
            // names the bound directory to the fence and a foreign item to
            // the wire once libcurl folds the segment out. The verdict
            // proved both of these returned true under a binding at r1.
            'dot-segment hop to a foreign item'
                => 'https://archive.org/download/mbid-' . $bound . '/../mbid-' . $foreign . '/x.jpg',
            'dot-segment escape to another namespace'
                => 'https://archive.org/download/mbid-' . $bound . '/../../services/x.jpg',
            'percent-encoded dot-segment hop to a foreign item'
                => 'https://archive.org/download/mbid-' . $bound . '/%2e%2e/mbid-' . $foreign . '/x.jpg',
            'single-dot segment under the bound item'
                => 'https://archive.org/download/mbid-' . $bound . '/./x.jpg',
        ];

        foreach ([false, true] as $isHop) {
            $posture = $isHop ? 'as a redirect hop' : 'as an initial dial';

            foreach ($admitted as $url) {
                $this->assertTrue(
                    $gate->invoke($transport, $url, $isHop, $bound),
                    "The bound release item is trusted {$posture}."
                );
            }

            foreach ($refused as $label => $url) {
                $this->assertFalse(
                    $gate->invoke($transport, $url, $isHop, $bound),
                    "Bound leg {$label} must stay outside the transport trust {$posture}."
                );
            }
        }

        // Defence-in-depth at the fence itself: a malformed MBID handed
        // straight to isAllowedTarget() matches NOTHING — no item prefix is
        // ever built out of junk. The option bag is read through
        // archiveOrgBinding(), which treats a malformed value as ABSENT so a
        // caller's typo can never silently open the fence; that degradation
        // is pinned end-to-end in HttpClientAsyncWaitTest.
        $this->assertFalse(
            $gate->invoke($transport, 'https://archive.org/download/mbid-' . $bound . '/y.jpg', true, 'nope'),
            'A malformed MBID must never build an item prefix.'
        );
    }

    /**
     * The one grammar law (phlix-musicbrainz-032): the item-directory
     * predicate the transport fence composes is the same one the API's
     * cover-art gate folds onto, and the MBID grammar is declared once —
     * MusicBrainzApi::MBID_PATTERN IS HttpClient::MBID_PATTERN.
     */
    public function testItemDirectoryPredicateIsSharedAndExact(): void
    {
        $mbid = '0a0b0c0d-0e0f-40a1-8b2c-3d4e5f607182';

        $this->assertSame(HttpClient::MBID_PATTERN, MusicBrainzApi::MBID_PATTERN);

        $this->assertTrue(
            HttpClient::pathIsArchiveOrgItemOf('/download/mbid-' . $mbid . '/image.bin', $mbid)
        );
        $this->assertTrue(
            HttpClient::pathIsArchiveOrgItemOf(
                strtolower('/download/mbid-' . strtoupper($mbid) . '/x'),
                $mbid
            ),
            'The match is case-insensitive: both fences fold the path case before calling.'
        );
        $this->assertFalse(
            HttpClient::pathIsArchiveOrgItemOf('/download/mbid-' . $mbid, $mbid),
            'The bare item root is not a file under the item directory.'
        );
        $this->assertFalse(
            HttpClient::pathIsArchiveOrgItemOf('/download/mbid-deadbeef/image.bin', $mbid)
        );
        $this->assertFalse(
            HttpClient::pathIsArchiveOrgItemOf('/details/x', $mbid)
        );
        $this->assertFalse(
            HttpClient::pathIsArchiveOrgItemOf('/download/mbid-' . $mbid . '/x', 'junk'),
            'A malformed MBID matches nothing — no prefix is built out of junk.'
        );

        // [S-mb-021 / r1-major] The foldable-string veto is part of the
        // shared predicate itself, so the transport fence AND the cover-art
        // gate refuse a dot-segment path through the one declaration.
        $this->assertFalse(
            HttpClient::pathIsArchiveOrgItemOf('/download/mbid-' . $mbid . '/../mbid-deadbeef/x', $mbid),
            'A dot-segment path escapes the bound item on the wire; refuse.'
        );
        $this->assertFalse(
            HttpClient::pathIsArchiveOrgItemOf('/download/mbid-' . $mbid . '/%2e%2e/mbid-deadbeef/x', $mbid),
            'A percent-encoded dot segment folds to the same escape; refuse.'
        );
        $this->assertTrue(
            HttpClient::pathIsLiteral('/download/mbid-' . $mbid . '/x..y.jpg'),
            'A dot inside a segment is not a dot SEGMENT — ordinary file names still pass.'
        );
        $this->assertTrue(
            HttpClient::pathIsLiteral('/download/mbid-x.../y'),
            'The refusal is per-segment: "..." is a literal segment, not a fold.'
        );
        $this->assertFalse(
            HttpClient::pathIsLiteral('/download/mbid-x/./y'),
            'A lone "." segment is a dot segment too: the wire string would differ.'
        );
    }

    /**
     * The gate is load-bearing before any socket work: a foreign host that
     * mimics the archive.org mbid item path yields the failure response
     * without a trusted dial. The .invalid TLD (RFC 6761, reserved — never
     * resolvable) keeps this hermetic on the off chance the gate leg were
     * ever weakened: refusal or dead DNS, no external contact either way.
     */
    /**
     * The shared probe list (S-musicbrainz-11): ONE table feeding both
     * host fences. Cover-art-domain probes (both fences trust
     * coverartarchive.org) plus the off-trust port case; every row's
     * expected answer is identical for the transport's isAllowedTarget()
     * and the API's isSafeCoverArtUrl(). MusicBrainzApiImageTrustTest
     * iterates THIS constant through its own fence, so "the two fences
     * accept/reject identically" is pinned against a single list instead
     * of two copies that could drift. The glued-suffix rows (no dot before
     * the trusted apex) carry the tooth on the dot-boundary arm of
     * HttpClient::hostMatchesTrustedDomain(): a dotless str_ends_with
     * regression would accept them, and the mbid-shaped path on the
     * archive.org row is what makes the transport fence — not just the
     * cover-art gate — reach its suffix test.
     *
     * @var list<array{0: string, 1: bool}>
     */
    public const FENCE_PROBE_CASES = [
        ['https://evil.com\\.coverartarchive.org/img', false],
        ['https://x@coverartarchive.org/img', false],
        ['https://musicbrainz.org:25/ws/2', false],
        ['https://coverartarchive.org:80/img', false],
        ['https://.coverartarchive.org/img', false],
        ['https://coverartarchive..org/img', false],
        ['https:///img', false],
        ['https://evilcoverartarchive.org/img', false],
        ['https://notarchive.org/download/mbid-x/y', false],
        ['https://coverartarchive.org/img', true],
        ['https://coverartarchive.org:443/img', true],
        ['https://covers.coverartarchive.org/img', true],
        ['https://COVERARTARCHIVE.ORG/img', true],
    ];

    /**
     * S-musicbrainz-11 (phlix-musicbrainz-012/033/034), transport fence:
     * canonical hosts — port absent or pinned to 443 — pass; the
     * backslash-authority suffix, the userinfo smuggle, the off-port
     * dials, and the empty/double-label garbage all refuse BEFORE any
     * suffix comparison runs. Both postures (initial dial and hop).
     */
    public function testTransportFenceOnSharedProbeList(): void
    {
        $gate = new \ReflectionMethod(HttpClient::class, 'isAllowedTarget');
        $transport = new HttpClient(5);

        foreach (self::FENCE_PROBE_CASES as [$url, $expected]) {
            foreach ([false, true] as $isHop) {
                $this->assertSame(
                    $expected,
                    $gate->invoke($transport, $url, $isHop),
                    'Transport fence must answer ' . $url . ' (hop=' . var_export($isHop, true)
                        . ') as ' . var_export($expected, true) . '.'
                );
            }
        }
    }

    public function testForeignHostOnMbidShapedPathIsRefusedWithoutDialing(): void
    {
        $result = (new HttpClient(5))->get('https://evil.example.invalid/download/mbid-0a0b/y.jpg');

        $this->assertFalse($result->ok());
        $this->assertNull($result->status);
        $this->assertNull($result->body);
    }

    /**
     * musicbrainz-008 (RETURNTRANSFER mode, no byte budget): a transfer that
     * dies AFTER the status line has been read used to surface as
     * `HttpResponse(200, null)` whose `ok()` reads TRUE — a silent per-item
     * enrichment failure with no log line. The /truncated fixture announces a
     * 100 KB body and delivers 22 bytes before EOF, so libcurl aborts with
     * CURLE_PARTIAL_FILE while httpCode is already 200. The post-exec
     * curl_errno check must classify that as a transport failure regardless of
     * the httpCode: status null, body null, ok() false.
     */
    public function testMidTransferDeathIsATransportFailureNotAFalseSuccess(): void
    {
        $client = new HttpClient(10, null, null, true, self::silentSink());
        $result = $client->get(self::endpoint('/truncated'));

        $this->assertNull(
            $result->status,
            'A nonzero curl_errno must force the transport-failure shape regardless of httpCode.'
        );
        $this->assertNull($result->body, 'A dead transfer never carries a body.');
        $this->assertFalse($result->ok(), 'ok() must never be TRUE for a transfer that never completed.');
    }

    /**
     * musicbrainz-008 (WRITEFUNCTION mode, byte budget above the delivered
     * fragment): the image legs accumulate chunks through the write callback.
     * Before the fix, the partial buffer rode back as a COMPLETE 200 — a
     * truncated cover body persisted as if intact. Here the budget (200 KB)
     * admits the whole 22-byte fragment, so the deliberate too-large abort
     * does NOT fire; the transfer then dies CURLE_PARTIAL_FILE, and the errno
     * law must still refuse it — the partial body is never returned as a
     * complete exchange.
     */
    public function testPartialWriteFunctionBodyNeverReturnedAsCompleteResponse(): void
    {
        $client = new HttpClient(10, null, null, true, self::silentSink());
        $result = $client->get(self::endpoint('/truncated'), [], [], ['maxResponseBytes' => 200000]);

        $this->assertNull(
            $result->status,
            'A mid-transfer death under the byte budget must not complete as a 200.'
        );
        $this->assertNull($result->body, 'The partially delivered buffer must never be handed back.');
        $this->assertFalse($result->isTooLarge(), 'This is a transport death, not our own size refusal.');
    }

    /**
     * musicbrainz-008 symmetry: the blocking leg now emits the transport-cause
     * diagnostic the async leg already carries [phlix-musicbrainz-051] — the
     * generic status===null reading upstream can never recover WHICH failure
     * fired. The cause identity is the cURL error number, surfaced on the
     * shared diagnostic sink exactly as the async error arrival is.
     */
    public function testBlockingTransportErrorSurfacesCauseDiagnostic(): void
    {
        $records = [];
        $sink = static function (string $event, array $context) use (&$records): void {
            $records[] = ['event' => $event, 'context' => $context];
        };

        $client = new HttpClient(10, null, null, true, $sink);
        $result = $client->get(self::endpoint('/truncated'));

        $this->assertNull($result->status);
        $this->assertCount(1, $records, 'The blocking leg reports the transport death exactly once.');
        $this->assertSame('MusicBrainz: blocking transport error', $records[0]['event']);
        $this->assertMatchesRegularExpression(
            '/\Acurl_errno:[1-9][0-9]*\z/',
            $records[0]['context']['cause'],
            'The cause identity must be a NONZERO cURL error number (the transport knows which failure fired).'
        );
        $this->assertNotSame('', $records[0]['context']['error'], 'The cURL error message rides the diagnostic line.');
        $this->assertStringContainsString(
            '/truncated',
            $records[0]['context']['target'],
            'The scrubbed dial target rides the diagnostic line, as on the async leg.'
        );
    }

    /**
     * Hand the exact option array the blocking leg installs to curl_setopt_array
     * to the capture seam. The fence lives in get(), not getBlocking(), so a
     * loopback target reaches the capture leg under EITHER posture; the
     * production-posture dial then self-refuses on PROTOCOLS, which is fine —
     * the assertions read back what was installed, never the transfer result.
     * A silent transport sink keeps the deliberate off-posture refusal from
     * writing to error_log.
     *
     * @return array<int|string, mixed>
     */
    private function captureBlockingOptions(bool $allowLoopbackHttp): array
    {
        $captured = null;
        $silent = static function (string $event, array $context): void {
            unset($event, $context);
        };

        $client = new HttpClient(10, null, null, $allowLoopbackHttp, $silent);
        $client->setBlockingOptionsSinkForTesting(static function (array $options) use (&$captured): void {
            $captured = $options;
        });

        $getBlocking = new \ReflectionMethod(HttpClient::class, 'getBlocking');
        $getBlocking->invoke($client, self::endpoint('/get'), [], []);

        $this->assertIsArray($captured, 'The blocking leg must hand its option map to the capture seam.');

        return $captured;
    }

    /**
     * S-mb-008 transport-hardening floor [musicbrainz-013/-024/-029/-030]:
     * the blocking leg installs a signal-safe posture, a bounded connect
     * timeout separate from the total transfer timeout, an explicit TLS 1.2
     * floor, and a deterministic direct-dial proxy posture. None of these is
     * observable over a local socket, so they are pinned by reading back the
     * installed options. The existing MBS-17 verify trio is re-asserted here
     * so the whole hardening floor lives in one mutation-toothed capture.
     */
    public function testBlockingLegInstallsTheTransportHardeningFloor(): void
    {
        $connectBound = (new \ReflectionClass(HttpClient::class))->getConstant('CONNECT_TIMEOUT_SECONDS');
        $this->assertSame(5, $connectBound, 'Connect-timeout bound drifted (musicbrainz-024).');

        $options = $this->captureBlockingOptions(false);

        $this->assertTrue($options[CURLOPT_NOSIGNAL] ?? null, 'libcurl must not re-arrange worker signals (musicbrainz-013).');
        $this->assertSame(
            $connectBound,
            $options[CURLOPT_CONNECTTIMEOUT] ?? null,
            'The connect phase gets its own bound (musicbrainz-024).'
        );
        $this->assertSame(
            CURL_SSLVERSION_TLSv1_2,
            $options[CURLOPT_SSLVERSION] ?? null,
            'TLS 1.2 floor is installed (musicbrainz-029).'
        );
        $this->assertArrayHasKey(CURLOPT_PROXY, $options, 'Proxy posture must be explicit, not env-inherited.');
        $this->assertSame('', $options[CURLOPT_PROXY], 'Both legs dial direct — a blank proxy declines the environment (musicbrainz-030).');
        $this->assertTrue($options[CURLOPT_SSL_VERIFYPEER] ?? false, 'MBS-17 chain verification stays asserted.');
        $this->assertSame(2, $options[CURLOPT_SSL_VERIFYHOST] ?? null, 'MBS-17 name verification stays asserted.');
    }

    /**
     * musicbrainz-034: the cleartext-HTTP protocol bit exists ONLY for the
     * loopback-fixture seam. Under production posture (allowLoopbackHttp
     * false) the installed PROTOCOLS admits HTTPS alone — matching the
     * trust fence one layer up instead of allowing the very scheme the
     * security story forbids. The REDIR_PROTOCOLS floor is HTTPS-only in both
     * postures: a network-supplied Location may never downgrade the exchange.
     */
    public function testHttpProtocolBitIsScopedToTheLoopbackSeam(): void
    {
        $production = $this->captureBlockingOptions(false);
        $this->assertSame(
            CURLPROTO_HTTPS,
            $production[CURLOPT_PROTOCOLS] ?? null,
            'Production posture must not admit cleartext HTTP at the protocol layer (musicbrainz-034).'
        );
        $this->assertSame(
            CURLPROTO_HTTPS,
            $production[CURLOPT_REDIR_PROTOCOLS] ?? null,
            'Redirect targets stay HTTPS-pinned in production.'
        );

        $fixture = $this->captureBlockingOptions(true);
        $this->assertSame(
            CURLPROTO_HTTPS | CURLPROTO_HTTP,
            $fixture[CURLOPT_PROTOCOLS] ?? null,
            'Only the loopback-fixture seam admits the HTTP bit, so the php -S legs can dial.'
        );
        $this->assertSame(
            CURLPROTO_HTTPS,
            $fixture[CURLOPT_REDIR_PROTOCOLS] ?? null,
            'Even the fixture posture never follows a redirect into cleartext.'
        );
    }

    /**
     * [S-mb-016 / musicbrainz-035] Hand the blocking leg a byte budget and
     * return the exact CURLOPT_WRITEFUNCTION it installs, read back through
     * the S-mb-008 capture seam. Production posture (allowLoopbackHttp
     * false): the dial then self-refuses on PROTOCOLS before any byte
     * arrives, so the captured callback stays at its empty-buffer start —
     * every chunk fed to it below is the test's own. A fresh client (and a
     * fresh closure) per call: the callback accumulates into getBlocking's
     * by-reference $body, so one closure cannot answer independent sizes.
     *
     * @return (callable(mixed, string): int)|null
     */
    private function captureBlockingWriteFunction(int $budget): ?callable
    {
        $captured = null;
        $silent = static function (string $event, array $context): void {
            unset($event, $context);
        };

        $client = new HttpClient(10, null, null, false, $silent);
        $client->setBlockingOptionsSinkForTesting(static function (array $options) use (&$captured): void {
            $captured = $options;
        });

        $getBlocking = new \ReflectionMethod(HttpClient::class, 'getBlocking');
        $getBlocking->invoke($client, self::endpoint('/get'), [], ['maxResponseBytes' => $budget]);

        $this->assertIsArray($captured, 'The budgeted blocking dial must hand its option map to the capture seam.');

        $write = $captured[CURLOPT_WRITEFUNCTION] ?? null;

        return is_callable($write) ? $write : null;
    }

    /**
     * [S-mb-016 / musicbrainz-035] The coupling pin, by name: the async leg
     * has no pre-buffer abort — its size gate is the overBudget() refusal in
     * the success callback — and what the resident venue actually leans on
     * for mid-transfer enforcement is the blocking leg's WRITEFUNCTION abort
     * (the async arm is structurally dead for https under the Swoole loop,
     * [phlix-musicbrainz-001]). The finding recorded that shared budget law
     * as ACCIDENTAL coupling nothing pinned; here the two legs' refusals are
     * set side by side on identical inputs: a delivered body of N bytes
     * against a budget of B must be ACCEPTED by the write callback (it
     * returns the chunk length, so libcurl keeps transferring) and read as
     * within-budget by overBudget() exactly when N <= B, and ABORTED (short
     * return — curl's WRITEFUNCTION abort) / refused exactly when N > B.
     * A comparison drift on either leg (>= for >, an off-by-one) reddens it
     * against the other.
     */
    public function testAsyncOverBudgetRefusalIsCoupledToTheBlockingWriteFunctionAbort(): void
    {
        $budget = 4096;
        $overBudget = new \ReflectionMethod(HttpClient::class, 'overBudget');

        foreach ([1, $budget - 1, $budget, $budget + 1, 2 * $budget] as $size) {
            $write = $this->captureBlockingWriteFunction($budget);
            $this->assertNotNull(
                $write,
                'A budgeted blocking dial must install the CURLOPT_WRITEFUNCTION abort.'
            );

            $body = str_repeat('x', $size);
            $blockingAccepts = $write(null, $body) === strlen($body);
            $asyncAccepts = !((bool) $overBudget->invoke(null, null, $body, $budget));
            $expected = $size <= $budget;

            $this->assertSame(
                $expected,
                $blockingAccepts,
                "The blocking WRITEFUNCTION must accept exactly up to the budget ({$size} bytes against {$budget})."
            );
            $this->assertSame(
                $expected,
                $asyncAccepts,
                "The async overBudget() body arm must refuse exactly past the same bound ({$size} bytes against {$budget}) — one budget law, both legs (musicbrainz-035)."
            );
        }
    }

    public function testGetReturnsNullOnTimeout(): void
    {
        // Declared last: the single-threaded built-in server spends the
        // router's 2s sleep finishing this request; nothing queues behind it.
        $client = new HttpClient(1, null, null, true, self::silentSink());
        $result = $client->get(self::endpoint('/delay/2'));

        $this->assertNull($result->status);
        $this->assertNull($result->body);
    }
}
