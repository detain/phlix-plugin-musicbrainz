<?php

/**
 * Additional MusicBrainzPlugin unit tests for uncovered methods.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use PHPUnit\Framework\TestCase;
use Phlix\Plugin\MusicBrainz\MusicBrainzPlugin;
use Phlix\Plugin\MusicBrainz\MusicBrainzSettings;
use Phlix\Shared\Events\Library\MediaItemAdded;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

final class MusicBrainzPluginUncoveredTest extends TestCase
{

    protected function setUp(): void
    {
        parent::setUp();

        // Drop the process-wide backoff/memo state so each test starts clean.
        \Phlix\Plugin\MusicBrainz\MusicBrainzApi::clearProcessState();
    }
    public function testOnDisableClearsItemRepository(): void
    {
        $plugin = new MusicBrainzPlugin();

        // Configure and enable the plugin
        $plugin->configure([
            'enabled' => true,
            'user_agent' => 'Test/1.0 (https://example.com/contact)',
        ]);

        // Use reflection to set the itemRepository to a mock ItemRepository
        $reflection = new \ReflectionClass($plugin);
        $property = $reflection->getProperty('itemRepository');
        $property->setAccessible(true);

        // Create a mock ItemRepository
        $mockRepo = $this->createStub(\Phlix\Media\Library\ItemRepository::class);
        $property->setValue($plugin, $mockRepo);

        // Call onDisable
        $plugin->onDisable();

        // Item repository should be null after disable
        $this->assertNull($property->getValue($plugin));
    }

    public function testQueueSizeReturnsZeroWhenEmpty(): void
    {
        $plugin = new MusicBrainzPlugin();

        $this->assertSame(0, $plugin->queueSize());
    }

    public function testQueueSizeReturnsCorrectCount(): void
    {
        $plugin = new MusicBrainzPlugin();
        $plugin->configure([
            'enabled' => true,
            'user_agent' => 'Test/1.0 (https://example.com/contact)',
        ]);

        // Enqueue items via the event handler
        $event = new MediaItemAdded(
            mediaItemId: 'item-1',
            libraryId: 'lib-1',
            type: 'track',
            path: '/path/to/track.mp3'
        );
        $plugin->onMediaItemAdded($event);

        $event2 = new MediaItemAdded(
            mediaItemId: 'item-2',
            libraryId: 'lib-1',
            type: 'track',
            path: '/path/to/track2.mp3'
        );
        $plugin->onMediaItemAdded($event2);

        $this->assertSame(2, $plugin->queueSize());
    }

    public function testDrainOneReturnsFalseWhenQueueEmpty(): void
    {
        $plugin = new MusicBrainzPlugin();

        $result = $plugin->drainOne();

        $this->assertFalse($result);
    }

    public function testDrainOneReturnsTrueWhenItemProcessed(): void
    {
        $plugin = new MusicBrainzPlugin();
        $plugin->configure([
            'enabled' => true,
            'user_agent' => 'Test/1.0 (https://example.com/contact)',
        ]);

        // Enqueue an item
        $event = new MediaItemAdded(
            mediaItemId: 'item-1',
            libraryId: 'lib-1',
            type: 'track',
            path: '/path/to/track.mp3'
        );
        $plugin->onMediaItemAdded($event);

        // Drain should return true (item was dequeued but enrichment will find nothing)
        $result = $plugin->drainOne();

        $this->assertTrue($result);
        $this->assertSame(0, $plugin->queueSize());
    }

    public function testOnMediaItemAddedIgnoresNonMusicTypes(): void
    {
        $plugin = new MusicBrainzPlugin();
        $plugin->configure([
            'enabled' => true,
            'user_agent' => 'Test/1.0 (https://example.com/contact)',
            'auto_enrich' => true,
        ]);

        // Send a non-music item type
        $event = new MediaItemAdded(
            mediaItemId: 'item-1',
            libraryId: 'lib-1',
            type: 'video',
            path: '/path/to/video.mp4'
        );
        $plugin->onMediaItemAdded($event);

        $this->assertSame(0, $plugin->queueSize());
    }

    public function testOnMediaItemAddedWhenNotConfigured(): void
    {
        $plugin = new MusicBrainzPlugin();
        // Don't enable or configure

        $event = new MediaItemAdded(
            mediaItemId: 'item-1',
            libraryId: 'lib-1',
            type: 'track',
            path: '/path/to/track.mp3'
        );
        $plugin->onMediaItemAdded($event);

        $this->assertSame(0, $plugin->queueSize());
    }

    public function testOnMediaItemAddedWhenAutoEnrichDisabled(): void
    {
        $plugin = new MusicBrainzPlugin();
        $plugin->configure([
            'enabled' => true,
            'user_agent' => 'Test/1.0 (https://example.com/contact)',
            'auto_enrich' => false,
        ]);

        $event = new MediaItemAdded(
            mediaItemId: 'item-1',
            libraryId: 'lib-1',
            type: 'track',
            path: '/path/to/track.mp3'
        );
        $plugin->onMediaItemAdded($event);

        $this->assertSame(0, $plugin->queueSize());
    }

    public function testEnrichItemWhenItemNotFound(): void
    {
        $plugin = new MusicBrainzPlugin();
        $plugin->configure([
            'enabled' => true,
            'user_agent' => 'Test/1.0 (https://example.com/contact)',
        ]);

        // Don't set up item repository (it will return null)
        $result = $plugin->enrichItem('non-existent-item');

        $this->assertNull($result);
    }

    public function testEnrichItemWhenItemRepositoryIsNull(): void
    {
        $plugin = new MusicBrainzPlugin();
        $plugin->configure([
            'enabled' => true,
            'user_agent' => 'Test/1.0 (https://example.com/contact)',
        ]);

        // Use reflection to ensure itemRepository is null
        $reflection = new \ReflectionClass($plugin);
        $property = $reflection->getProperty('itemRepository');
        $property->setAccessible(true);
        $property->setValue($plugin, null);

        $result = $plugin->enrichItem('some-item');

        $this->assertNull($result);
    }

    public function testEnrichItemWithNonMusicType(): void
    {
        $plugin = new MusicBrainzPlugin();
        $plugin->configure([
            'enabled' => true,
            'user_agent' => 'Test/1.0 (https://example.com/contact)',
        ]);

        // Use reflection to set a mock item repository that returns a non-music item
        $reflection = new \ReflectionClass($plugin);
        $property = $reflection->getProperty('itemRepository');
        $property->setAccessible(true);

        $mockRepo = $this->createStub(\Phlix\Media\Library\ItemRepository::class);
        $mockRepo->method('findById')->willReturn([
            'id' => 'video-item',
            'name' => 'Test Video',
            'type' => 'video',
            'path' => '/path/to/video.mp4',
            'metadata_json' => json_encode([]),
        ]);
        $property->setValue($plugin, $mockRepo);

        $result = $plugin->enrichItem('video-item');

        $this->assertNull($result);
    }

    public function testEnrichItemWithEmptyTitle(): void
    {
        $plugin = new MusicBrainzPlugin();
        $plugin->configure([
            'enabled' => true,
            'user_agent' => 'Test/1.0 (https://example.com/contact)',
        ]);

        $reflection = new \ReflectionClass($plugin);
        $property = $reflection->getProperty('itemRepository');
        $property->setAccessible(true);

        $mockRepo = $this->createStub(\Phlix\Media\Library\ItemRepository::class);
        $mockRepo->method('findById')->willReturn([
            'id' => 'empty-title-item',
            'name' => '',  // Empty title
            'type' => 'track',
            'path' => '/path/to/track.mp3',
            'metadata_json' => json_encode([]),
        ]);
        $property->setValue($plugin, $mockRepo);

        $result = $plugin->enrichItem('empty-title-item');

        $this->assertNull($result);
    }

    public function testBuildApiAndBuildQueueAreCalled(): void
    {
        $plugin = new MusicBrainzPlugin();
        $plugin->configure([
            'enabled' => true,
            'user_agent' => 'Test/1.0 (https://example.com/contact)',
            'rate_limit_delay' => 1500,
        ]);

        // If we get here without error, the API and queue were built correctly
        $this->assertInstanceOf(MusicBrainzSettings::class, $plugin->getSettings());
        $this->assertSame(1500, $plugin->getSettings()->rateLimitDelay);
    }

    /**
     * M-MUSICBRAINZ-32 (style group): the logger property is initialised in
     * every construction path (`?? new NullLogger()`) and never reassigned
     * to null, so it must be declared non-nullable — the old
     * `?LoggerInterface` + six `$this->logger?->` calls implied a null
     * state that cannot exist (and silently swallowed logging if it ever
     * did happen).
     */
    /**
     * M-MUSICBRAINZ-32 (style group): the logger property is initialised in
     * every construction path (`?? new NullLogger()`) and never reassigned
     * to null, so it must be declared non-nullable — the old
     * `?LoggerInterface` + six `$this->logger?->` calls implied a null
     * state that cannot exist (and silently swallowed logging if it ever
     * did happen).
     */
    public function testLoggerPropertyIsDeclaredNonNullable(): void
    {
        $type = (new \ReflectionClass(MusicBrainzPlugin::class))->getProperty('logger')->getType();

        $this->assertInstanceOf(\ReflectionNamedType::class, $type);
        $this->assertFalse($type->allowsNull(), 'A never-null logger must not be declared nullable.');
        $this->assertSame('Psr\Log\LoggerInterface', $type->getName());
    }

    /**
     * phlix-musicbrainz-046 (guard against over-correction): disarming keys
     * on the queue being EMPTY, not on "this tick dispatched nothing". A
     * throttled tick (spacing cool-down) or a window-full tick still has
     * pending work — deleting the timer there would strand the backlog with
     * nothing left to wake it. Two armed ticks over a still-non-empty queue
     * must leave the timer live.
     */
    public function testThrottledTickOnPendingBacklogKeepsTimerArmed(): void
    {
        $plugin = new MusicBrainzPlugin();
        $plugin->configure([
            'enabled' => true,
            'user_agent' => 'Test/1.0 (https://example.com/contact)',
        ]);

        $delCalls = [];
        $plugin->setDrainTimerSeamsForTesting(
            static fn (float $interval, callable $tick): int => 42,
            static function (int $timerId) use (&$delCalls): void {
                $delCalls[] = $timerId;
            }
        );
        $flagProperty = (new \ReflectionObject($plugin))->getProperty('drainTimerStarted');
        $flagProperty->setAccessible(true);

        $plugin->onMediaItemAdded(new MediaItemAdded(
            mediaItemId: 'item-1',
            libraryId: 'lib-1',
            type: 'track',
            path: '/path/to/track.mp3'
        ));
        $plugin->onMediaItemAdded(new MediaItemAdded(
            mediaItemId: 'item-2',
            libraryId: 'lib-1',
            type: 'track',
            path: '/path/to/track2.mp3'
        ));
        $this->assertTrue((bool) $flagProperty->getValue($plugin), 'Enqueue arms the timer.');

        // Tick 1: dispatches item-1 (leg completes synchronously here);
        // item-2 is still pending, so the end-of-backlog disarm must NOT fire.
        $this->assertTrue($plugin->drainOne());
        $this->assertTrue(
            (bool) $flagProperty->getValue($plugin),
            'A dispatch that leaves work pending must keep the timer armed.'
        );

        // Tick 2: inside the 1s spacing floor, so dequeueDue() returns null
        // while item-2 stays pending — the empty-queue check must see WORK
        // and hold the timer.
        $this->assertFalse($plugin->drainOne());
        $this->assertTrue(
            (bool) $flagProperty->getValue($plugin),
            'A throttled tick over a NON-empty queue must keep the timer '
            . 'armed — nothing is left to wake the stranded backlog.'
        );
        $this->assertSame([], $delCalls, 'Neither tick ended the backlog; Timer::del must not fire.');
        $this->assertSame(1, $plugin->queueSize());
    }
}
