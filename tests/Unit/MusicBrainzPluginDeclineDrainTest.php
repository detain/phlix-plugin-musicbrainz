<?php

/**
 * phlix-musicbrainz-011 / -014: declines must not consume the queue.
 *
 * Two laws, one drain:
 *  - Pre-dequeue gate (musicbrainz-011): a tick under a declining
 *    configuration pops NOTHING — the backlog survives a transient decline
 *    (reconfigure window) intact and drains again once settings recover.
 *    The old shape let each armed tick feed one due item into enrichItem's
 *    silent decline, evaporating the whole backlog behind one warning.
 *  - Bounded park-refusal requeue (musicbrainz-014): a leg that hits a
 *    refused backoff park head-reinserts its id with an attempt count (the
 *    typed MusicBrainzParkRefusal is the retryable-decline shape) instead
 *    of collapsing the item into an indistinguishable empty leg. After
 *    MAX_REQUEUE_ATTEMPTS refused parks without a dial the id is dropped
 *    like any other failed leg.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use PHPUnit\Framework\TestCase;
use Phlix\Media\Library\ItemRepository;
use Phlix\Plugin\MusicBrainz\EnrichmentQueue;
use Phlix\Plugin\MusicBrainz\HttpClientInterface;
use Phlix\Plugin\MusicBrainz\HttpResponse;
use Phlix\Plugin\MusicBrainz\MetadataEnricher;
use Phlix\Plugin\MusicBrainz\MusicBrainzApi;
use Phlix\Plugin\MusicBrainz\MusicBrainzPlugin;
use Phlix\Shared\Events\Library\MediaItemAdded;
use Psr\Container\ContainerInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class MusicBrainzPluginDeclineDrainTest extends TestCase
{
    private const VALID_UA = 'PhlixTest/1.0 (https://example.com/contact)';

    protected function setUp(): void
    {
        parent::setUp();

        // Drop the process-wide backoff/memo state so each test starts clean.
        MusicBrainzApi::clearProcessState();
    }

    private function recorder(): object
    {
        return new class extends AbstractLogger {
            /** @var list<string> */
            public array $warnings = [];
            /** @var list<string> */
            public array $errors = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ($level === 'warning') {
                    $this->warnings[] = (string) $message;
                }
                if ($level === 'error') {
                    $this->errors[] = (string) $message;
                }
            }
        };
    }

    private function container(?ItemRepository $repo): ContainerInterface
    {
        return new class ($repo) implements ContainerInterface {
            public function __construct(private ?ItemRepository $repo)
            {
            }

            public function get(string $id): mixed
            {
                if ($id === ItemRepository::class) {
                    return $this->repo;
                }

                return new NullLogger();
            }

            public function has(string $id): bool
            {
                return true;
            }
        };
    }

    private function trackRepo(): ItemRepository
    {
        $repo = $this->createStub(ItemRepository::class);
        $repo->method('findById')->willReturn([
            'id' => 'item-1',
            'name' => 'Test Track',
            'type' => 'track',
            'path' => '/music/a.flac',
            'metadata_json' => json_encode(['artist' => 'Test Artist']),
        ]);

        return $repo;
    }

    private function injectApi(MusicBrainzPlugin $plugin, MusicBrainzApi $api): void
    {
        $ref = new \ReflectionObject($plugin);

        $ref->getProperty('api')->setValue($plugin, $api);
        $settings = $ref->getProperty('settings')->getValue($plugin);
        $logger = $ref->getProperty('logger')->getValue($plugin);
        $logger = $logger instanceof LoggerInterface ? $logger : new NullLogger();
        $ref->getProperty('enricher')->setValue($plugin, new MetadataEnricher($api, $settings, $logger));
    }

    /**
     * Swap in a queue with a controlled clock (same seam as the enrichment
     * window pins) carrying the plugin's current backlog.
     */
    private function injectClockQueue(MusicBrainzPlugin $plugin, float &$now): EnrichmentQueue
    {
        $ref = new \ReflectionObject($plugin);
        $old = $ref->getProperty('queue')->getValue($plugin);

        $queue = new EnrichmentQueue(1.0, 10000, static function () use (&$now): float {
            return $now;
        });
        foreach ($old->pendingIds() as $id) {
            $queue->enqueue($id);
        }

        $ref->getProperty('queue')->setValue($plugin, $queue);

        return $queue;
    }

    /**
     * A transport that fails every exchange (collapse to no-data): the leg
     * completes without persisting anything and never touches the network.
     */
    private function offlineApi(): MusicBrainzApi
    {
        $client = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                return HttpResponse::failure();
            }
        };

        return new MusicBrainzApi($client, self::VALID_UA, 0);
    }

    /**
     * musicbrainz-011, the acceptance arm: an armed timer + a declining
     * configuration must leave the backlog intact, and a re-enable with
     * good settings must drain it again.
     */
    public function testDecliningConfigLeavesBacklogIntactAndRecoveryDrainsIt(): void
    {
        $log = $this->recorder();
        $plugin = new MusicBrainzPlugin(null, $log);

        $armed = false;
        $delCalls = 0;
        $plugin->setDrainTimerSeamsForTesting(
            static function (float $interval, callable $tick) use (&$armed): int {
                $armed = true;

                return 7;
            },
            static function (int $id) use (&$armed, &$delCalls): void {
                $armed = false;
                $delCalls++;
            }
        );

        $plugin->configure([
            'enabled' => true,
            'user_agent' => self::VALID_UA,
            'rate_limit_delay' => 0,
        ]);
        $plugin->onEnable($this->container($this->trackRepo()));

        $plugin->onMediaItemAdded(new MediaItemAdded('item-1', 'lib-1', '/music/a.flac', 'track'));
        $plugin->onMediaItemAdded(new MediaItemAdded('item-2', 'lib-1', '/music/b.flac', 'track'));
        $this->assertSame(2, $plugin->queueSize());
        $this->assertTrue($armed, 'Enqueue arms the drain timer.');

        // Transient decline: a reconfigure that fails the UA gate. configure()
        // re-arms against the carried backlog.
        $plugin->configure([
            'enabled' => true,
            'user_agent' => 'no-contact',
            'rate_limit_delay' => 0,
        ]);
        $this->assertTrue($armed, 'A carry-over backlog re-arms the timer even under a decline.');

        // Ticks under the decline consume NOTHING — the old bug popped one
        // due item per tick into enrichItem's silent null.
        $this->assertFalse($plugin->drainOne(), 'A declining tick dispatches nothing.');
        $this->assertSame(2, $plugin->queueSize(), 'The backlog must survive the decline intact.');
        $this->assertFalse($plugin->drainOne(), 'Second declining tick: still nothing consumed.');
        $this->assertSame(2, $plugin->queueSize());
        $this->assertTrue($armed, 'A NON-empty queue under a decline keeps the timer armed — it is what notices recovery.');

        $declines = array_values(array_filter(
            $log->warnings,
            static fn (string $m): bool => str_contains($m, 'drain declined')
        ));
        $this->assertCount(1, $declines, 'The drain decline speaks exactly once per latch period.');

        // Recovery: re-enable with a valid UA — the same items still drain.
        // configure() rebuilds the API, so re-inject the offline client after
        // it (the recovery legs must never touch the network).
        $plugin->configure([
            'enabled' => true,
            'user_agent' => self::VALID_UA,
            'rate_limit_delay' => 0,
        ]);
        $this->injectApi($plugin, $this->offlineApi());
        $now = 0.0;
        $queue = $this->injectClockQueue($plugin, $now);
        $this->assertSame(['item-1', 'item-2'], $queue->pendingIds(), 'Recovery carries the same FIFO backlog.');

        $this->assertTrue($plugin->drainOne(), 'After recovery the head item dispatches.');
        $this->assertSame(1, $plugin->queueSize(), 'Only the dispatched item left the queue.');
        $now = 1.0;
        $this->assertTrue($plugin->drainOne(), 'The second carried item drains too.');
        $this->assertSame(0, $plugin->queueSize());
    }

    /**
     * musicbrainz-011 belt: the decline gate runs BEFORE the dequeue, and the
     * idle law of phlix-musicbrainz-046 is not weakened by the gate — an
     * armed tick that finds the queue EMPTY under a decline still ends the
     * backlog.
     */
    public function testDeclinedIdleTickStillDisarmsOnEmptyQueue(): void
    {
        $log = $this->recorder();
        $plugin = new MusicBrainzPlugin(null, $log);

        $armed = false;
        $delCalls = [];
        $plugin->setDrainTimerSeamsForTesting(
            static function (float $interval, callable $tick) use (&$armed): int {
                $armed = true;

                return 9;
            },
            static function (int $id) use (&$armed, &$delCalls): void {
                $armed = false;
                $delCalls[] = $id;
            }
        );

        // Configure a decline (junk UA fails the gate) and force the armed
        // state the way the lifecycle pins do — an arm that predates the
        // decline, over a queue a sibling coroutine has since emptied.
        $plugin->configure(['enabled' => true, 'user_agent' => 'no-contact', 'rate_limit_delay' => 0]);

        $mirror = new \ReflectionObject($plugin);
        $mirror->getProperty('drainTimerId')->setValue($plugin, 9);
        $mirror->getProperty('drainTimerStarted')->setValue($plugin, true);
        $armed = true;

        $this->assertSame(0, $plugin->queueSize(), 'The queue is empty under the decline.');

        $this->assertFalse($plugin->drainOne(), 'A declined empty tick dispatches nothing.');
        $this->assertFalse($armed, 'An armed declined tick that finds the queue empty still ends the backlog.');
        $this->assertSame([9], $delCalls);
        $declines = array_values(array_filter(
            $log->warnings,
            static fn (string $m): bool => str_contains($m, 'drain declined')
        ));
        $this->assertCount(1, $declines, 'The decline still speaks exactly once.');
    }

    /**
     * musicbrainz-014, the acceptance arm: a park refusal head-reinserts the
     * item with an attempt count (the typed retryable-decline shape, not the
     * collapse) and a bounded number of refused legs drops it.
     */
    public function testParkRefusalHeadRequeuesWithAttemptCountThenDrops(): void
    {
        $log = $this->recorder();
        $plugin = new MusicBrainzPlugin(null, $log);
        $plugin->configure([
            'enabled' => true,
            'user_agent' => self::VALID_UA,
            'auto_enrich' => true,
            'fetch_album_art' => false,
            'search_depth' => 'fast',
            'rate_limit_delay' => 0,
        ]);

        // Transport that answers ONE 429 (opening a Retry-After window on the
        // seam clock) and must never be dialed again: every later leg hits
        // the refused-park throw before the transport.
        $client = new class implements HttpClientInterface {
            public int $dialed = 0;

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->dialed++;

                return new HttpResponse(429, null, ['retry-after' => '5']);
            }
        };

        $clock = new class {
            public int $t = 100000;
        };
        // Production sleeper (no seam) + delay 0 => an open multi-second
        // window is REFUSED outside a coroutine (phlix-musicbrainz-003).
        $api = new MusicBrainzApi($client, self::VALID_UA, 0, null, null, static fn (): int => $clock->t);

        // Open the window through the API itself, exactly as a real climb does.
        $api->searchArtists('warm');
        $this->assertSame(1, $client->dialed);

        $this->injectApi($plugin, $api);
        $plugin->onEnable($this->container($this->trackRepo()));

        $now = 0.0;
        $queue = $this->injectClockQueue($plugin, $now);

        $plugin->onMediaItemAdded(new MediaItemAdded('item-1', 'lib-1', '/music/a.flac', 'track'));

        // Tick 1: the leg's first API call hits the refused park. The item
        // must NOT be consumed — it goes back at the head with attempt 1.
        $this->assertTrue($plugin->drainOne(), 'The refused leg still reports its dispatch.');
        $this->assertSame(1, $queue->size(), 'A refused park must requeue, not consume the item.');
        $this->assertSame(['item-1'], $queue->pendingIds(), 'The refusal reinserts at the head.');
        $this->assertSame(1, $queue->attemptsFor('item-1'), 'The requeue stamps the attempt count.');
        $this->assertSame(0, $plugin->inFlightCount(), 'The refused leg must free its window slot.');
        $requeues = array_values(array_filter($log->warnings, static fn (string $m): bool => str_contains($m, 'requeued for retry')));
        $this->assertCount(1, $requeues, 'The retryable decline speaks once per refusal.');
        $this->assertSame(1, $client->dialed, 'The refusal fires before the transport — no dial was paid.');

        // Tick 2: still refused, attempt 2.
        $now = 1.0;
        $this->assertTrue($plugin->drainOne());
        $this->assertSame(1, $queue->size());
        $this->assertSame(2, $queue->attemptsFor('item-1'));

        // Tick 3: the bound is reached — dropped like any other failed leg,
        // with its own error line. The queue must not loop forever.
        $now = 2.0;
        $this->assertTrue($plugin->drainOne());
        $this->assertSame(0, $queue->size(), 'The bounded requeue drops the item on the third refusal.');
        $this->assertSame(0, $queue->attemptsFor('item-1'), 'The drop clears the counter.');
        $drops = array_values(array_filter($log->errors, static fn (string $m): bool => str_contains($m, 'dropped after bounded retries')));
        $this->assertCount(1, $drops);
        $this->assertSame(1, $client->dialed, 'Refused legs never pay a dial.');
    }

    /**
     * musicbrainz-014 companion: a leg that DIALS (success or genuine
     * failure) clears the attempt budget, and a fresh enqueue restarts it —
     * the bound counts refused parks, not lifetime appearances.
     */
    public function testDialledLegAndFreshEnqueueRestartTheRequeueBudget(): void
    {
        $now = 0.0;
        $queue = new EnrichmentQueue(1.0, 10000, static function () use (&$now): float {
            return $now;
        });

        $queue->enqueue('a');
        $queue->enqueue('b');

        // Refused park cycle 1: dispatch a, requeue it at the head.
        $this->assertSame('a', $queue->dequeueDue());
        $this->assertSame(['b'], $queue->pendingIds());
        $this->assertTrue($queue->requeueHead('a'));
        $this->assertSame(['a', 'b'], $queue->pendingIds(), 'The refusal reinserts at the head.');
        $this->assertSame(1, $queue->attemptsFor('a'));
        $this->assertTrue($queue->completeLeg('a'), 'The requeued id must still own its slot until released.');
        $this->assertSame(1, $queue->attemptsFor('a'), 'A requeue + release keeps the budget.');

        // Refused park cycle 2 ends in a DIALLED leg (the item leaves the
        // queue on completion): the counter clears with it.
        $now = 1.0;
        $this->assertSame('a', $queue->dequeueDue());
        $this->assertSame(['b'], $queue->pendingIds());
        $this->assertTrue($queue->completeLeg('a'));
        $this->assertSame(0, $queue->attemptsFor('a'), 'A dialled leg clears the counter.');

        // Fresh enqueue of the same id restarts from zero.
        $this->assertTrue($queue->enqueue('a'));
        $this->assertSame(0, $queue->attemptsFor('a'));
    }

    /**
     * musicbrainz-014 belt: the attempt bound is honoured per id — one
     * item's refusals must not spend another's budget.
     */
    public function testRequeueBoundIsPerId(): void
    {
        $queue = new EnrichmentQueue(1.0, 10000, static fn (): float => 0.0);
        $queue->enqueue('a');

        $this->assertSame('a', $queue->dequeueDue());
        $this->assertTrue($queue->requeueHead('a'));
        $this->assertSame(1, $queue->attemptsFor('a'));

        // A second id, dispatched and refused, starts its own budget.
        $queue->adoptInFlight('b');
        $this->assertTrue($queue->requeueHead('b'));
        $this->assertSame(1, $queue->attemptsFor('b'));
        $this->assertSame(1, $queue->attemptsFor('a'), 'The budgets are per id.');
        $this->assertSame(['b', 'a'], $queue->pendingIds(), 'Both refusals sit at the head in LIFO-of-refusals order.');
    }
}
