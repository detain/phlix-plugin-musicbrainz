<?php

/**
 * MusicBrainzPlugin disable-path unit tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use Phlix\Media\Library\ItemRepository;
use Phlix\Plugin\MusicBrainz\MusicBrainzPlugin;
use Phlix\Shared\Events\Library\MediaItemAdded;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use ReflectionMethod;
use ReflectionObject;

/**
 * M-MUSICBRAINZ-26 (minors vein W-min68): disabling a resident plugin used
 * to leak the drain timer (never deleted, arming flag stuck set) and the
 * enabled bit itself, while configure() consulted the raw settings array
 * with a strict `=== true` compare even though MusicBrainzSettings had
 * already normalised the value with a `(bool)` cast — a truthy non-bool
 * such as `1` left plugin and settings with a split vote.
 *
 * The timer DELETION leg itself needs a live Workerman loop (the arming
 * helper is class_exists-guarded and is a deliberate no-op in PHPUnit);
 * what is pinned here is the state contract onDisable() must deliver:
 * captured-id/arming flags reset, enabled cleared, single truth source.
 */
final class MusicBrainzPluginDisableTest extends TestCase
{
    private function configuredPlugin(): MusicBrainzPlugin
    {
        $plugin = new MusicBrainzPlugin();
        $plugin->configure([
            'enabled' => true,
            'user_agent' => 'PhlixTest/1.0 https://example.invalid',
        ]);

        return $plugin;
    }

    private function isConfigured(MusicBrainzPlugin $plugin): bool
    {
        $method = new ReflectionMethod($plugin, 'isConfigured');

        return (bool) $method->invoke($plugin);
    }

    public function testTruthyIntEnabledSettingPowersThePlugin(): void
    {
        $plugin = new MusicBrainzPlugin();
        $plugin->configure([
            'enabled' => 1,
            'user_agent' => 'PhlixTest/1.0 https://example.invalid',
        ]);

        self::assertTrue(
            $this->isConfigured($plugin),
            'A truthy non-bool enabled flag must not leave the plugin dead '
            . 'while its settings object reports enabled (split truth).'
        );
    }

    public function testOnDisableClearsEnabledTruth(): void
    {
        $plugin = $this->configuredPlugin();
        self::assertTrue($this->isConfigured($plugin));

        $plugin->onDisable();

        self::assertFalse(
            $this->isConfigured($plugin),
            'onDisable() must clear the enabled bit so a disabled plugin '
            . 'refuses enrichment immediately.'
        );
    }

    public function testOnDisableResetsDrainTimerArmingState(): void
    {
        $plugin = $this->configuredPlugin();
        $mirror = new ReflectionObject($plugin);

        $idProperty = $mirror->getProperty('drainTimerId');
        $idProperty->setValue($plugin, 42);

        $flagProperty = $mirror->getProperty('drainTimerStarted');
        $flagProperty->setValue($plugin, true);

        $plugin->onDisable();

        self::assertNull($idProperty->getValue($plugin));
        self::assertFalse($flagProperty->getValue($plugin));
    }

    public function testConfigureDisarmsStaleDrainTimerState(): void
    {
        $plugin = $this->configuredPlugin();
        $mirror = new ReflectionObject($plugin);

        $idProperty = $mirror->getProperty('drainTimerId');
        $idProperty->setValue($plugin, 42);
        $flagProperty = $mirror->getProperty('drainTimerStarted');
        $flagProperty->setValue($plugin, true);

        // MBS-11: configure() deletes the old-interval timer and re-adds at
        // the new one. Without a Workerman loop the re-add is a no-op, so
        // the stale id/flag must be cleared (never left pointing at the old
        // timer), and a repeat configure() must stay clean.
        $plugin->configure(['enabled' => true, 'user_agent' => 'PhlixTest/1.0 https://example.invalid', 'rate_limit_delay' => 2000]);
        $plugin->configure(['enabled' => true, 'user_agent' => 'PhlixTest/1.0 https://example.invalid']);

        self::assertNotSame(42, $idProperty->getValue($plugin));
        self::assertFalse($flagProperty->getValue($plugin));
    }

    public function testTimerIdIsCapturedTypeContract(): void
    {
        $mirror = new ReflectionObject(new MusicBrainzPlugin());
        $property = $mirror->getProperty('drainTimerId');

        $type = (string) $property->getType();
        self::assertSame('?int', $type, 'The drain timer id slot must accept '
            . 'the int returned by Workerman Timer::add() and null otherwise.');
    }

    /**
     * Install fake Timer::add()/Timer::del() callables on the plugin via the
     * @internal test seam of phlix-musicbrainz-016/046/047, replacing the
     * class_exists-guarded real calls that are no-ops under PHPUnit.
     */
    private function withTimerSeams(MusicBrainzPlugin $plugin, callable $add, callable $del): void
    {
        $plugin->setDrainTimerSeamsForTesting($add, $del);
    }

