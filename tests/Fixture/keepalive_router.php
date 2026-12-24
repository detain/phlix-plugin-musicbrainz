<?php

/**
 * Transport test fixture: a keep-alive HTTP/1.1 server for
 * HttpClientKeepAliveTest's connection-reuse legs (musicbrainz-042 /
 * S-mb-025).
 *
 * Run as a plain long-lived PHP process (`php keepalive_router.php`), NOT as a
 * `php -S` router: a built-in-server router script is executed per request and
 * closes the connection after each reply, so it can neither hold a listening
 * socket across requests nor witness handshake reuse.
 *
 * Why `php -S` cannot prove handshake reuse: the built-in server closes the
 * connection after every response, so even a client that reuses its cURL
 * handle must re-connect (measured on this plate: CURLINFO_NUM_CONNECTS is 1
 * on every request). This fixture is the missing witness — it speaks
 * HTTP/1.1 keep-alive, keeps every connection open, and reports the
 * SERVER-SIDE connection index on each reply, so "one TCP handshake served N
 * requests" is read off the wire instead of inferred from a wall clock.
 *
 * Protocol it answers:
 *   - every request replies 200 with 'ka-body' plus:
 *       X-Conn: <1-based index of the TCP connection that carried it>
 *       X-Req:  <1-based index of this request WITHIN that connection>
 *       X-AE:   <the Accept-Encoding header the client sent, or ABSENT>
 *   - /gzip    -> when the client advertises gzip, the body is delivered
 *                 gzip-encoded with Content-Encoding: gzip (a compression the
 *                 client must decode transparently); otherwise plain.
 *   - /big     -> a plain body of BIG_BODY_BYTES (4 MB), unbudgeted: the
 *                 multi-megabyte exchange the memo-retention pin measures.
 *   - /truncated -> announces a Content-Length far larger than the bytes it
 *                 writes, then closes: the mid-transfer death shape.
 *
 * It serves every open connection concurrently through stream_select(), so a
 * client that keeps one connection alive can still open a second one — the
 * two-origin leg depends on that. It exits 30 s after its last traffic, and
 * the test terminates it outright in tearDownAfterClass().
 *
 * The bound port is written to stderr as `PORT <n>` (the same banner-read
 * discipline phlix-musicbrainz-050 established for the :0 handoff).
 *
 * This file is test scaffolding only — production code must never route here.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

$listener = @stream_socket_server('tcp://127.0.0.1:0', $listenErrno, $listenErrstr);
if ($listener === false) {
    fwrite(STDERR, "LISTEN-FAILED ({$listenErrno}) {$listenErrstr}\n");

    exit(1);
}

$address = (string)stream_socket_get_name($listener, false);
$port = (int)substr($address, strrpos($address, ':') + 1);
fwrite(STDERR, "PORT {$port}\n");

/** The /big leg's body size: one multi-megabyte exchange, [S-mb-025 r2]. */
const BIG_BODY_BYTES = 4194304;

/** @var array<int, array{stream: resource, buf: string, conn: int, reqs: int}> $clients */
$clients = [];
$connCount = 0;
$lastTraffic = microtime(true);
$plainGzipBody = str_repeat('musicbrainz-shaped-json ', 200);

while (microtime(true) - $lastTraffic < 30.0) {
    $read = [$listener];
    foreach ($clients as $slot) {
        $read[] = $slot['stream'];
    }

    $write = null;
    $except = null;
    $ready = @stream_select($read, $write, $except, 1);
    if ($ready === false) {
        break;
    }

    foreach ($read as $socket) {
        $lastTraffic = microtime(true);

        if ($socket === $listener) {
            $accepted = @stream_socket_accept($listener, 0);
            if ($accepted !== false) {
                stream_set_timeout($accepted, 30);
                $connCount++;
                $clients[] = ['stream' => $accepted, 'buf' => '', 'conn' => $connCount, 'reqs' => 0];
            }

            continue;
        }

        foreach ($clients as $index => $slot) {
            if ($slot['stream'] !== $socket) {
                continue;
            }

            $chunk = @fread($socket, 65535);
            if ($chunk === false || $chunk === '') {
                if (feof($socket)) {
                    @fclose($socket);
                    unset($clients[$index]);
                }

                continue 2;
            }

            $slot['buf'] .= $chunk;

            // Serve every complete request head sitting in the buffer
            // (keep-alive: the connection stays open for the next one).
            while (($split = strpos($slot['buf'], "\r\n\r\n")) !== false) {
                $head = substr($slot['buf'], 0, $split + 4);
                $slot['buf'] = substr($slot['buf'], $split + 4);
                $slot['reqs']++;
                $reply = keepalive_reply($head, $slot['conn'], $slot['reqs'], $plainGzipBody);

                if ($reply === null) {
                    // The truncated leg: the connection dies with the reply.
                    @fwrite($socket, keepalive_truncated_headers($slot['conn'], $slot['reqs']));
                    @fclose($socket);
                    unset($clients[$index]);

                    continue 3;
                }

                @fwrite($socket, $reply);
            }

            $clients[$index] = $slot;
        }
    }
}

fclose($listener);

/**
 * Build the reply for one request head, or null when the route is the
 * mid-transfer-death leg (handled by the caller, which also drops the
 * connection).
 */
function keepalive_reply(string $head, int $conn, int $reqs, string $plainGzipBody): ?string
{
    $path = '/';
    foreach (explode("\r\n", $head) as $line) {
        if (preg_match('#\A(GET|HEAD|POST) (\S+) #', $line) === 1) {
            $parts = explode(' ', $line);
            $path = (string)parse_url($parts[1], PHP_URL_PATH);
        }
    }

    $encoding = 'ABSENT';
    if (preg_match("/^accept-encoding:[ \t]*(.*)$/im", $head, $m) === 1) {
        $encoding = trim($m[1]);
    }

    if ($path === '/truncated') {
        return null;
    }

    $body = 'ka-body';
    $extra = '';
    if ($path === '/gzip') {
        if (stripos($encoding, 'gzip') !== false) {
            $body = gzencode($plainGzipBody);
            $extra = "Content-Encoding: gzip\r\n";
        } else {
            $body = $plainGzipBody;
        }
    } elseif ($path === '/big') {
        // The multi-megabyte exchange: plain (never advertised as compressed,
        // so the client's write callback sees exactly these bytes) and far
        // past the header caps' scale, which is the shape the memo-retention
        // pin measures [S-mb-025 r2].
        $body = str_repeat('x', BIG_BODY_BYTES);
    }

    return "HTTP/1.1 200 OK\r\n"
        . $extra
        . "Content-Length: " . strlen($body) . "\r\n"
        . "X-Conn: {$conn}\r\n"
        . "X-Req: {$reqs}\r\n"
        . "X-AE: {$encoding}\r\n"
        . "Connection: keep-alive\r\n"
        . "\r\n"
        . $body;
}

/**
 * The /truncated leg's opening: a declared length the fixture never delivers.
 */
function keepalive_truncated_headers(int $conn, int $reqs): string
{
    return "HTTP/1.1 200 OK\r\n"
        . "Content-Length: 100000\r\n"
        . "X-Conn: {$conn}\r\n"
        . "X-Req: {$reqs}\r\n"
        . "Connection: keep-alive\r\n"
        . "\r\n"
        . 'partial-body-fragment';
}
