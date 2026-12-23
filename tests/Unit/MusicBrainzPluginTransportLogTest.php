<?php

/**
 * The transport's diagnostic sink reaches the plugin's PSR-3 logger.
 *
 * phlix-musicbrainz-012: HttpClient's async leg classifies every never-
 * completing exchange into a transport event [phlix-musicbrainz-051] and
 * hands it to a sink that defaulted to error_log. The plugin's buildApi()
 * never passed a sink, so in a host-shaped run (logger injected or adopted
 * from the container at onEnable) the cause identity — the one piece the
 * generic status-null API-layer warning cannot carry — bypassed the host log
 * channel entirely. buildApi now wires the sink to the plugin logger as a
 * warning record; these pins drive a real async transport event through the
 * plugin-built API and assert it lands on the logger double, not error_log.
 * The standalone default (a directly constructed HttpClient with no sink)
 * keeps writing error_log and is pinned in HttpClientAsyncWaitTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use Phlix\Plugin\MusicBrainz\HttpClient;
use Phlix\Plugin\MusicBrainz\MusicBrainzApi;
use Phlix\Plugin\MusicBrainz\MusicBrainzPlugin;
use Phlix\Plugin\MusicBrainz\MusicBrainzSettings;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionObject;

final class MusicBrainzPluginTransportLogTest extends TestCase
{
    private const ARTIST_MBID = '03ee8da9-ff5a-4a42-a758-07cbd0caca2b';

    protected function setUp(): void
    {
        parent::setUp();
        MusicBrainzApi::clearProcessState();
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

    /**
     * @return array<array-key, mixed>
     */
    private function privateProp(object $owner, string $name): mixed
    {
        $property = (new ReflectionObject($owner))->getProperty($name);

        return $property->getValue($owner);
    }

    private function setPrivateProp(object $owner, string $name, mixed $value): void
    {
        $property = (new ReflectionObject($owner))->getProperty($name);
        $property->setValue($owner, $value);
    }

    private function containerWith(LoggerInterface $logger): ContainerInterface
    {
        return new class ($logger) implements ContainerInterface {
            public function __construct(private LoggerInterface $logger)
            {
            }

            public function get(string $id): mixed
            {
                if ($id === LoggerInterface::class) {
                    return $this->logger;
                }

                return null;
            }

            public function has(string $id): bool
            {
                return $id === LoggerInterface::class;
            }
        };
    }

    /**
     * Scripted async transport whose request() delivers one error arrival —
     * the same shape HttpClientAsyncWaitTest drives the [051] leg with.
     */
    private function scriptErrorClient(): object
    {
        return new class () {
            /**
             * @param array<string, mixed> $options
             */
            public function request(string $url, array $options = []): void
            {
                /** @var callable(\Throwable): void $error */
                $error = $options['error'];
                $error(new \RuntimeException('scripted async failure'));
            }
        };
    }

    /**
     * The plugin-built API, with its HttpClient forced onto the async leg by
     * installing the scripted factory seam the way the constructor would
     * (the seam itself is public on HttpClient's constructor; the plugin's
     * buildApi deliberately passes only the sink, so the test stands in for
     * the resident venue that selects async in production).
     */
    private function apiWithAsyncLeg(MusicBrainzPlugin $plugin): MusicBrainzApi
    {
        $api = $this->privateProp($plugin, 'api');
        $this->assertInstanceOf(MusicBrainzApi::class, $api);

        $http = $this->privateProp($api, 'httpClient');
        $this->assertInstanceOf(HttpClient::class, $http);

        $client = $this->scriptErrorClient();
        $this->setPrivateProp($http, 'asyncClientFactory', static fn (array $config): object => $client);
        $this->setPrivateProp($http, 'asyncSeamInjected', true);

        return $api;
    }

    /**
     * @return list<array{level: string, message: string, context: array<string, mixed>}>
     */
    private function transportEvents(LoggerInterface $logger): array
    {
        /** @var list<array{level: string, message: string, context: array<string, mixed>}> $records */
        $records = array_values(array_filter(
            $this->privateProp($logger, 'records') ?? [],
            static fn (array $r): bool => str_contains($r['message'], 'async transport error')
        ));

        return $records;
    }

    public function testTransportEventReachesTheConstructorLogger(): void
    {
        // Host shape one: the embedder injects the logger at construction.
        // The async transport error must surface as a warning record on
        // that logger — with its cause identity — and must NOT reach the
        // error_log default (the sink the plugin no longer leaves unbuilt).
        $logger = $this->recordingLogger();
        $plugin = new MusicBrainzPlugin(new MusicBrainzSettings(), $logger);
        $api = $this->apiWithAsyncLeg($plugin);

        $file = tempnam(sys_get_temp_dir(), 'mb-012-sink-');
        $this->assertIsString($file);
        /** @var string|false $previous */
        $previous = ini_get('error_log');

        try {
            ini_set('error_log', $file);

            $this->assertNull($api->getArtist(self::ARTIST_MBID), 'The collapse law is untouched by the wiring.');

            $events = $this->transportEvents($logger);
            $this->assertCount(1, $events, 'The transport event reaches the injected logger exactly once.');
            $this->assertSame('warning', $events[0]['level']);
            $this->assertSame('RuntimeException', $events[0]['context']['cause']);
            $this->assertSame('scripted async failure', $events[0]['context']['error']);
            $this->assertStringContainsString(
                '/ws/2/artist/' . self::ARTIST_MBID,
                (string)$events[0]['context']['target'],
                'The dial target rides the diagnostic line through the fence.'
            );

            $written = (string) file_get_contents($file);
            $this->assertStringNotContainsString(
                'async transport error',
                $written,
                'A host-shaped run must not fall through to the error_log default.'
            );
        } finally {
            ini_set('error_log', is_string($previous) ? $previous : '');
            unlink($file);
        }
    }

    public function testTransportEventReachesTheContainerLoggerAfterEnable(): void
    {
        // Host shape two (the resident-worker path): the plugin starts with
        // the NullLogger default and adopts the container logger at
        // onEnable, which rebuilds the api. The sink baked by that rebuild
        // must carry the ADOPTED logger — the same rebind law the
        // api-layer warnings already obey, now proven for the transport
        // events too.
        $logger = $this->recordingLogger();
        $plugin = new MusicBrainzPlugin();
        $plugin->configure([
            'enabled' => true,
            'user_agent' => 'PhlixTest/1.0 (https://example.com/contact)',
            'rate_limit_delay' => 0,
        ]);
        $plugin->onEnable($this->containerWith($logger));

        $api = $this->apiWithAsyncLeg($plugin);
        $this->assertNull($api->getArtist(self::ARTIST_MBID));

        $events = $this->transportEvents($logger);
        $this->assertCount(1, $events, 'The adopted container logger receives the transport event.');
        $this->assertSame('RuntimeException', $events[0]['context']['cause']);
    }

    public function testConfigureRebuildKeepsTheSinkOnTheCurrentLogger(): void
    {
        // configure() rebuilds the api from new settings; the rebuilt
        // client's sink must land on the same logger the plugin holds —
        // a settings save may not silently demote transport events back to
        // error_log.
        $logger = $this->recordingLogger();
        $plugin = new MusicBrainzPlugin(new MusicBrainzSettings(), $logger);
        $plugin->configure([
            'enabled' => true,
            'user_agent' => 'PhlixTest/1.0 (https://example.com/contact)',
            'rate_limit_delay' => 0,
        ]);

        $api = $this->apiWithAsyncLeg($plugin);
        $this->assertNull($api->getArtist(self::ARTIST_MBID));

        $this->assertCount(1, $this->transportEvents($logger), 'The post-configure client still speaks to the logger.');
    }
}