    private function drainTimerArmed(MusicBrainzPlugin $plugin): bool
    {
        $property = (new ReflectionObject($plugin))->getProperty('drainTimerStarted');

        return (bool) $property->getValue($plugin);
    }

    private function drainTimerIdOf(MusicBrainzPlugin $plugin): ?int
    {
        $property = (new ReflectionObject($plugin))->getProperty('drainTimerId');

        /** @var ?int $id */
        $id = $property->getValue($plugin);

        return $id;
    }

    private function enqueueTrack(MusicBrainzPlugin $plugin, string $itemId): void
    {
        $plugin->onMediaItemAdded(new MediaItemAdded(
            mediaItemId: $itemId,
            libraryId: 'lib-1',
            type: 'track',
            path: '/path/to/' . $itemId . '.mp3'
        ));
    }

    /**
     * phlix-musicbrainz-016: `Timer::add()` answering with a non-int (false
     * on a wedged loop) is a FAILED arm exactly like a throw — the old code
     * latched `drainTimerStarted` on the return path regardless, the guard
     * then refused every later arm, and a whole backlog sat undrained for
     * the process lifetime in silence. A failed arm must leave the state
     * untouched so the next enqueue retries.
     */
    public function testNonIntTimerAddLeavesArmingUnlatchedAndRetryable(): void
    {
        $plugin = $this->configuredPlugin();

        $armAttempts = 0;
        $this->withTimerSeams(
            $plugin,
            function (float $interval, callable $tick) use (&$armAttempts): mixed {
                $armAttempts++;

                return $armAttempts === 1 ? false : 9;
            },
            static function (int $timerId): void {
            }
        );

        $this->enqueueTrack($plugin, 'item-1');

        self::assertSame(1, $armAttempts, 'The first enqueue must attempt one arm.');
        self::assertFalse(
            $this->drainTimerArmed($plugin),
            'A non-int Timer::add() answer must NOT latch the armed flag — '
            . 'the plugin believes it has a live timer it never got.'
        );
        self::assertNull($this->drainTimerIdOf($plugin));

        $this->enqueueTrack($plugin, 'item-2');

        self::assertSame(
            2,
            $armAttempts,
            'A later enqueue that finds work pending must RETRY the arm — '
            . 'the refusal to retry was the whole bug.'
        );
        self::assertTrue($this->drainTimerArmed($plugin));
        self::assertSame(9, $this->drainTimerIdOf($plugin));
    }

    /**
     * phlix-musicbrainz-046: the backlog's end is the timer's end. Once the
     * queue drains empty the timer must be deleted (the host loop pays a
     * fresh coroutine per tick ~86k times a day for an idle plugin), and the
     * next enqueue must arm a new one — legal because the disarm resets the
     * armed flag.
     */
    public function testEmptyQueueDisarmsTimerAndNextEnqueueReArms(): void
    {
        $plugin = $this->configuredPlugin();

        $nextTimerId = 11;
        $delCalls = [];
        $this->withTimerSeams(
            $plugin,
            function (float $interval, callable $tick) use (&$nextTimerId): mixed {
                return $nextTimerId++;
            },
            static function (int $timerId) use (&$delCalls): void {
                $delCalls[] = $timerId;
            }
        );

        $this->enqueueTrack($plugin, 'item-1');
        self::assertTrue($this->drainTimerArmed($plugin));
        $armedId = $this->drainTimerIdOf($plugin);
        self::assertSame(11, $armedId);

        self::assertTrue($plugin->drainOne(), 'The queued id must dispatch.');

        self::assertSame(
            [$armedId],
            $delCalls,
            'Dispatching the LAST pending id empties the queue — the tick '
            . 'that ends the backlog must delete its own timer.'
        );
        self::assertFalse($this->drainTimerArmed($plugin));
        self::assertNull($this->drainTimerIdOf($plugin));

        $this->enqueueTrack($plugin, 'item-2');

        self::assertTrue(
            $this->drainTimerArmed($plugin),
            'The next enqueue must re-arm against the disarmed state.'
        );
        self::assertSame(12, $this->drainTimerIdOf($plugin));
    }

    /**
     * phlix-musicbrainz-046, the second half of the empty-law: a tick that
     * FINDS the queue empty while still armed (on the host a sibling
     * coroutine can empty it between ticks) is likewise the backlog's end —
     * the empty-check lives on the decline path too, not only after a
     * successful dispatch.
     */
    public function testIdleTickOnArmedEmptyQueueDisarms(): void
    {
        $plugin = $this->configuredPlugin();

        $delCalls = [];
        $this->withTimerSeams(
            $plugin,
            static fn (float $interval, callable $tick): int => 13,
            static function (int $timerId) use (&$delCalls): void {
                $delCalls[] = $timerId;
            }
        );

        // Simulate the armed-but-idle state a live timer would face.
        $mirror = new ReflectionObject($plugin);
        $idProperty = $mirror->getProperty('drainTimerId');
        $idProperty->setValue($plugin, 13);
        $flagProperty = $mirror->getProperty('drainTimerStarted');
        $flagProperty->setValue($plugin, true);

        self::assertFalse($plugin->drainOne(), 'Nothing was pending to dispatch.');

        self::assertSame([13], $delCalls, 'An armed tick that finds the queue empty ends the backlog.');
        self::assertFalse($this->drainTimerArmed($plugin));
        self::assertNull($this->drainTimerIdOf($plugin));
    }

