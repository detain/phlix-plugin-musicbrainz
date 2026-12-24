<?php

/**
 * Additional MusicBrainzApi unit tests for uncovered methods.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use PHPUnit\Framework\TestCase;
use Phlix\Plugin\MusicBrainz\MusicBrainzApi;
use Phlix\Plugin\MusicBrainz\HttpClientInterface;
use Phlix\Plugin\MusicBrainz\HttpResponse;

final class MusicBrainzApiUncoveredTest extends TestCase
{

    protected function setUp(): void
    {
        parent::setUp();

        // Drop the process-wide backoff/memo state so each test starts clean.
        \Phlix\Plugin\MusicBrainz\MusicBrainzApi::clearProcessState();
    }
    public function testGetRecordingReturnsNullOnFailure(): void
    {
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                return HttpResponse::failure();
            }
        };

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 0);
        $result = $api->getRecording('54736453-1283-7eb6-02ab-1bae8501ee4c');

        $this->assertNull($result);
    }

    public function testGetRecordingReturnsDataOnSuccess(): void
    {
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                if (str_contains($url, '/recording/54736453-1283-7eb6-02ab-1bae8501ee4c')) {
                    return HttpResponse::fromBody(is_string(json_encode([
                        'id' => '54736453-1283-7eb6-02ab-1bae8501ee4c',
                        'title' => 'Test Recording',
                        'length' => 200000,
                    ])) ? (string)json_encode([
                        'id' => '54736453-1283-7eb6-02ab-1bae8501ee4c',
                        'title' => 'Test Recording',
                        'length' => 200000,
                    ]) : null);
                }
                return HttpResponse::failure();
            }
        };

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 0);
        $result = $api->getRecording('54736453-1283-7eb6-02ab-1bae8501ee4c');

        $this->assertNotNull($result);
        $this->assertSame('54736453-1283-7eb6-02ab-1bae8501ee4c', $result['id']);
        $this->assertSame('Test Recording', $result['title']);
    }

    public function testGetReleaseReturnsNullOnFailure(): void
    {
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                return HttpResponse::failure();
            }
        };

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 0);
        $result = $api->getRelease('54736453-1283-7eb6-02ab-1bae8501ee4c');

        $this->assertNull($result);
    }

    public function testGetReleaseReturnsDataOnSuccess(): void
    {
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                if (str_contains($url, '/release/54736453-1283-7eb6-02ab-1bae8501ee4c')) {
                    return HttpResponse::fromBody(is_string(json_encode([
                        'id' => '54736453-1283-7eb6-02ab-1bae8501ee4c',
                        'title' => 'Test Release',
                        'date' => '2024-01-01',
                    ])) ? (string)json_encode([
                        'id' => '54736453-1283-7eb6-02ab-1bae8501ee4c',
                        'title' => 'Test Release',
                        'date' => '2024-01-01',
                    ]) : null);
                }
                return HttpResponse::failure();
            }
        };

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 0);
        $result = $api->getRelease('54736453-1283-7eb6-02ab-1bae8501ee4c');

        $this->assertNotNull($result);
        $this->assertSame('54736453-1283-7eb6-02ab-1bae8501ee4c', $result['id']);
        $this->assertSame('Test Release', $result['title']);
    }

    public function testGetCoverArtHandlesException(): void
    {
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                // Return malformed data that causes JSON decode issues in real scenario
                if (str_contains($url, 'coverartarchive.org')) {
                    throw new \RuntimeException('Network error');
                }
                return HttpResponse::failure();
            }
        };

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 0);
        $result = $api->getCoverArt('46e86bb0-da81-fc70-4f3a-17ae0ab7c8e2');

        $this->assertNull($result);
    }

    public function testGetCoverArtHandlesInvalidJson(): void
    {
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                if (str_contains($url, 'coverartarchive.org')) {
                    return HttpResponse::fromBody(is_string('not valid json {') ? (string)'not valid json {' : null);
                }
                return HttpResponse::failure();
            }
        };

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 0);
        $result = $api->getCoverArt('46e86bb0-da81-fc70-4f3a-17ae0ab7c8e2');

        $this->assertNull($result);
    }

    public function testGetFrontCoverReturnsNullWhenNoImages(): void
    {
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                if (str_contains($url, 'coverartarchive.org')) {
                    return HttpResponse::fromBody(is_string(json_encode(['images' => []])) ? (string)json_encode(['images' => []]) : null);
                }
                return HttpResponse::failure();
            }
        };

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 0);
        $result = $api->getFrontCover('46e86bb0-da81-fc70-4f3a-17ae0ab7c8e2');

        $this->assertNull($result);
    }

    public function testGetFrontCoverFallsBackToPrimaryImage(): void
    {
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                // Image URLs are on-host (https *.coverartarchive.org), so the
                // binary branch must be checked before the list branch.
                if (str_contains($url, '/image-7')) {
                    return HttpResponse::fromBody(is_string('fake-image-binary-data') ? (string)'fake-image-binary-data' : null);
                }
                if (str_contains($url, 'coverartarchive.org')) {
                    return HttpResponse::fromBody(is_string(json_encode([
                        'images' => [
                            ['front' => false, 'types' => ['Primary'], 'image' => 'https://covers.coverartarchive.org/release/46e86bb0-da81-fc70-4f3a-17ae0ab7c8e2/image-7'],
                        ],
                    ])) ? (string)json_encode([
                        'images' => [
                            ['front' => false, 'types' => ['Primary'], 'image' => 'https://covers.coverartarchive.org/release/46e86bb0-da81-fc70-4f3a-17ae0ab7c8e2/image-7'],
                        ],
                    ]) : null);
                }
                return HttpResponse::failure();
            }
        };

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 0);
        $result = $api->getFrontCover('46e86bb0-da81-fc70-4f3a-17ae0ab7c8e2');

        $this->assertNotNull($result);
        $this->assertIsString($result);
        // Should be base64 encoded
        $decoded = base64_decode($result);
        $this->assertSame('fake-image-binary-data', $decoded);
    }

    public function testGetFrontCoverUsesFirstImageAsFallback(): void
    {
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                if (str_contains($url, '/image-9')) {
                    return HttpResponse::fromBody(is_string('fake-image-data') ? (string)'fake-image-data' : null);
                }
                if (str_contains($url, 'coverartarchive.org')) {
                    return HttpResponse::fromBody(is_string(json_encode([
                        'images' => [
                            ['front' => false, 'image' => 'https://covers.coverartarchive.org/release/46e86bb0-da81-fc70-4f3a-17ae0ab7c8e2/image-9'],
                        ],
                    ])) ? (string)json_encode([
                        'images' => [
                            ['front' => false, 'image' => 'https://covers.coverartarchive.org/release/46e86bb0-da81-fc70-4f3a-17ae0ab7c8e2/image-9'],
                        ],
                    ]) : null);
                }
                return HttpResponse::failure();
            }
        };

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 0);
        $result = $api->getFrontCover('46e86bb0-da81-fc70-4f3a-17ae0ab7c8e2');

        $this->assertNotNull($result);
    }

    public function testGetReturnsEmptyArrayOnException(): void
    {
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                throw new \RuntimeException('Network failure');
            }
        };

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 0);
        $result = $api->searchArtists('test');

        $this->assertSame([], $result);
    }

    public function testGetReturnsEmptyArrayOnInvalidJson(): void
    {
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                return HttpResponse::fromBody(is_string('not json') ? (string)'not json' : null);
            }
        };

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 0);
        $result = $api->searchArtists('test');

        $this->assertSame([], $result);
    }

    /**
     * [S-musicbrainz-19] the pacing law of $nextSlotHrMsByHost, told without
     * any wall-clock ceiling: every exchange reserves the slot AFTER it
     * (slot + delay), so the following call's park equals the reservation's
     * remaining depth — exactly 1000ms, then 2000ms with the seam sleeper
     * freezing time — and a call arriving at/after the reserved slot pays
     * nothing. The old version of this pin measured usleep() drift
     * (<50ms / >=90ms); the clock seam makes the same law assertable as
     * exact integers.
     */
    public function testNextSlotReservationParksFollowUpCallsWithoutWallClockCeilings(): void
    {
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                return HttpResponse::fromBody((string) json_encode(['artists' => []]));
            }
        };

        $waits = [];
        $sleeper = static function (int $ms) use (&$waits): void {
            $waits[] = $ms;
        };
        $clock = new class {
            public int $t = 100000;
        };

        $api = new MusicBrainzApi(
            $httpClient,
            'Test/1.0 (test@example.com)',
            1000,
            null,
            $sleeper,
            static fn (): int => $clock->t
        );

        // First call at a clear slot dispatches immediately and reserves now+delay.
        // (delay 1000, not 100: parseRateLimitDelay clamps sub-MIN values up to
        // MIN_RATE_LIMIT_DELAY_MS=1000, and a silent clamp was this pin's old
        // fuzz's quiet partner — exact integers demand the true effective delay.)
        $api->searchArtists('test1');
        $this->assertSame([], $waits, 'A clear slot never parks.');
        $this->assertSame(
            101000,
            MusicBrainzApi::processStateForTesting()['nextSlotHrMsByHost']['musicbrainz.org'],
            'The exchange reserves slot + delay up front.'
        );

        // Frozen clock: the follow-up pays the reservation's exact depth.
        $api->searchArtists('test2');
        $api->searchArtists('test3');
        $this->assertSame(
            [1000, 2000],
            $waits,
            'Stacking reservations pay exactly 1000ms then 2000ms — no timing fuzz.'
        );

        // Time finally passes: a call arriving at the reserved slot is on time.
        $clock->t = 103000;
        $api->searchArtists('test4');
        $this->assertSame([1000, 2000], $waits, 'A call at/after the reserved slot does not park.');
    }

    /**
     * MBS-1: the pacing slot is reserved before the sleep yields, so
     * overlapping entrants (the sleeper here does not advance time, as when
     * several coroutines all park before any resumes) stack one delay apart
     * rather than all waiting the same stale amount and co-firing.
     */
    public function testOverlappingEntrantsStackPacingSlots(): void
    {
        $waits = [];
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                return HttpResponse::fromBody((string)json_encode(['artists' => []]));
            }
        };
        $sleeper = static function (int $ms) use (&$waits): void {
            $waits[] = $ms;
        };

        $a = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 1000, null, $sleeper);
        $b = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 1000, null, $sleeper);
        $a->searchArtists('one');
        $b->searchArtists('two');
        $a->searchArtists('three');

        $this->assertCount(2, $waits, 'First entrant dispatches immediately');
        $this->assertEqualsWithDelta(1000, $waits[0], 50);
        $this->assertEqualsWithDelta(2000, $waits[1], 50);
        $this->assertGreaterThan($waits[0] + 900, $waits[1], 'Entrants must stack, never co-fire');
    }

    /**
     * M-MUSICBRAINZ-32: the previous version of this test used a mock that
     * THREW on limit>100 — but MusicBrainzApi::get() swallows every
     * Throwable and returns [] — so `assertSame([], $result)` held even if
     * the cap regressed. The mock cannot fail. This version CAPTURES the
     * outgoing query limit for all three search endpoints and pins both the
     * ceiling (200 -> 100) and the floor the docblocks promise (0/-5 -> 1),
     * so any clamp regression reddens the exact captured value.
     */
    public function testSearchLimitsAreClampedToTheDocumentedRange(): void
    {
        $recorder = new class implements HttpClientInterface {
            /** @var list<int|string|null> */
            public array $limits = [];

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->limits[] = $query['limit'] ?? null;

                return HttpResponse::fromBody('{"artists": [], "releases": [], "recordings": []}');
            }
        };

        $api = new MusicBrainzApi($recorder, 'Test/1.0 (https://example.invalid)', 0);
        $api->searchArtists('test', 200);
        $api->searchReleases('test', -5);
        $api->searchRecordings('test', 0);

        $this->assertSame([100, 1, 1], $recorder->limits);
    }

    /**
     * [S-musicbrainz-04] / phlix-musicbrainz-003 permit leg: the SV-4.5
     * per-host limiter permit must bound only the live exchange — never a
     * pacing park. Driven inside a coroutine venue, the second call's park
     * is observed while the limiter channel still holds ALL
     * MAX_CONCURRENT_PER_HOST tokens (the old order acquired the permit
     * first and parked inside it, stranding one token across every park and
     * reddening this exact probe).
     *
     * Dual venue: real ext-swoole drives Swoole\Coroutine\run(); benches
     * without it (CI test.yml installs no swoole) borrow the bootstrap
     * CoroutineVenueDouble's cid counter plus a guarded presence-only alias
     * for the channel, whose stats()['queue_num'] mirrors real token
     * semantics. Both benches run the identical timeline.
     */
    public function testLimiterPermitIsNeverHeldAcrossPacingPark(): void
    {
        $events = [];
        $record = static function (string $event) use (&$events): void {
            $events[] = $event;
        };

        $client = new class ($record) implements HttpClientInterface {
            /** @var \Closure(string):void */
            private $record;

            /** @param \Closure(string):void $record */
            public function __construct(\Closure $record)
            {
                $this->record = $record;
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                ($this->record)('dial');

                return HttpResponse::fromBody((string) json_encode(['artists' => []]));
            }
        };

        $sleeper = static function (int $ms) use ($record): void {
            $record('park');
            $tokens = MusicBrainzApi::processStateForTesting()['limiterFreeTokensByHost']['musicbrainz.org'] ?? null;
            $record('tokens:' . ($tokens === null ? 'null' : (string) $tokens));
        };

        $api = new MusicBrainzApi($client, 'Test/1.0 (test@example.com)', 1100, null, $sleeper);

        $flow = static function () use ($api): void {
            // No-op seam never advances time: call two always owes call
            // one's full reserved park.
            $api->searchArtists('one');
            $api->searchArtists('two');
        };

        if (extension_loaded('swoole')) {
            \Swoole\Coroutine\run($flow);
        } else {
            if (!class_exists(\Swoole\Coroutine\Channel::class)) {
                class_alias(MusicBrainzLimiterChannelDouble::class, \Swoole\Coroutine\Channel::class);
            }

            \Swoole\Coroutine::$cid = 1;
            try {
                $flow();
            } finally {
                \Swoole\Coroutine::$cid = -1;
            }
        }

        $this->assertSame(
            ['dial', 'park', 'tokens:2', 'dial'],
            $events,
            'The park must happen with all limiter tokens free, then the permit acquired, then the exchange dialed.'
        );
    }
}

/**
 * Presence-only double for Swoole\Coroutine\Channel, aliased over the real
 * class name ONLY on benches without ext-swoole by the [S-musicbrainz-04]
 * permit-order pin. Mirrors the real channel's token semantics (push grants,
 * pop consumes, stats()['queue_num'] reports free tokens) without a
 * scheduler; the pin never empties the channel, so the blocking legs of the
 * real API are deliberately not modeled.
 */
final class MusicBrainzLimiterChannelDouble
{
    private int $tokens = 0;

    public function __construct(private int $capacity = 1)
    {
    }

    public function push($data, ?float $timeout = -1): bool
    {
        $this->tokens++;

        return true;
    }

    /**
     * @return mixed
     */
    public function pop(?float $timeout = -1)
    {
        if ($this->tokens > 0) {
            $this->tokens--;

            return true;
        }

        return false;
    }

    /**
     * @return array{consumer_num: int, producer_num: int, queue_num: int}
     */
    public function stats(): array
    {
        return ['consumer_num' => 0, 'producer_num' => 0, 'queue_num' => $this->tokens];
    }
}
