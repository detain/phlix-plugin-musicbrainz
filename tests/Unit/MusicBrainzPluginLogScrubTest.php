<?php

/**
 * The plugin's one log fence (S-musicbrainz-12, phlix-musicbrainz-031/032).
 *
 * The scrub used to exist twice, each with its own private copy of the body
 * and its own copy of the 256 cap — the classic drift trap: fix the newline
 * forgery hole in one copy and the other keeps printing forged log lines.
 * These tests now aim at the single shared definition (Log::logSafe) and pin
 * the single-definition law itself, alongside the drainOne call site which
 * used to hand the logger a raw exception message.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use Phlix\Media\Library\ItemRepository;
use Phlix\Plugin\MusicBrainz\Log;
use Phlix\Plugin\MusicBrainz\MusicBrainzApi;
use Phlix\Plugin\MusicBrainz\MusicBrainzPlugin;
use Phlix\Shared\Events\Library\MediaItemAdded;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class MusicBrainzPluginLogScrubTest extends TestCase
{
    /**
     * An exception message shaped like hostile file-derived bytes: ANSI
     * color noise, a forged adjacent log line, a NUL, and far past any cap.
     */
    private const POISON_TAIL = 'p';

    private function scrub(string $v): string
    {
        return Log::logSafe($v);
    }

    /**
     * PSR-3 sink capturing every record verbatim (level, message, context).
     */
    private function recordingLogger(): LoggerInterface
    {
        return new class () implements LoggerInterface {
            /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
            public array $records = [];

            public function emergency($message, array $context = []): void
            {
                $this->log('emergency', $message, $context);
            }

            public function alert($message, array $context = []): void
            {
                $this->log('alert', $message, $context);
            }

            public function critical($message, array $context = []): void
            {
                $this->log('critical', $message, $context);
            }

            public function error($message, array $context = []): void
            {
                $this->log('error', $message, $context);
            }

            public function warning($message, array $context = []): void
            {
                $this->log('warning', $message, $context);
            }

            public function notice($message, array $context = []): void
            {
                $this->log('notice', $message, $context);
            }

            public function info($message, array $context = []): void
            {
                $this->log('info', $message, $context);
            }

            public function debug($message, array $context = []): void
            {
                $this->log('debug', $message, $context);
            }

            public function log($level, $message, array $context = []): void
            {
                $this->records[] = ['level' => (string)$level, 'message' => (string)$message, 'context' => $context];
            }
        };
    }

    private function poisonMessage(): string
    {
        return "\x1b[31mboom\x1b[0m\r\n2026-01-01 ERROR forged \x00"
            . str_repeat(self::POISON_TAIL, 400);
    }

    public function testNewlineInFilenameCannotForgeLogLine(): void
    {
        $out = $this->scrub("Song\n2026-01-01 ERROR forged\r\u{202E}evil");
        $this->assertStringNotContainsString("\n", $out);
        $this->assertStringNotContainsString("\r", $out);
        $this->assertStringNotContainsString("\u{202E}", $out);
    }

    public function testCodepointCap(): void
    {
        $this->assertSame(256, mb_strlen($this->scrub(str_repeat("\u{E9}", 1000))));
    }

    public function testInvalidUtf8StillControlFree(): void
    {
        $out = $this->scrub("a\xFF\nb");
        $this->assertSame(1, preg_match('/^[^\x00-\x1F\x7F]*$/', $out));
    }

    public function testTheCapIsDeclaredExactlyOnceAt256(): void
    {
        // phlix-musicbrainz-032: the cap used to be LOG_VALUE_MAX_CHARS in
        // BOTH consumers — silent divergence was one edit away. One shared
        // constant now carries the law; the private twins are gone.
        $this->assertSame(256, Log::VALUE_MAX_CHARS);
        $this->assertFalse((new \ReflectionClass(MusicBrainzApi::class))->hasConstant('LOG_VALUE_MAX_CHARS'));
        $this->assertFalse((new \ReflectionClass(MusicBrainzPlugin::class))->hasConstant('LOG_VALUE_MAX_CHARS'));
    }

    public function testTheScrubBodyLivesOnlyInTheSharedHelper(): void
    {
        // phlix-musicbrainz-032 single-definition law, executable form: no
        // consumer may re-grow a private copy of the fence.
        $this->assertFalse((new \ReflectionClass(MusicBrainzApi::class))->hasMethod('logSafe'));
        $this->assertFalse((new \ReflectionClass(MusicBrainzPlugin::class))->hasMethod('logSafe'));
    }

    public function testDrainOneLogsTheEnrichmentThrowScrubbedAndCapped(): void
    {
        // phlix-musicbrainz-031: the drain's catch used to pass the raw
        // exception message straight into the log context — a poisoned
        // filename surfacing through the DB leg forged log lines. Same
        // fixture conviction as the direct-scrub tests above, now driving
        // the real call site end to end.
        $logger = $this->recordingLogger();
        $plugin = new MusicBrainzPlugin(null, $logger);
        $plugin->configure([
            'enabled' => true,
            'user_agent' => 'PhlixTest/1.0 (https://example.com/contact)',
            'auto_enrich' => true,
            'fetch_album_art' => false,
            'search_depth' => 'fast',
            'rate_limit_delay' => 0,
        ]);

        $repo = $this->createStub(ItemRepository::class);
        $repo->method('findById')->willThrowException(new \RuntimeException($this->poisonMessage()));

        $container = new class ($repo) implements ContainerInterface {
            public function __construct(private ItemRepository $repo)
            {
            }

            public function get(string $id): mixed
            {
                return $id === ItemRepository::class ? $this->repo : new NullLogger();
            }

            public function has(string $id): bool
            {
                return true;
            }
        };

        $plugin->onEnable($container);
        $plugin->onMediaItemAdded(new MediaItemAdded('item-1', 'lib-1', '/music/a.flac', 'track'));

        $this->assertTrue($plugin->drainOne(), 'The poisoned leg must still report its dispatch.');

        $failed = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => str_contains($r['message'], 'enrichment leg failed')
        ));
        $this->assertCount(1, $failed, 'The guard leaves exactly its one line.');
        $this->assertSame('error', $failed[0]['level']);
        $this->assertSame('item-1', $failed[0]['context']['media_item_id']);

        $logged = (string)$failed[0]['context']['error'];
        $this->assertSame(
            0,
            preg_match('/[\x00-\x1F\x7F\p{Cf}]/u', $logged) ?: 0,
            'A raw getMessage() would leave ESC/CR/LF/NUL in the sink.'
        );
        $this->assertSame(256, mb_strlen($logged), 'The cap must bind at the shared 256-codepoint fence.');
        $this->assertStringContainsString('boom', $logged, 'Scrub fences, it does not blank.');
    }
}