    /**
     * phlix-musicbrainz-047, scoped intra-instance by phlix-musicbrainz-017:
     * onDisable() KEEPS the queue contents (by design — within one live
     * instance the backlog is user work) but disarms the timer; onEnable()
     * never re-armed, so a disable→enable cycle ON THIS SAME OBJECT left the
     * carried backlog stalled until some unrelated fresh MediaItemAdded
     * happened to arrive. Enable must re-arm the work it finds pending.
     *
     * The host-reality limit this cycle lives under: the host NEVER reuses an
     * entry instance across enable. phlix-server src/Plugins/PluginLoader.php
     * :485 — `enable()` calls `instantiateEntry()` on every enable, and
     * disable/unwire forgets the old instance — so a real admin toggle builds
     * a FRESH plugin whose queue is empty: the operator-visible law is that
     * the backlog drops (README + plugin.json state exactly that, pinned by
     * {@see testHostReplaceOnEnableLawBacklogDoesNotCrossInstances()} below).
     * The re-arm here therefore guards only the intra-instance cycle (tests,
     * and any host path that wires the same object twice), not a restart.
     */
    public function testEnableReArmsCarriedBacklogWithoutWaitingForNewEvent(): void
    {
        $plugin = $this->configuredPlugin();

        $armAttempts = 0;
        $delCalls = [];
        $this->withTimerSeams(
            $plugin,
            function (float $interval, callable $tick) use (&$armAttempts): mixed {
                $armAttempts++;

                return 5 + $armAttempts;
            },
            static function (int $timerId) use (&$delCalls): void {
                $delCalls[] = $timerId;
            }
        );

        $this->enqueueTrack($plugin, 'item-1');
        self::assertSame(1, $armAttempts, 'Enqueue arms the timer.');

        $plugin->onDisable();
        self::assertSame(1, $plugin->queueSize(), 'Disable keeps the backlog (M-MUSICBRAINZ-25 law).');
        self::assertSame([6], $delCalls, 'Disable deletes the armed timer.');
        self::assertFalse($this->drainTimerArmed($plugin));

        $repoStub = $this->createStub(ItemRepository::class);
        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturnCallback(
            static fn (string $id): object => $id === ItemRepository::class ? $repoStub : new NullLogger()
        );

        $plugin->onEnable($container);

        self::assertSame(
            2,
            $armAttempts,
            'Re-enable over a pending backlog must arm WITHOUT waiting for a '
            . 'fresh MediaItemAdded — the carried queue is the whole point.'
        );
        self::assertTrue($this->drainTimerArmed($plugin));
        self::assertSame(7, $this->drainTimerIdOf($plugin));
    }

    /**
     * phlix-musicbrainz-017: the user-visible queue law is DROP, because the
     * host replaces the entry instance on every enable — phlix-server
     * src/Plugins/PluginLoader.php:485: `enable()` calls `instantiateEntry()`
     * and builds a fresh object, while disable/unwire forgets the old one.
     * This repo cannot execute the host loader, so the pin is the half that
     * is the plugin's own: the queue is per-instance state with no static or
     * persisted carrier, so the fresh instance a re-enable builds starts
     * EMPTY and the previous backlog cannot cross instances. The README and
     * plugin.json drop wording is true only because of this; if a future
     * change ever let work leak across instances (static, file, shared
     * memo), this test reddens and the docs must move with it.
     */
    public function testHostReplaceOnEnableLawBacklogDoesNotCrossInstances(): void
    {
        $old = $this->configuredPlugin();
        $this->enqueueTrack($old, 'item-1');
        self::assertSame(1, $old->queueSize(), 'Sanity: the old instance holds the backlog.');
        $old->onDisable();

        // What PluginLoader::enable() does on re-enable: build a NEW instance
        // and deliver persisted settings to it — never reuse $old.
        $fresh = new MusicBrainzPlugin();
        $fresh->configure([
            'enabled' => true,
            'user_agent' => 'PhlixTest/1.0 https://example.invalid',
        ]);

        self::assertSame(
            0,
            $fresh->queueSize(),
            'A re-enable builds a fresh instance whose queue is empty: the '
            . 'backlog is dropped, exactly as the README and plugin.json '
            . 'state. The intra-instance carry-over above must never be read '
            . 'as a survive-the-toggle guarantee.'
        );
    }
}
