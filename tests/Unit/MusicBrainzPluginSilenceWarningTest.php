<?php

/**
 * MBS-10 / MBS-21 / phlix-musicbrainz-010: every decline path warns exactly
 * once per latch period — the enqueue-path isConfigured() decline, the
 * queue-cap refusal, and (S-20) both enrichItem() declines: unconfigured and
 * unwired repository. phlix-musicbrainz-052: the README/plugin.json promise
 * "declines to enqueue or enrich and logs one warning" is literally true,
 * pinned here on the enrich legs. The latch periods differ (phlix-musicbrainz-043):
 * configure() re-arms the three decline latches (enqueue-path, enrich-path,
 * unwired-repository), while the queue-cap refusal is latched once per
 * PLUGIN LIFETIME (MBS-10) and survives re-configuration — pinned by
 * testQueueFullWarningSurvivesConfigure.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use PHPUnit\Framework\TestCase;
use Phlix\Media\Library\ItemRepository;
use Phlix\Plugin\MusicBrainz\EnrichmentQueue;
use Phlix\Plugin\MusicBrainz\MusicBrainzPlugin;
use Phlix\Shared\Events\Library\MediaItemAdded;
use Psr\Log\AbstractLogger;

final class MusicBrainzPluginSilenceWarningTest extends TestCase
{
    private function recorder(): object
    {
        return new class extends AbstractLogger {
            /** @var list<string> */
            public array $warnings = [];
            /** @var list<array<string, mixed>> */
            public array $warningContexts = [];
            /** @var list<string> */
            public array $debugs = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ($level === 'warning') {
                    $this->warnings[] = (string) $message;
                    $this->warningContexts[] = $context;
                }
                if ($level === 'debug') {
                    $this->debugs[] = (string) $message;
                }
            }
        };
    }

    private function event(string $id): MediaItemAdded
    {
        return new MediaItemAdded($id, 'lib-1', '/music/a.flac', 'track');
    }

    public function testUnconfiguredDeclineWarnsOnce(): void
    {
        $log = $this->recorder();
        $plugin = new MusicBrainzPlugin(null, $log);
        $plugin->configure(['enabled' => true, 'user_agent' => 'no-contact']);

        $plugin->onMediaItemAdded($this->event('a'));
        $plugin->onMediaItemAdded($this->event('b'));

        $this->assertCount(1, $log->warnings);
        $this->assertStringContainsString('not configured', $log->warnings[0]);
        $this->assertSame(0, $plugin->queueSize());
    }

    public function testQueueCapRefusalWarnsOnce(): void
    {
        $log = $this->recorder();
        $plugin = new MusicBrainzPlugin(null, $log);
        $plugin->configure(['enabled' => true, 'user_agent' => 'T/1.0 (https://example.com/c)']);

        $prop = new \ReflectionProperty($plugin, 'queue');
        $prop->setValue($plugin, new EnrichmentQueue(1.0, 2));

        foreach (['a', 'b', 'c', 'd'] as $id) {
            $plugin->onMediaItemAdded($this->event($id));
        }

        $this->assertSame(2, $plugin->queueSize());
        $this->assertCount(1, $log->warnings);
        $this->assertStringContainsString('queue is full', $log->warnings[0]);
    }

    public function testDuplicateAtFullQueueDoesNotWarn(): void
    {
        $log = $this->recorder();
        $plugin = new MusicBrainzPlugin(null, $log);
        $plugin->configure(['enabled' => true, 'user_agent' => 'T/1.0 (https://example.com/c)']);

        $prop = new \ReflectionProperty($plugin, 'queue');
        $prop->setValue($plugin, new EnrichmentQueue(1.0, 2));

        foreach (['a', 'b', 'a', 'b'] as $id) {
            $plugin->onMediaItemAdded($this->event($id));
        }

        $this->assertSame(2, $plugin->queueSize());
        $this->assertSame([], $log->warnings, 'duplicates dropped nothing, so no warning');

        $plugin->onMediaItemAdded($this->event('c'));
        $this->assertCount(1, $log->warnings);
    }

    public function testUnconfiguredEnrichDeclineWarnsOnce(): void
    {
        $log = $this->recorder();
        $plugin = new MusicBrainzPlugin(null, $log);
        $plugin->configure(['enabled' => true, 'user_agent' => 'no-contact']);

        $this->assertNull($plugin->enrichItem('a'));
        $this->assertNull($plugin->enrichItem('b'));
        $this->assertNull($plugin->enrichItem('c'));

        $this->assertCount(1, $log->warnings, 'enrich leg of the gate warns exactly once');
        $this->assertStringContainsString('not configured', $log->warnings[0]);
    }

    public function testUnwiredRepositoryDeclineWarnsOnce(): void
    {
        $log = $this->recorder();
        $plugin = new MusicBrainzPlugin(null, $log);
        $plugin->configure(['enabled' => true, 'user_agent' => 'T/1.0 (https://example.com/c)']);

        $this->assertNull($plugin->enrichItem('a'));
        $this->assertNull($plugin->enrichItem('b'));
        $this->assertNull($plugin->enrichItem('c'));

        $this->assertCount(1, $log->warnings, 'unwired-repository decline warns exactly once');
        $this->assertStringContainsString('item repository is not wired', $log->warnings[0]);
    }

    public function testEnrichDeclineLatchesResetByConfigure(): void
    {
        $log = $this->recorder();
        $plugin = new MusicBrainzPlugin(null, $log);
        $badUa = ['enabled' => true, 'user_agent' => 'no-contact'];
        $plugin->configure($badUa);

        $plugin->enrichItem('a');
        $plugin->enrichItem('b');
        $this->assertCount(1, $log->warnings);

        // Re-configuration re-arms the enrich latch: the next decline speaks
        // again (and again exactly once for the new period).
        $plugin->configure($badUa);
        $plugin->enrichItem('c');
        $plugin->enrichItem('d');
        $this->assertCount(2, $log->warnings);

        // Same law on the unwired-repository leg.
        $log2 = $this->recorder();
        $plugin2 = new MusicBrainzPlugin(null, $log2);
        $goodUa = ['enabled' => true, 'user_agent' => 'T/1.0 (https://example.com/c)'];
        $plugin2->configure($goodUa);

        $plugin2->enrichItem('a');
        $plugin2->enrichItem('b');
        $this->assertCount(1, $log2->warnings);

        $plugin2->configure($goodUa);
        $plugin2->enrichItem('c');
        $plugin2->enrichItem('d');
        $this->assertCount(2, $log2->warnings, 'configure() re-arms the unwired latch too');
    }

    public function testEnrichDeclineWarningCarriesScrubbedItemId(): void
    {
        $log = $this->recorder();
        $plugin = new MusicBrainzPlugin(null, $log);
        $plugin->configure(['enabled' => true, 'user_agent' => 'no-contact']);

        // A hostile id must not forge log lines (M-MUSICBRAINZ-40 discipline
        // — the new lines run the id through Log::logSafe like every other
        // dynamic value that reaches the logger).
        $plugin->enrichItem("x\nFORGED second line");

        $this->assertCount(1, $log->warnings);
        $this->assertSame(
            'xFORGED second line',
            $log->warningContexts[0]['media_item_id'],
            'newline control char stripped from the context id'
        );
    }

    public function testQueueFullWarningSurvivesConfigure(): void
    {
        // phlix-musicbrainz-043 / MBS-10: the queue-cap refusal is latched
        // once per PLUGIN LIFETIME, not per configure() period — configure()
        // deliberately resets only the three decline latches above, and this
        // asymmetry is now pinned in the direction the source intends.
        $log = $this->recorder();
        $plugin = new MusicBrainzPlugin(null, $log);
        $ua = ['enabled' => true, 'user_agent' => 'T/1.0 (https://example.com/c)'];
        $plugin->configure($ua);

        $prop = new \ReflectionProperty($plugin, 'queue');
        $prop->setValue($plugin, new EnrichmentQueue(1.0, 2));

        foreach (['a', 'b', 'c'] as $id) {
            $plugin->onMediaItemAdded($this->event($id));
        }
        $this->assertCount(1, $log->warnings, 'first cap refusal speaks once');
        $this->assertStringContainsString('queue is full', $log->warnings[0]);

        // Re-configuration rebuilds the queue; re-inject a full one so the
        // only thing standing between the next refusal and a second warning
        // is the lifetime latch itself.
        $plugin->configure($ua);
        $prop->setValue($plugin, new EnrichmentQueue(1.0, 2));

        foreach (['d', 'e', 'f'] as $id) {
            $plugin->onMediaItemAdded($this->event($id));
        }

        $this->assertSame(2, $plugin->queueSize(), 'f was dropped by the cap');
        $this->assertCount(1, $log->warnings, 'configure() does NOT re-arm the queue-full latch');
    }

    public function testVanishedItemDeclinesWithDebugAndNoPersist(): void
    {
        // phlix-musicbrainz-063: enrichItem()'s findById-null leg — the item
        // vanished between enqueue and drain. This arm is debug-only (no
        // warning latch involved) and must persist nothing.
        $log = $this->recorder();
        $plugin = new MusicBrainzPlugin(null, $log);
        $plugin->configure(['enabled' => true, 'user_agent' => 'T/1.0 (https://example.com/c)']);

        $repo = $this->createMock(ItemRepository::class);
        $repo->method('findById')->willReturn(null);
        $repo->expects($this->never())->method('update');

        $prop = new \ReflectionProperty($plugin, 'itemRepository');
        $prop->setValue($plugin, $repo);

        $this->assertNull($plugin->enrichItem('gone-1'));

        $this->assertSame([], $log->warnings, 'the vanished-item arm never warns');
        $this->assertCount(1, $log->debugs);
        $this->assertStringContainsString('media item not found', $log->debugs[0]);
    }

    public function testAutoEnrichOffDeclinesWithZeroWarnings(): void
    {
        // phlix-musicbrainz-064: the autoEnrich=false leg returns silently —
        // an opt-out is not a malfunction, so unlike every decline path above
        // it must speak ZERO times.
        $log = $this->recorder();
        $plugin = new MusicBrainzPlugin(null, $log);
        $plugin->configure([
            'enabled' => true,
            'user_agent' => 'T/1.0 (https://example.com/c)',
            'auto_enrich' => false,
        ]);

        foreach (['a', 'b', 'c'] as $id) {
            $plugin->onMediaItemAdded($this->event($id));
        }

        $this->assertSame(0, $plugin->queueSize());
        $this->assertSame([], $log->warnings, 'opt-out silence is the law, not an accident');
    }
}
