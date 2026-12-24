<?php

/**
 * MusicBrainzApi rate-limit backoff and memoization flow
 * (M-MUSICBRAINZ-08: 429/503 must drive a real backoff;
 *  M-MUSICBRAINZ-09: ETag conditional GET, 404 negative memo, cover memo).
 *
 * S-musicbrainz-19: the API is driven through its constructor clock seam
 * (a fake monotonic millisecond source) instead of private-property
 * surgery; observable production behavior is unchanged.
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

final class MusicBrainzApiStatusFlowTest extends TestCase
{
    /** @var array<int, int> sleeper seam capture */
    public array $slept = [];

    /** @var array<int, array{url: string, headers: array<string,string>}> dial capture */
    public array $calls = [];

    /** Fake monotonic millisecond clock handed to every API this test builds. */
    public int $now = 100000;

    protected function setUp(): void
    {
        parent::setUp();
        MusicBrainzApi::clearProcessState();
        $this->slept = [];
        $this->calls = [];
        $this->now = 100000;
    }

    /**
     * @param \Closure(HttpResponse::class...) $scripted returns queued per call
     */
    private function api(\Closure $responder): MusicBrainzApi
    {
        $test = $this;
        $client = new class ($responder, $test) implements HttpClientInterface {
            public function __construct(private \Closure $responder, private object $test)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->test->calls[] = ['url' => $url, 'headers' => $headers, 'query' => $query];

                return ($this->responder)(count($this->test->calls), $url, $query);
            }
        };

        return new MusicBrainzApi(
            $client,
            'PhlixTest/1.0 (https://example.com/contact)',
            0,
            null,
            function (int $ms): void {
                $this->slept[] = $ms;
            },
            static fn (): int => $test->now
        );
    }

    /**
     * MBS-1 disclosed rotation: pacing slots are reserved process-wide up
     * front (per host since S-mb-009 — these pins dial only
     * musicbrainz.org), and the no-op test sleeper never lets real time
     * pass, so a reserved slot would stay "in the future" forever. Advance
     * the fake clock one millisecond past the reservation to model the
     * elapsed park (the backoff level/window state is left untouched).
     */
    private function elapsePacingSlot(): void
    {
        $reservation = MusicBrainzApi::processStateForTesting()['nextSlotHrMsByHost']['musicbrainz.org'] ?? null;
        $this->now = max($this->now, (($reservation ?? $this->now) + 1));
    }

    public function testRateLimitedResponsesDriveExponentialBackoffAndReset(): void
    {
        $api = $this->api(static fn (int $n): HttpResponse => match (true) {
            $n === 1 => new HttpResponse(429, null, ['retry-after' => '1']),
            $n === 2 => new HttpResponse(429, null),
            default => HttpResponse::fromBody('{"artists":[]}'),
        });

        // delay=0 => first escalated park = 0*2^1 vs retry-after 1s => 1000ms
        $api->searchArtists('x');
        $this->assertSame([], $this->slept, 'First exchange cannot know about itself.');

        // Second call pays the first park (>= retry-after 1s, > 0 delay*2^1)
        $api->searchArtists('x');
        $this->assertNotEmpty($this->slept);
        $this->assertGreaterThanOrEqual(990, $this->slept[0]);

        // 429 again (retry-after absent): escalation level 2 => delay 0 keeps
        // 0*2^2 — Retry-After governs only when larger; with delay 0 the
        // escalated base is 0 so the park comes from the level bump itself...
        // With rateLimitDelay 0 the escalated ms is 0, capped min keeps 0:
        // observe still widens once the configured delay is nonzero — asserted
        // by the second test. Here the window cleared, so third call no-op.
        $this->slept = [];
        $this->elapsePacingSlot();
        $api->searchArtists('x');
        $this->assertSame([], $this->slept, 'A reset window must not park on delay=0.');
    }

    public function testBackoffHonoursConfiguredDelayEscalation(): void
    {
        $test = $this;
        $client = new class ($test) implements HttpClientInterface {
            public function __construct(private object $test)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $n = count($this->test->calls) + 1;
                $this->test->calls[] = ['url' => $url, 'headers' => $headers];

                return $n <= 2 ? new HttpResponse(503, null) : HttpResponse::fromBody('{"artists":[]}');
            }
        };

        $slept = [];
        $api = new MusicBrainzApi($client, 'PhlixTest/1.0 (https://example.com/contact)', 1100, null,
            static function (int $ms) use (&$slept): void {
                $slept[] = $ms;
            },
            static fn (): int => $test->now);

        $api->searchArtists('x');   // 503 -> level1 park >= 2200
        $api->searchArtists('x');   // pays >=2200; 503 -> level2 park >= 4400
        $api->searchArtists('x');   // pays >=4400; 200 -> reset

        $this->assertCount(2, $slept);
        $this->assertGreaterThanOrEqual(2190, $slept[0]);
        $this->assertGreaterThanOrEqual(4390, $slept[1]);
        $this->assertLessThanOrEqual(60000, $slept[1]);

        // Reset: a later 429 escalates from level 0 again.
        $slept = [];
        $this->calls = [];
        $client2 = new class ($test) implements HttpClientInterface {
            public function __construct(private object $test)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $n = count($this->test->calls) + 1;
                $this->test->calls[] = ['url' => $url, 'headers' => $headers];

                return $n === 1 ? new HttpResponse(429, null) : HttpResponse::fromBody('{"artists":[]}');
            }
        };
        $this->elapsePacingSlot();
        $api2 = new MusicBrainzApi($client2, 'PhlixTest/1.0 (https://example.com/contact)', 1100, null,
            static function (int $ms) use (&$slept): void {
                $slept[] = $ms;
            },
            static fn (): int => $test->now);
        $api2->searchArtists('x');
        $api2->searchArtists('x');
        $this->assertCount(1, $slept);
        $this->assertGreaterThanOrEqual(2190, $slept[0]);
        $this->assertLessThan(4300, $slept[0], 'Backoff level must have reset to 1 after the success.');
    }

    /**
     * MBS-12: a transport failure (status === null) is not a server answer,
     * so it must neither close the open park window nor reset the
     * escalation level. 503 -> failure -> 503 keeps climbing to level 2.
     */
    public function testTransportFailureKeepsBackoffWindowAndLevel(): void
    {
        $test = $this;
        $client = new class ($test) implements HttpClientInterface {
            public function __construct(private object $test)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $n = count($this->test->calls) + 1;
                $this->test->calls[] = ['url' => $url, 'headers' => $headers];

                return match ($n) {
                    1, 3 => new HttpResponse(503, null),
                    2 => HttpResponse::failure(),
                    default => HttpResponse::fromBody('{"artists":[]}'),
                };
            }
        };

        $slept = [];
        $api = new MusicBrainzApi($client, 'PhlixTest/1.0 (https://example.com/contact)', 1100, null,
            static function (int $ms) use (&$slept): void {
                $slept[] = $ms;
            },
            static fn (): int => $test->now);

        $api->searchArtists('x');   // 503 -> level1 park >= 2200
        $api->searchArtists('x');   // pays >= 2200; transport failure -> no change
        $api->searchArtists('x');   // window still open -> pays it again; 503 -> level2
        $api->searchArtists('x');   // pays >= 4400 (level 2, not a restart at level 1)

        $this->assertCount(3, $slept);
        $this->assertGreaterThanOrEqual(2190, $slept[0]);
        $this->assertGreaterThan(
            1100,
            $slept[1],
            'A transport failure must not close the park window (only plain pacing would remain).'
        );
        $this->assertGreaterThanOrEqual(
            4390,
            $slept[2],
            'A transport failure must not reset escalation: the next 503 is level 2.'
        );
        $this->assertLessThanOrEqual(60000, $slept[2]);
    }

    /**
     * Build an API on the constructor clock seam with the shipped 1100ms
     * delay, driven by a responder that only sees the dial number
     * (phlix-musicbrainz-007 pins; mirrors the transport-failure test).
     *
     * @param \Closure(int): HttpResponse $responder
     */
    private function apiWithDelay(\Closure $responder): MusicBrainzApi
    {
        $test = $this;
        $client = new class ($responder, $test) implements HttpClientInterface {
            public function __construct(private \Closure $responder, private object $test)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->test->calls[] = ['url' => $url, 'headers' => $headers, 'query' => $query];

                return ($this->responder)(count($this->test->calls));
            }
        };

        return new MusicBrainzApi(
            $client,
            'PhlixTest/1.0 (https://example.com/contact)',
            1100,
            null,
            function (int $ms): void {
                $this->slept[] = $ms;
            },
            static fn (): int => $test->now
        );
    }

    /**
     * Assert the escalator is still parked at exactly the given level and
     * window — the shape phlix-musicbrainz-007 pins for neutral shapes.
     */
    private function assertStillParked(int $level, ?int $window, string $shape): void
    {
        $state = MusicBrainzApi::processStateForTesting();
        $this->assertSame($level, $state['backoffLevel'], "Mid-climb $shape must not reset the escalation level.");
        $this->assertSame($window, $state['backoffUntilHrMs'], "Mid-climb $shape must not close the park window.");
    }

    /**
     * phlix-musicbrainz-007: the 413 isTooLarge shape is OUR transport's
     * byte-budget abort, not a MusicBrainz answer — the old blanket reset
     * read it as server approval and dropped a live park straight back to
     * base delay. Pin: park live, synthetic 413, still parked.
     */
    public function testSynthetic413LeavesBackoffLevelAndWindowUntouched(): void
    {
        $api = $this->apiWithDelay(static fn (int $n): HttpResponse => match ($n) {
            1 => new HttpResponse(503, null),
            2 => HttpResponse::contentTooLarge(),
            default => HttpResponse::fromBody('{"artists":[]}'),
        });

        $api->searchArtists('c1');   // 503 -> level 1, park opens on the seam clock
        $window = MusicBrainzApi::processStateForTesting()['backoffUntilHrMs'];
        $this->assertSame(102200, $window, 'delay 1100 * 2^1 = 2200ms park.');

        $this->slept = [];
        $api->searchArtists('c2');   // pays the park; the synthetic 413 must be neutral
        $this->assertNotEmpty($this->slept, 'The size-abort exchange still paid the open park.');
        $this->assertGreaterThanOrEqual(2190, $this->slept[0]);
        $this->assertStillParked(1, $window, 'transport-synthetic 413');

        $api->searchArtists('c3');   // genuine 200 with body -> reset
        $state = MusicBrainzApi::processStateForTesting();
        $this->assertSame(0, $state['backoffLevel'], 'A genuine 200 with a body resets the climb.');
        $this->assertNull($state['backoffUntilHrMs'], 'The reset clears the park window.');
    }

    /**
     * phlix-musicbrainz-007, reset-arm law: only a genuine 200 WITH a
     * delivered body is evidence the service stopped throttling us. A 404
     * miss, a 5xx-not-503 and a bodiless 200 are completed statuses that
     * carry no such proof — mid-climb they must leave level and window
     * exactly as the 503 opened them.
     */
    public function testOnlyGenuine200WithBodyResetsTheClimb(): void
    {
        $api = $this->apiWithDelay(static fn (int $n): HttpResponse => match ($n) {
            1 => new HttpResponse(503, null),
            2 => new HttpResponse(404, null),
            3 => new HttpResponse(500, null),
            4 => new HttpResponse(200, null),
            default => HttpResponse::fromBody('{"artists":[]}'),
        });

        $api->searchArtists('b1');   // 503 -> level 1, window opens
        $this->assertSame(1, MusicBrainzApi::processStateForTesting()['backoffLevel']);
        $window = MusicBrainzApi::processStateForTesting()['backoffUntilHrMs'];
        $this->assertSame(102200, $window);

        $api->searchArtists('b2');   // 404: genuine-absent, not approval
        $this->assertStillParked(1, $window, '404 miss');
        $api->searchArtists('b3');   // 500: the server is broken, not un-throttled
        $this->assertStillParked(1, $window, '500');
        $api->searchArtists('b4');   // 200 that delivered no body: nothing was served
        $this->assertStillParked(1, $window, 'bodiless 200');

        $api->searchArtists('b5');   // genuine 200 with body -> reset
        $state = MusicBrainzApi::processStateForTesting();
        $this->assertSame(0, $state['backoffLevel'], 'Only a genuine 200 with a body resets the climb.');
        $this->assertNull($state['backoffUntilHrMs'], 'The reset clears the park window.');
    }

    public function testNotFoundIsMemoizedButTransportFailureIsNot(): void
    {
        $api = $this->api(static function (int $n, string $url): HttpResponse {
            if (str_contains($url, '/recording/6be2ca40-6763-c2a3-75fd-22aa2ca28eac')) {
                return new HttpResponse(404, null);
            }

            return new HttpResponse(500, null);
        });

        $this->assertNull($api->getRecording('6be2ca40-6763-c2a3-75fd-22aa2ca28eac'));
        $this->assertNull($api->getRecording('6be2ca40-6763-c2a3-75fd-22aa2ca28eac'));
        $this->assertNull($api->getRecording('6be2ca40-6763-c2a3-75fd-22aa2ca28eac'));
        $lookups = array_filter($this->calls, static fn (array $c): bool => str_contains($c['url'], '/recording/6be2ca40-6763-c2a3-75fd-22aa2ca28eac'));
        $this->assertCount(1, $lookups, 'A 404 must be memoized; re-fetching it every lookup is waste.');

        $this->assertNull($api->getRecording('8418f870-bc20-9174-cb22-f131603079e8'));
        $this->assertNull($api->getRecording('8418f870-bc20-9174-cb22-f131603079e8'));
        $broken = array_filter($this->calls, static fn (array $c): bool => str_contains($c['url'], '/recording/8418f870-bc20-9174-cb22-f131603079e8'));
        $this->assertCount(2, $broken, 'A server 500 is NOT a "known absent" verdict; no negative memo.');
    }

    public function testNegativeMemoStopsRedialsUntilTheOneHourWindowCloses(): void
    {
        // S-musicbrainz-19 (finding 017): NEGATIVE_TTL_MS — pinned at the
        // literal 3_600_000 ms (one hour) below, never re-read from the
        // class, so a silent constant move reddens this pin — governs how
        // long a 404 verdict contains itself. With the constructor clock
        // seam both sides of the boundary are deterministic.
        $mbid = '6be2ca40-6763-c2a3-75fd-22aa2ca28eac';
        $api = $this->api(static fn (int $n): HttpResponse => new HttpResponse(404, null));

        $this->assertNull($api->getRecording($mbid));
        $this->assertCount(1, $this->calls);
        $memo = MusicBrainzApi::processStateForTesting()['negativeCache'];
        $this->assertCount(1, $memo, 'A 404 must open a negative-memo window.');
        $key = (string) array_key_first($memo);
        $this->assertSame(
            $this->now + 3_600_000,
            $memo[$key],
            'The window must close exactly one pinned hour after the verdict.'
        );

        // One millisecond inside the window: the verdict is served negative
        // without ever touching transport (the skip-redial arm).
        $this->now += 3_599_999;
        $this->assertNull($api->getRecording($mbid));
        $this->assertCount(1, $this->calls, 'A live negative memo must skip the redial.');

        // The store arm uses strict `>` on the expiry, so the exact hour
        // boundary re-pays the lookup and re-arms a fresh window.
        $this->now += 1;
        $this->assertNull($api->getRecording($mbid));
        $this->assertCount(2, $this->calls, 'An expired negative memo must re-pay the lookup.');
        $memo = MusicBrainzApi::processStateForTesting()['negativeCache'];
        $this->assertArrayHasKey($key, $memo, 'The re-verdict re-arms the window.');
        $this->assertSame($this->now + 3_600_000, $memo[$key]);
    }

    public function testPositiveVerdictProceedsToTransportAndNeverWritesTheNegativeMemo(): void
    {
        // S-musicbrainz-19 (finding 017) proceed arm: only the genuine-absent
        // 404 verdict enters the negative memo; a 200 must walk through to
        // the transport and stay out of the negative store.
        $mbid = '14652a6d-3c79-cb58-72e1-29a99be739e4';
        $api = $this->api(static fn (int $n): HttpResponse => HttpResponse::fromBody('{"id":"' . $mbid . '","name":"Clean"}'));

        $this->assertSame('Clean', $api->getArtist($mbid)['name'] ?? null);
        $this->assertCount(1, $this->calls, 'A positive miss must reach the transport.');
        $this->assertSame(
            [],
            MusicBrainzApi::processStateForTesting()['negativeCache'],
            'Only 404s belong in the negative memo; a 200 must never seed it.'
        );
    }

    public function testNegativeMemoEvictsTheOldestVerdictAtTheEntryCap(): void
    {
        // S-musicbrainz-19 (finding 017): NEGATIVE_CACHE_SIZE — pinned at the
        // literal 512 below — is the FIFO relief valve keeping an MBID crawl
        // from growing the negative memo unboundedly in a resident worker.
        $api = $this->api(static fn (int $n): HttpResponse => new HttpResponse(404, null));
        $firstKey = null;
        for ($i = 0; $i < 512; $i++) {
            $this->assertNull($api->getArtist(sprintf('99999999-8888-7777-6666-%012d', $i)));
            if ($i === 0) {
                $firstKey = (string) array_key_first(MusicBrainzApi::processStateForTesting()['negativeCache']);
            }
        }

        $this->assertCount(512, $this->calls, 'Fixture premise: 512 distinct dials.');
        $this->assertCount(512, MusicBrainzApi::processStateForTesting()['negativeCache'], 'The memo fills to its pinned cap.');

        // One more verdict evicts exactly the oldest entry (FIFO).
        $this->assertNull($api->getArtist('99999999-8888-7777-6666-000000000512'));
        $memo = MusicBrainzApi::processStateForTesting()['negativeCache'];
        $this->assertCount(512, $memo, 'The cap must hold after eviction pressure.');
        $this->assertArrayNotHasKey($firstKey, $memo, 'The oldest verdict must be the one evicted.');

        // The evicted verdict re-pays its lookup; the newest stays contained.
        $dials = count($this->calls);
        $this->assertNull($api->getArtist('99999999-8888-7777-6666-000000000000'));
        $this->assertCount($dials + 1, $this->calls, 'An evicted verdict must re-dial.');
        $this->assertNull($api->getArtist('99999999-8888-7777-6666-000000000512'));
        $this->assertCount($dials + 1, $this->calls, 'A resident verdict stays negative-memoized.');
    }

    /**
     * Age every result-memo entry (phlix-musicbrainz-005) so pins that test
     * the REQUEST-layer memo laws still reach the transport: the bounded
     * MBID-result memo would otherwise answer the repeat lookup outright.
     * With the fake clock this advances "now" one millisecond past the
     * furthest stored expiry — the same lapse the reflection age of old
     * forced by rewriting the expiry field, now through the public seam.
     */
    private function ageResultMemo(): void
    {
        $horizon = 0;
        foreach (MusicBrainzApi::processStateForTesting()['resultMemo'] as $entry) {
            $horizon = max($horizon, (int) $entry['expiresAtHrMs']);
        }

        if ($horizon > 0) {
            $this->now = $horizon + 1;
        }
    }

    public function testEtagConditionalGetServesCachedBodyOn304(): void
    {
        $body = '{"id":"14652a6d-3c79-cb58-72e1-29a99be739e4","name":"Etagged Artist"}';
        $api = $this->api(static function (int $n) use ($body): HttpResponse {
            if ($n === 1) {
                return new HttpResponse(200, $body, ['etag' => 'W/"v1"']);
            }

            return new HttpResponse(304, null);
        });

        $first = $api->getArtist('14652a6d-3c79-cb58-72e1-29a99be739e4');
        $this->assertSame('Etagged Artist', $first['name'] ?? null);

        $this->ageResultMemo();

        $second = $api->getArtist('14652a6d-3c79-cb58-72e1-29a99be739e4');
        $this->assertSame('Etagged Artist', $second['name'] ?? null, 'The 304 must be served from the ETag memo.');
        $this->assertSame('W/"v1"', $this->calls[1]['headers']['If-None-Match'] ?? null, 'Revalidation must send If-None-Match.');
    }

    public function testCoverArtIsMemoizedPerRelease(): void
    {
        $api = $this->api(static fn (int $n): HttpResponse => HttpResponse::fromBody(
            json_encode(['images' => [['front' => true, 'image' => 'https://covers.coverartarchive.org/i/image-1']]])
        ));

        $a1 = $api->getFrontCover('094ec1a7-6fea-aae2-2781-9f166f0b2e95');
        // One listing fetch + one image fetch.
        $this->assertCount(2, $this->calls);
        $a2 = $api->getFrontCover('094ec1a7-6fea-aae2-2781-9f166f0b2e95');
        $this->assertSame($a1, $a2);
        $this->assertCount(2, $this->calls, 'Cover resolution for the same release must not be re-fetched.');
    }

    public function testEtagMemoSkipsBodiesAboveTheByteCeiling(): void
    {
        // M-MUSICBRAINZ-33: the count bound says nothing about bytes. A body past the
        // memo ceiling must not be retained — the revalidation miss is
        // cheaper than pinning a multi-hundred-KB string in a resident
        // worker. The observable law: the follow-up dial carries NO
        // If-None-Match, because nothing was memorized to revalidate.
        $huge = '{"id":"14652a6d-3c79-cb58-72e1-29a99be739e4","name":"' . str_repeat('x', 300 * 1024) . '"}';
        $this->assertGreaterThan(262144, strlen($huge), 'Fixture must sit above the 256 KiB memo ceiling.');

        $api = $this->api(static fn (int $n): HttpResponse => new HttpResponse(200, $huge, ['etag' => 'W/"big"']));

        $first = $api->getArtist('14652a6d-3c79-cb58-72e1-29a99be739e4');
        $second = $api->getArtist('14652a6d-3c79-cb58-72e1-29a99be739e4');
        $this->assertSame($first, $second, 'Serving stays correct; only the retention is refused.');
        $this->assertCount(2, $this->calls);
        $this->assertArrayNotHasKey(
            'If-None-Match',
            $this->calls[1]['headers'],
            'An over-ceiling body must never enter the memo, so revalidation cannot be attempted.'
        );
    }

    public function testSmallEtagBodyStillEntersTheMemoUnderTheCeiling(): void
    {
        // The ceiling-side twin of the skip law: a body at 256 KiB minus one
        // is normal working set and must keep its conditional revalidation.
        $fits = '{"id":"14652a6d-3c79-cb58-72e1-29a99be739e4","name":"' . str_repeat('x', 262144 - 120) . '"}';
        $this->assertLessThanOrEqual(262144, strlen($fits));

        $api = $this->api(static function (int $n) use ($fits): HttpResponse {
            if ($n === 1) {
                return new HttpResponse(200, $fits, ['etag' => 'W/"fits"']);
            }

            return new HttpResponse(304, null);
        });

        $this->assertNotEmpty($api->getArtist('14652a6d-3c79-cb58-72e1-29a99be739e4'));
        $this->ageResultMemo();
        $second = $api->getArtist('14652a6d-3c79-cb58-72e1-29a99be739e4');
        $this->assertArrayHasKey('If-None-Match', $this->calls[1]['headers'], 'Sub-ceiling bodies keep revalidating.');
        $this->assertSame(json_decode($fits, true)['name'], $second['name'] ?? null, 'The 304 serves from the memo.');
    }

    public function testTransientCoverBlipIsBoundedByExpiryAndHeals(): void
    {
        // M-MUSICBRAINZ-34: a failed cover resolution must not fossilize as permanent
        // no-art. Null (no-art-or-failed) entries stay memoized only while
        // their expiry window is open; a shaped entry WITHOUT an expiry on a
        // null is the unbounded-fossil state this law kills.
        $goodListing = json_encode([
            'images' => [['front' => true, 'image' => 'https://covers.coverartarchive.org/i/ok']],
        ]);
        $api = $this->api(static function (int $n) use ($goodListing): HttpResponse {
            if ($n === 1) {
                return new HttpResponse(500, null); // archive blip
            }

            return HttpResponse::fromBody($goodListing); // later: listing + image
        });

        $mbid = '094ec1a7-6fea-aae2-2781-9f166f0b2e95';
        $this->assertNull($api->getFrontCover($mbid));
        $this->assertNull($api->getFrontCover($mbid));
        $this->assertCount(1, $this->calls, 'Within the window even a failure memo short-circuits re-fetches.');

        $entry = MusicBrainzApi::processStateForTesting()['coverMemo'][$mbid] ?? null;
        $this->assertIsArray($entry, 'Cover memo entries must be shaped (art plus expiry).');
        $this->assertArrayHasKey('expiresAtHrMs', $entry);
        $this->assertIsInt(
            $entry['expiresAtHrMs'],
            'A null cover entry must carry a bounded expiry, never live forever.'
        );

        // Age it past the window on the fake clock (same lapse the old
        // reflection write of 1 forced, now through the seam).
        $this->now = (int) $entry['expiresAtHrMs'] + 1;

        $art = $api->getFrontCover($mbid);
        $this->assertNotNull($art, 'An expired null entry must re-resolve, letting a blip heal.');
        $this->assertCount(3, $this->calls, 'Re-resolution costs one listing and one image dial.');

        $after = MusicBrainzApi::processStateForTesting()['coverMemo'][$mbid] ?? null;
        $this->assertIsArray($after);
        $this->assertArrayHasKey('expiresAtHrMs', $after);
        $this->assertNull(
            $after['expiresAtHrMs'],
            'Successful art entries stay memoized indefinitely (no expiry), bounded only by FIFO and bytes.'
        );
    }

    public function testOversizedCoverRenditionIsServedButNotMemoized(): void
    {
        // M-MUSICBRAINZ-34 byte budget: an art blob above the per-entry ceiling is
        // returned to the caller but not retained — count AND bytes bound
        // the memo, so a rendition set can never balloon a resident worker.
        // 3 MiB + 1 raw becomes a base64 string past the 4 MiB ceiling while
        // staying under the 10 MiB transport cap.
        $raw = str_repeat('y', 3 * 1024 * 1024 + 1);
        $this->assertGreaterThan(4 * 1024 * 1024, strlen(base64_encode($raw)));

        $listing = json_encode([
            'images' => [['front' => true, 'image' => 'https://covers.coverartarchive.org/i/big']],
        ]);
        $api = $this->api(static function (int $n, string $url) use ($listing, $raw): HttpResponse {
            if (str_contains($url, 'coverartarchive.org/release/')) {
                return HttpResponse::fromBody($listing);
            }

            return HttpResponse::fromBody($raw);
        });

        $mbid = '4a3e8f1c-2b77-4e52-9a1a-6d0f2f7b3c11';
        $first = $api->getFrontCover($mbid);
        $this->assertNotNull($first);
        $this->assertCount(2, $this->calls);

        $second = $api->getFrontCover($mbid);
        $this->assertSame($first, $second, 'Serving stays correct; only the retention is refused.');
        // The listing leg now rides the result memo (phlix-musicbrainz-005):
        // re-resolution costs the rendition dial alone (disclosed 4 -> 3).
        $this->assertCount(3, $this->calls, 'Only the unretained rendition re-dials.');

        $this->assertArrayNotHasKey(
            $mbid,
            MusicBrainzApi::processStateForTesting()['coverMemo'],
            'The over-ceiling blob must not sit in the memo.'
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function providePoisonedEtags(): array
    {
        return [
            'CRLF header splice' => ["W/\"v1\"\r\nX-Injected: 1"],
            'bare LF' => ["\"v1\"\n"],
            'bare CR' => ["\"v1\"\r"],
            'horizontal tab' => ["\"v\t1\""],
            'DEL' => ["\"v\x7F1\""],
            'C1 NEL (UTF-8 encoded)' => ["\"v\u{0085}1\""],
            'malformed UTF-8' => ["\"v\xFF1\""],
        ];
    }

    /**
     * MBS-18 header-custody law, second path: a memoized ETag is re-gated
     * before it is replayed as If-None-Match. A poisoned entry is rejected
     * (no conditional header on the wire) AND dropped (the memo no longer
     * holds it, so a 304 can never be served from its body).
     *
     * @see self::providePoisonedEtags()
     */
    #[DataProvider('providePoisonedEtags')]
    public function testPoisonedStoredEtagIsRejectedAndDroppedBeforeReplay(string $poisoned): void
    {
        $mbid = '14652a6d-3c79-cb58-72e1-29a99be739e4';
        $body = '{"id":"' . $mbid . '","name":"Poisoned Artist"}';
        $api = $this->api(static function (int $n) use ($body, $poisoned): HttpResponse {
            if ($n === 1) {
                return new HttpResponse(200, $body, ['etag' => $poisoned]);
            }

            return new HttpResponse(304, null);
        });

        $this->assertSame('Poisoned Artist', $api->getArtist($mbid)['name'] ?? null, 'First fetch serves normally.');

        $before = MusicBrainzApi::processStateForTesting()['etagStore'];
        $this->assertCount(1, $before, 'Fixture premise: the poisoned entry reached the memo.');

        $this->ageResultMemo();
        $second = $api->getArtist($mbid);

        $this->assertCount(2, $this->calls);
        $this->assertArrayNotHasKey(
            'If-None-Match',
            $this->calls[1]['headers'],
            'A control-bearing or undecodable ETag must never be replayed as an outbound header.'
        );
        foreach ($this->calls[1]['headers'] as $value) {
            $this->assertStringNotContainsString($poisoned, $value, 'No header may carry the poisoned bytes.');
        }
        $this->assertSame([], MusicBrainzApi::processStateForTesting()['etagStore'], 'The poisoned memo entry must be dropped, not merely skipped.');
        $this->assertNotSame(
            'Poisoned Artist',
            $second['name'] ?? null,
            'With the entry dropped, a 304 cannot be served from the poisoned memo body.'
        );
    }

    public function testNulBearingStoredEtagIsRejectedAndDropped(): void
    {
        // Built at runtime: PHPUnit data sets reject NUL bytes in fixtures.
        $this->testPoisonedStoredEtagIsRejectedAndDroppedBeforeReplay('"v' . chr(0) . '1"');
    }

    public function testMemoHealsWithACleanEtagAfterAPoisonedEntryIsDropped(): void
    {
        // The drop is not a fossil: the unconditional re-fetch that replaces
        // the poisoned entry memoizes its clean ETag, and revalidation resumes.
        $mbid = '14652a6d-3c79-cb58-72e1-29a99be739e4';
        $api = $this->api(static function (int $n) use ($mbid): HttpResponse {
            return match ($n) {
                1 => new HttpResponse(200, '{"id":"' . $mbid . '","name":"Old"}', ['etag' => "W/\"v1\"\r\nX: y"]),
                2 => new HttpResponse(200, '{"id":"' . $mbid . '","name":"Fresh"}', ['etag' => 'W/"v2"']),
                default => new HttpResponse(304, null),
            };
        });

        $api->getArtist($mbid);
        $this->ageResultMemo();
        $this->assertSame('Fresh', $api->getArtist($mbid)['name'] ?? null);
        $this->ageResultMemo();
        $third = $api->getArtist($mbid);

        $this->assertArrayNotHasKey('If-None-Match', $this->calls[1]['headers']);
        $this->assertSame('W/"v2"', $this->calls[2]['headers']['If-None-Match'] ?? null, 'Clean ETags keep revalidating.');
        $this->assertSame('Fresh', $third['name'] ?? null, 'The 304 serves from the re-memoized clean body.');
    }
}
