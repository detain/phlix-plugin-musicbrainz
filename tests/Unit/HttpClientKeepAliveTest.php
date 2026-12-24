<?php

/**
 * Blocking-leg connection reuse and encoding negotiation — hermetic.
 *
 * [musicbrainz-042 / S-mb-025] The finding: the blocking leg built a fresh
 * cURL handle per call, so every exchange paid a full TCP+TLS handshake while
 * the keep-alive law lived in a docblock on the async memo — the arm that is
 * structurally dead for production https [phlix-musicbrainz-001]. These tests
 * drive the leg over a real keep-alive server (tests/Fixture/
 * keepalive_router.php) and read reuse off the SERVER SIDE: each reply carries
 * the index of the TCP connection that served it and this connection's request
 * counter, so "one handshake, N requests" is observed, not inferred.
 *
 * Why not a wall-clock smoke: the seat's acceptance named total wall time, but
 * a timing assertion on a loaded bench proves nothing about handshakes — the
 * same law the cooperative wait's deadline pin follows (only the clock the loop
 * reads can prove a give-up, never scheduling headroom; see
 * HttpClient::$asyncWaitClock). The connection index is the direct witness and
 * it is deterministic. The fixture exists because `php -S` closes the socket
 * after every reply and so cannot show reuse at all (measured:
 * CURLINFO_NUM_CONNECTS is 1 on every request against it, reuse or not) — and
 * because a `php -S` router script is executed per request, it could not hold
 * a listening socket even if it wanted to. The fixture is therefore a plain
 * long-lived PHP process, not a built-in server.
 *
 * Connection numbers are GLOBAL to the fixture (every test opens its own
 * client, hence its own first connection), so the assertions below compare
 * connection identities within one test and lean on the per-connection request
 * counter for the reuse law — never on an absolute connection number.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use PHPUnit\Framework\TestCase;
use Phlix\Plugin\MusicBrainz\HttpClient;
use RuntimeException;

final class HttpClientKeepAliveTest extends TestCase
{
    private const ROUTER = __DIR__ . '/../Fixture/keepalive_router.php';

    /**
     * The fixture's own stderr line reporting the kernel-assigned port of its
     * single bind (the phlix-musicbrainz-050 discipline: the server binds :0
     * itself and the test learns the port from the banner — no close→re-bind
     * handoff window).
     */
    private const PORT_BANNER = '/\APORT (\d{1,5})$/m';

    /** The /gzip leg's plain payload, repeated to the fixture's own count. */
    private const GZIP_UNIT = 'musicbrainz-shaped-json ';

    private const GZIP_REPEATS = 200;

    /** @var resource|false|null */
    private static mixed $serverProcess = null;

    private static int $port = 0;

    private static string $serverLog = '';

    public static function setUpBeforeClass(): void
    {
        [$process, $port, $log] = self::startFixture();
        self::$serverProcess = $process;
        self::$port = $port;
        self::$serverLog = $log;
    }

    public static function tearDownAfterClass(): void
    {
        self::stopServer();
        self::removeServerLog();
    }

    /**
     * Launch one keep-alive fixture and wait for it to report its bound port
     * and accept a connection. Shared by the class-level server and by the
     * two-origin test, which needs a SECOND server because two ports on one
     * address are two origins — and no second address is guaranteed routable
     * on this plate.
     *
     * @return array{0: resource, 1: int, 2: string}
     */
    private static function startFixture(): array
    {
        $log = tempnam(sys_get_temp_dir(), 'mb-keepalive-');
        if ($log === false) {
            throw new RuntimeException('Could not create the keep-alive fixture log.');
        }

        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'a'],
            2 => ['file', $log, 'a'],
        ];
        $process = proc_open([PHP_BINARY, self::ROUTER], $descriptors, $pipes);
        if (!is_resource($process)) {
            @unlink($log);

            throw new RuntimeException('Could not start the keep-alive fixture server.');
        }

        $port = 0;
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $banner = @file_get_contents($log);
            if (is_string($banner) && preg_match(self::PORT_BANNER, $banner, $matches) === 1) {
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
            proc_terminate($process);
            proc_close($process);
            @unlink($log);

            throw new RuntimeException('Keep-alive fixture never reported its bound port.');
        }

        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($process);
            if ($status['running'] === false) {
                proc_terminate($process);
                proc_close($process);
                @unlink($log);

                throw new RuntimeException('Keep-alive fixture exited before becoming ready.');
            }
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if (is_resource($socket)) {
                fclose($socket);

                return [$process, $port, (string)$log];
            }
            usleep(50000);
        }

        proc_terminate($process);
        proc_close($process);
        @unlink($log);
        throw new RuntimeException('Keep-alive fixture did not become ready within 5s.');
    }

    /**
     * Stop one fixture and remove its log. Called with no argument for the
     * class-level server, and with the peer's own handles by the two-origin
     * test, which must not leave a second server behind.
     *
     * @param mixed $process
     */
    private static function stopServer(mixed $process = null, string $log = ''): void
    {
        if ($process === null) {
            $process = self::$serverProcess;
            self::$serverProcess = null;
        }
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }

        if ($log === '' && self::$serverLog !== '') {
            $log = self::$serverLog;
            self::$serverLog = '';
        }
        if ($log !== '') {
            @unlink($log);
        }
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
     * Silent transport-diagnostic sink: the legs below deliberately kill a
     * transfer to pin the failure mapping, and their [musicbrainz-008] cause
     * line must not paint error_log (HttpClientTest keeps the same posture).
     */
    private static function silentSink(): callable
    {
        return static function (string $event, array $context): void {
            unset($event, $context);
        };
    }

    private static function client(): HttpClient
    {
        return new HttpClient(10, null, null, true, self::silentSink());
    }

    /**
     * The blocking leg reuses ONE connection across calls [musicbrainz-042]:
     * the fixture numbers the requests it serves on each connection, so two
     * dials on one client must answer on the same connection (X-Conn) and as
     * the first and second request within it (X-Req). Under the old per-call
     * curl_init() both dials arrive on different connections and X-Req is 1
     * twice.
     */
    public function testSuccessiveCallsOnOneClientShareATcpConnection(): void
    {
        $client = self::client();

        $first = $client->get(self::endpoint('/a'));
        $second = $client->get(self::endpoint('/b'));

        $this->assertSame(200, $first->status);
        $this->assertSame(200, $second->status);
        $this->assertSame('ka-body', $first->body);
        $this->assertSame('ka-body', $second->body);

        $this->assertSame('1', $first->headers['x-req'] ?? null, 'The first dial starts its connection.');
        $this->assertSame(
            $first->headers['x-conn'] ?? null,
            $second->headers['x-conn'] ?? null,
            'The second dial rode the SAME TCP connection — no new handshake (musicbrainz-042).'
        );
        $this->assertSame(
            '2',
            $second->headers['x-req'] ?? null,
            'And it was the second request served on that connection.'
        );
    }

    /**
     * A budgeted dial reuses the connection too [S-mb-025]: the byte-budget
     * leg is the image path, and it shares the memo with the JSON path. The
     * first dial is unbudgeted (the shape whose body used to come back through
     * curl_exec's return value) and the second is budgeted (the shape whose
     * body used to come back through the write callback) — the mode switch a
     * stale option on a shared handle would corrupt. All three must deliver
     * intact on ONE connection.
     */
    public function testBudgetedAndUnbudgetedDialsShareTheConnectionWithIntactBodies(): void
    {
        $client = self::client();

        $plain = $client->get(self::endpoint('/a'));
        $budgeted = $client->get(self::endpoint('/b'), [], [], ['maxResponseBytes' => 4096]);
        $backToPlain = $client->get(self::endpoint('/c'));

        $this->assertSame('ka-body', $plain->body, 'The unbudgeted leg still yields its body.');
        $this->assertSame('ka-body', $budgeted->body, 'The budgeted leg yields its body through the callback.');
        $this->assertSame('ka-body', $backToPlain->body, 'And the unbudgeted leg after it is not starved by a stale callback.');
        $this->assertFalse($budgeted->isTooLarge());

        $this->assertSame($plain->headers['x-conn'] ?? null, $budgeted->headers['x-conn'] ?? null);
        $this->assertSame($plain->headers['x-conn'] ?? null, $backToPlain->headers['x-conn'] ?? null);
        $this->assertSame('3', $backToPlain->headers['x-req'] ?? null, 'Three requests, one connection.');
    }

    /**
     * The reuse is per ORIGIN, not global: a second origin gets its own handle
     * and its own connection, and the first origin's memo entry survives the
     * foreign dial untouched.
     */
    public function testTwoOriginsKeepSeparateHandlesAndNeitherIsDisturbed(): void
    {
        [$peerProcess, $peerPort, $peerLog] = self::startFixture();

        try {
            $client = self::client();

            $onSelf = $client->get(self::endpoint('/a'));
            $onPeer = $client->get('http://127.0.0.1:' . $peerPort . '/a');
            $backOnSelf = $client->get(self::endpoint('/b'));

            $this->assertSame(200, $onPeer->status, 'The second fixture answered on its own connection.');
            $this->assertSame('1', $onPeer->headers['x-req'] ?? null, 'It started a fresh connection of its own.');
            $this->assertSame(
                $onSelf->headers['x-conn'] ?? null,
                $backOnSelf->headers['x-conn'] ?? null,
                'The first origin kept its own connection across the foreign-origin dial.'
            );
            $this->assertSame(
                '2',
                $backOnSelf->headers['x-req'] ?? null,
                'Same connection, second request — the foreign dial did not disturb the memo entry.'
            );

            $memo = new \ReflectionProperty(HttpClient::class, 'blockingHandles');
            $entries = $memo->getValue($client);
            $this->assertCount(2, $entries, 'Two origins dialed, two memoized handles.');
            $this->assertSame(
                ['http://127.0.0.1:' . self::$port, 'http://127.0.0.1:' . $peerPort],
                array_keys($entries)
            );
        } finally {
            self::stopServer($peerProcess, $peerLog);
        }
    }

    /**
     * The blocking leg reuses its handle across calls: the memo holds ONE
     * entry per origin for the whole client, so the shared connection above is
     * not the accident of a cached socket on a per-call handle.
     */
    public function testTheMemoHoldsOneHandlePerOriginAcrossManyCalls(): void
    {
        $client = self::client();
        $memo = new \ReflectionProperty(HttpClient::class, 'blockingHandles');

        $this->assertSame([], $memo->getValue($client), 'Nothing is dialed, nothing is memoized.');

        /** @var object|null $handle */
        $handle = null;
        for ($i = 0; $i < 4; $i++) {
            $result = $client->get(self::endpoint('/a'));
            $this->assertSame(200, $result->status);

            $entries = $memo->getValue($client);
            $this->assertCount(1, $entries, 'Four dials on one origin, still one handle.');
            $current = $entries['http://127.0.0.1:' . self::$port][1];
            if ($handle === null) {
                $handle = $current;
            }
            $this->assertSame($handle, $current, 'And it is the SAME handle object, not a rebuilt one.');
            $this->assertSame((string)($i + 1), $result->headers['x-req'] ?? null);
        }
    }

    /**
     * A handle whose transfer died is dropped rather than handed to the next
     * exchange [S-mb-025]: the point of reuse is to keep GOOD handshakes, and
     * a connection abandoned mid-body has an unknown state. This also re-pins
     * the S-mb-008 failure mapping on a REUSED handle — the shape the finding
     * touched must not regress.
     */
    public function testDeadTransferEvictsTheMemoEntryAndTheNextDialRebuilds(): void
    {
        $client = self::client();
        $memo = new \ReflectionProperty(HttpClient::class, 'blockingHandles');

        $ok = $client->get(self::endpoint('/a'));
        $this->assertSame(200, $ok->status);
        $this->assertCount(1, $memo->getValue($client));

        // The mid-transfer death leg: 100 KB announced, 20 bytes delivered.
        $dead = $client->get(self::endpoint('/truncated'));
        $this->assertNull($dead->status, 'A nonzero curl_errno is decisive on a reused handle (musicbrainz-008).');
        $this->assertNull($dead->body, 'A dead transfer never carries a body.');
        $this->assertFalse($dead->ok());
        $this->assertFalse($dead->isTooLarge(), 'This is a transport death, not our own size refusal.');

        $this->assertSame([], $memo->getValue($client), 'The handle whose transfer died leaves the memo.');

        $rebuilt = $client->get(self::endpoint('/c'));
        $this->assertSame(200, $rebuilt->status);
        $this->assertSame('1', $rebuilt->headers['x-req'] ?? null, 'The next dial paid a fresh handshake.');
        $this->assertNotSame($ok->headers['x-conn'] ?? null, $rebuilt->headers['x-conn'] ?? null);
    }

    /**
     * The deliberate size refusal also abandons its connection: the abort is
     * OURS (classified contentTooLarge, not a transport death), but the socket
     * is left mid-body and must not ride into the next exchange.
     */
    public function testOurOwnBudgetAbortEvictsTheHalfReadConnection(): void
    {
        $client = self::client();
        $memo = new \ReflectionProperty(HttpClient::class, 'blockingHandles');

        $large = $client->get(self::endpoint('/gzip'), [], [], ['maxResponseBytes' => 64]);
        $this->assertTrue($large->isTooLarge());
        $this->assertSame([], $memo->getValue($client), 'A connection abandoned mid-body is not memoized.');

        $next = $client->get(self::endpoint('/a'));
        $this->assertSame(200, $next->status, 'The refusal leaves the transport usable.');
        $this->assertSame('1', $next->headers['x-req'] ?? null, 'On a fresh connection.');
        $this->assertCount(1, $memo->getValue($client));
    }

    /**
     * Fork shape [S-mb-025 acceptance]: every memo entry carries the pid that
     * built it, and an entry from a different pid is discarded, never driven —
     * a forked child inherits the PARENT's socket, so writing to it would
     * interleave two processes' HTTP on one connection, and the TLS session
     * belongs to the parent's libcurl state. The child rebuilds its own
     * handle. The stamp is corrupted here instead of forking: same code path,
     * no pcntl dependency, and no child process to keep out of PHPUnit's
     * result stream.
     */
    public function testAHandleStampedWithAnotherPidIsRebuiltNotDriven(): void
    {
        $client = self::client();

        $first = $client->get(self::endpoint('/a'));
        $this->assertSame('1', $first->headers['x-req'] ?? null);

        $origin = 'http://127.0.0.1:' . self::$port;
        $memo = new \ReflectionProperty(HttpClient::class, 'blockingHandles');
        $entries = $memo->getValue($client);
        $this->assertIsArray($entries);
        $this->assertArrayHasKey($origin, $entries);
        $this->assertSame(
            getmypid(),
            $entries[$origin][0],
            'A live entry is stamped with the pid that built it.'
        );
        $parentHandle = $entries[$origin][1];

        // Pretend this entry came from a parent process.
        $entries[$origin][0] = getmypid() === 1 ? 2 : 1;
        $memo->setValue($client, $entries);

        $afterFork = $client->get(self::endpoint('/b'));
        $this->assertSame(200, $afterFork->status);
        $this->assertSame(
            '1',
            $afterFork->headers['x-req'] ?? null,
            'The foreign-pid entry was discarded: the dial opened its own connection '
                . 'instead of driving an inherited socket.'
        );
        $this->assertNotSame($first->headers['x-conn'] ?? null, $afterFork->headers['x-conn'] ?? null);

        $fresh = $memo->getValue($client);
        $this->assertNotSame(
            $parentHandle,
            $fresh[$origin][1],
            'And the child holds a brand-new handle, not the parent\'s.'
        );
        $this->assertSame(getmypid(), $fresh[$origin][0], 'The rebuilt entry carries the caller\'s own pid.');
    }

    /**
     * The memoized handle must not keep the last exchange's body alive
     * [S-mb-025 r2, major]: the write callback captures the accumulator by
     * reference and libcurl parks that callback on the handle until the next
     * dial re-installs one, so without the detach-after-exec the resident
     * process held one gigantic string per origin — uncounted by any of this
     * file's memo accounting, in a worker that idles for hours after the
     * drain. The pin dials a 4 MB body, drops the response, and measures what
     * stays allocated: the memo entry itself must survive (reuse intact) while
     * its bytes must not.
     */
    public function testAMultiMegabyteDialLeavesNoBodyResidentOnTheMemoEntry(): void
    {
        $client = self::client();
        $memo = new \ReflectionProperty(HttpClient::class, 'blockingHandles');

        gc_collect_cycles();
        $before = memory_get_usage();

        $big = $client->get(self::endpoint('/big'));
        $this->assertSame(200, $big->status);
        $this->assertSame(4194304, strlen((string)$big->body), 'The fixture served its 4 MB leg.');

        $during = memory_get_usage();
        $this->assertGreaterThan(
            $before + 3 * 1024 * 1024,
            $during,
            'The body really was allocated in this process — the measurement below is not vacuous.'
        );

        unset($big);
        gc_collect_cycles();
        $after = memory_get_usage();
        $retained = $after - $before;

        $this->assertLessThan(
            1024 * 1024,
            $retained,
            'After the caller dropped the response, ' . $retained . ' bytes stayed resident — '
                . 'the memoized handle is parking the last exchange\'s body (S-mb-025 r2).'
        );

        // The detach must not cost the reuse: the entry survives and the next
        // dial rides the SAME connection.
        $entries = $memo->getValue($client);
        $this->assertCount(1, $entries, 'The handle stayed memoized; only its parked bytes went.');
        $next = $client->get(self::endpoint('/a'));
        $this->assertSame(200, $next->status);
        $this->assertSame('2', $next->headers['x-req'] ?? null, 'Second request on the one connection.');
    }

    /**
     * gzip is asked for on the wire [musicbrainz-042]: the fixture echoes the
     * Accept-Encoding line it received, so the advertisement is read from the
     * server rather than from the option map alone. Without CURLOPT_ENCODING
     * libcurl advertises NOTHING at all (measured on this plate), which is how
     * a transport that would happily decode never got offered a compressed
     * body.
     */
    public function testBlockingLegAdvertisesGzipOnTheWire(): void
    {
        $client = self::client();
        $result = $client->get(self::endpoint('/a'));

        $this->assertSame(200, $result->status);
        $this->assertSame('gzip', $result->headers['x-ae'] ?? null);
    }

    /**
     * The byte budgets count DELIVERED content, not wire bytes [S-mb-025]: the
     * /gzip leg serves ~4.8 KB of text compressed to well under 1 KB, so a
     * 1 KB budget must REFUSE the exchange (the decoded body crosses it) even
     * though the wire never carried a tenth of that, while an 8 KB budget
     * accepts it and hands back the inflated text. That is the property that
     * makes gzip safe under this transport's size accounting: compression can
     * neither smuggle past a budget nor starve one.
     */
    public function testGzipIsDecodedTransparentlyAndBudgetedOnDeliveredBytes(): void
    {
        $client = self::client();
        $plain = str_repeat(self::GZIP_UNIT, self::GZIP_REPEATS);

        $uncapped = $client->get(self::endpoint('/gzip'));
        $this->assertSame(200, $uncapped->status);
        $this->assertSame(
            $plain,
            $uncapped->body,
            'A gzip-encoded reply arrives decoded — the caller never sees compressed bytes.'
        );
        $this->assertSame('gzip', $uncapped->headers['content-encoding'] ?? null);
        $wireBytes = (int)($uncapped->headers['content-length'] ?? 0);
        $this->assertGreaterThan(0, $wireBytes, 'The fixture declared its compressed wire length.');
        $this->assertLessThan(1024, $wireBytes, 'The wire carried well under a kilobyte.');
        $this->assertGreaterThan(4096, strlen($plain), 'While the delivered body is far larger.');

        $tight = $client->get(self::endpoint('/gzip'), [], [], ['maxResponseBytes' => 1024]);
        $this->assertTrue(
            $tight->isTooLarge(),
            'The budget measured ' . strlen($plain) . ' delivered bytes, not the ' . $wireBytes . ' wire bytes.'
        );
        $this->assertNull($tight->body);

        $roomy = $client->get(self::endpoint('/gzip'), [], [], ['maxResponseBytes' => 8192]);
        $this->assertSame(200, $roomy->status);
        $this->assertFalse($roomy->isTooLarge());
        $this->assertSame($plain, $roomy->body);
    }

    /**
     * Option-level pins beside the S-mb-008 hardening capture: the encoding
     * request is installed on every dial, and the write callback is now
     * installed on every dial too — the unbudgeted leg has no other body sink,
     * which is what makes a memoized handle safe to reuse at all.
     *
     * @return array<int|string, mixed>
     */
    private function captureOptions(bool $budgeted): array
    {
        $captured = null;
        $client = self::client();
        $client->setBlockingOptionsSinkForTesting(static function (array $options) use (&$captured): void {
            $captured = $options;
        });

        $getBlocking = new \ReflectionMethod(HttpClient::class, 'getBlocking');
        $getBlocking->invoke(
            $client,
            self::endpoint('/a'),
            [],
            $budgeted ? ['maxResponseBytes' => 4096] : []
        );

        $this->assertIsArray($captured, 'The blocking dial must hand its option map to the capture seam.');

        return $captured;
    }

    public function testBlockingLegInstallsGzipAndABodyCallbackOnEveryDial(): void
    {
        foreach ([false, true] as $budgeted) {
            $options = $this->captureOptions($budgeted);

            $this->assertSame(
                'gzip',
                $options[CURLOPT_ENCODING] ?? null,
                'gzip is requested on every blocking dial (musicbrainz-042).'
            );
            $this->assertArrayHasKey(
                CURLOPT_WRITEFUNCTION,
                $options,
                'The write callback is the body sink even unbudgeted — no per-call state may survive on a reused handle.'
            );
            $this->assertArrayNotHasKey(
                CURLOPT_RETURNTRANSFER,
                $options,
                'RETURNTRANSFER must not come back: with a callback installed it is dead weight, and its '
                    . 'presence would mean the leg still reads a body out of curl_exec().'
            );
        }
    }

    /**
     * The memo key is the dial origin [S-mb-025]: scheme and host folded to
     * lower case, an explicit port kept (keep-alive never crosses ports), and
     * the path and query absent — they change per request and are re-set on
     * the handle every call.
     */
    public function testOriginKeyIsTheAuthorityAndNothingElse(): void
    {
        $key = new \ReflectionMethod(HttpClient::class, 'originKey');

        $this->assertSame(
            'https://musicbrainz.org',
            $key->invoke(null, 'https://musicbrainz.org/ws/2/recording/0a0b?fmt=json&inc=rels'),
            'Path and query are not part of an origin.'
        );
        $this->assertSame(
            'https://musicbrainz.org:443',
            $key->invoke(null, 'https://musicbrainz.org:443/ws/2'),
            'An explicit port keys a distinct origin even when it is the scheme default.'
        );
        $this->assertSame(
            'https://covers.coverartarchive.org',
            $key->invoke(null, 'https://COVERS.CoverArtArchive.org/release/1/image.jpg')
        );
        $this->assertNull($key->invoke(null, 'file:///etc/passwd'), 'No host, no origin.');
        $this->assertNull($key->invoke(null, 'not a url'));
    }

    /**
     * A URL with no origin to key on is refused before any handle is built —
     * the memo cannot be poisoned by a junk target, and the transport-failure
     * shape the API layer already handles is what comes back.
     */
    public function testUnkeyableUrlIsRefusedWithoutTouchingTheMemo(): void
    {
        $client = self::client();

        $result = $client->get(self::endpoint('/a'));
        $this->assertSame(200, $result->status, 'The legal dial first, so the memo is non-empty.');

        $memo = new \ReflectionProperty(HttpClient::class, 'blockingHandles');
        $this->assertCount(1, $memo->getValue($client));

        $getBlocking = new \ReflectionMethod(HttpClient::class, 'getBlocking');
        $junk = $getBlocking->invoke($client, 'nonsense-without-an-authority', [], []);

        $this->assertFalse($junk->ok());
        $this->assertNull($junk->status);
        $this->assertCount(1, $memo->getValue($client), 'The refused target built no handle.');
    }
}
