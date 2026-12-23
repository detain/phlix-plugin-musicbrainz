<?php

/**
 * MusicBrainzPlugin enrichment-path unit tests.
 *
 * Asserts consequences: the MediaItemAdded handler defers (no inline HTTP),
 * the deferred drain enriches and PERSISTS via ItemRepository::update(), and
 * onEnable performs zero HTTP.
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
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class MusicBrainzPluginEnrichmentTest extends TestCase
{

    protected function setUp(): void
    {
        parent::setUp();

        // Drop the process-wide backoff/memo state so each test starts clean.
        \Phlix\Plugin\MusicBrainz\MusicBrainzApi::clearProcessState();
    }
    private const VALID_UA = 'PhlixTest/1.0 (https://example.com/contact)';

    /**
     * A recording-match response set for the "fast" search depth.
     *
     * @return array<string, string>
     */
    private function recordingMatchResponses(): array
    {
        return [
            '/recording' => (string) json_encode([
                'recordings' => [
                    [
                        'id' => 'rec-1',
                        'title' => 'Test Track',
                        'length' => 180000,
                        'score' => 100,
                        'artist-credit' => [
                            [
                                'name' => 'Test Artist',
                                'artist' => ['id' => '0fa4cb6d-5c36-4252-8bd4-94b0f2cf9714', 'name' => 'Test Artist'],
                            ],
                        ],
                        'releases' => [['id' => 'f1409172-1d05-42d5-83ea-f703bb3beedb']],
                    ],
                ],
            ]),
            '/release/f1409172-1d05-42d5-83ea-f703bb3beedb' => (string) json_encode([
                'id' => 'f1409172-1d05-42d5-83ea-f703bb3beedb',
                'title' => 'Test Album',
                'date' => '2024-01-01',
            ]),
        ];
    }

    /**
     * @param array<string, string> $responses
     */
    private function countingClient(array $responses = []): HttpClientInterface
    {
        return new class ($responses) implements HttpClientInterface {
            public int $calls = 0;

            /** @param array<string, string> $responses */
            public function __construct(private array $responses)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->calls++;
                foreach ($this->responses as $pattern => $body) {
                    if (str_contains($url, $pattern)) {
                        return HttpResponse::fromBody($body);
                    }
                }
                return HttpResponse::failure();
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

    /**
     * Replace the plugin's API client (and its enricher) with a spy so the
     * underlying HTTP transport can be observed.
     */
    private function injectApi(MusicBrainzPlugin $plugin, MusicBrainzApi $api): void
    {
        $ref = new \ReflectionObject($plugin);

        $apiProp = $ref->getProperty('api');
        $apiProp->setValue($plugin, $api);

        $settingsProp = $ref->getProperty('settings');
        $settings = $settingsProp->getValue($plugin);

        $loggerProp = $ref->getProperty('logger');
        $logger = $loggerProp->getValue($plugin);
        $logger = $logger instanceof LoggerInterface ? $logger : new NullLogger();

        $enrProp = $ref->getProperty('enricher');
        $enrProp->setValue($plugin, new MetadataEnricher($api, $settings, $logger));
    }

    private function enabledPlugin(): MusicBrainzPlugin
    {
        $plugin = new MusicBrainzPlugin();
        $plugin->configure([
            'enabled' => true,
            'user_agent' => self::VALID_UA,
            'auto_enrich' => true,
            'fetch_album_art' => false,
            'search_depth' => 'fast',
            'rate_limit_delay' => 0,
        ]);

        return $plugin;
    }

    public function testHandlerDefersEnrichmentAndDoesNoInlineHttp(): void
    {
        $client = $this->countingClient($this->recordingMatchResponses());
        $plugin = $this->enabledPlugin();
        $this->injectApi($plugin, new MusicBrainzApi($client, self::VALID_UA, 0));
        $plugin->onEnable($this->container(null));

        $plugin->onMediaItemAdded(new MediaItemAdded('item-1', 'lib-1', '/music/a.flac', 'track'));

        // The handler must ONLY enqueue — no HTTP during the scan-driven event.
        $this->assertSame(1, $plugin->queueSize(), 'Item must be queued, not enriched inline.');
        $this->assertSame(0, $client->calls, 'Handler must not perform any HTTP inline.');
    }

    public function testNonMusicItemIsNotQueued(): void
    {
        $plugin = $this->enabledPlugin();
        $this->injectApi($plugin, new MusicBrainzApi($this->countingClient(), self::VALID_UA, 0));
        $plugin->onEnable($this->container(null));

        $plugin->onMediaItemAdded(new MediaItemAdded('movie-1', 'lib-1', '/movies/x.mkv', 'movie'));

        $this->assertSame(0, $plugin->queueSize());
    }

    public function testDrainEnrichesAndPersistsViaItemRepositoryUpdate(): void
    {
        $repo = $this->createMock(ItemRepository::class);
        $repo->method('findById')->willReturn([
            'id' => 'item-1',
            'name' => 'Test Track',
            'type' => 'track',
            'path' => '/music/a.flac',
            'metadata_json' => json_encode(['artist' => 'Test Artist']),
        ]);

        // The persistence consequence: update() called once, writing a
        // metadata_json blob that carries the MusicBrainz enrichment.
        $repo->expects($this->once())
            ->method('update')
            ->with(
                $this->identicalTo('item-1'),
                $this->callback(function (array $data): bool {
                    return isset($data['metadata_json']['musicbrainz'])
                        && is_array($data['metadata_json']['musicbrainz'])
                        && ($data['metadata_json']['musicbrainz']['tracks']['title'] ?? null) === 'Test Track';
                })
            );

        $plugin = $this->enabledPlugin();
        $this->injectApi($plugin, new MusicBrainzApi($this->countingClient($this->recordingMatchResponses()), self::VALID_UA, 0));
        $plugin->onEnable($this->container($repo));

        $plugin->onMediaItemAdded(new MediaItemAdded('item-1', 'lib-1', '/music/a.flac', 'track'));

        // Deferred drain does the work and persists.
        $this->assertTrue($plugin->drainOne(), 'First drain must dispatch the queued item.');
        $this->assertSame(0, $plugin->queueSize());
    }

    public function testDrainDoesNotPersistWhenNoMatch(): void
    {
        $repo = $this->createMock(ItemRepository::class);
        $repo->method('findById')->willReturn([
            'id' => 'item-1',
            'name' => 'Nonexistent Track',
            'type' => 'track',
            'path' => '/music/a.flac',
            'metadata_json' => json_encode([]),
        ]);
        $repo->expects($this->never())->method('update');

        $plugin = $this->enabledPlugin();
        // Empty response set -> no MusicBrainz match -> nothing to persist.
        $this->injectApi($plugin, new MusicBrainzApi($this->countingClient([]), self::VALID_UA, 0));
        $plugin->onEnable($this->container($repo));

        $plugin->onMediaItemAdded(new MediaItemAdded('item-1', 'lib-1', '/music/a.flac', 'track'));
        $plugin->drainOne();
    }

    /**
     * M-MUSICBRAINZ-07: a partial enrichment must not wipe previously
     * persisted sections. Before the merge, persist() replaced the whole
     * `musicbrainz` namespace — so a failed /release/ leg silently deleted
     * the album, artist and art results of every earlier successful run.
     */
    public function testPartialEnrichmentPreservesPreviouslyPersistedSections(): void
    {
        $repo = $this->createMock(ItemRepository::class);
        $repo->method('findById')->willReturn([
            'id' => 'item-1',
            'name' => 'Test Track',
            'type' => 'track',
            'path' => '/music/a.flac',
            'metadata_json' => json_encode([
                'artist' => 'Test Artist',
                'musicbrainz' => [
                    'artist' => ['name' => 'Prior Artist'],
                    'album' => ['title' => 'Prior Album'],
                    'tracks' => ['title' => 'Old Track'],
                    'album_art' => true,
                ],
            ]),
        ]);

        $repo->expects($this->once())
            ->method('update')
            ->with(
                $this->identicalTo('item-1'),
                $this->callback(function (array $data): bool {
                    $mb = $data['metadata_json']['musicbrainz'] ?? null;
                    if (!is_array($mb)) {
                        return false;
                    }
                    return ($mb['album']['title'] ?? null) === 'Prior Album'
                        && ($mb['artist']['name'] ?? null) === 'Prior Artist'
                        && ($mb['tracks']['title'] ?? null) === 'Test Track'
                        && ($mb['album_art'] ?? null) === true;
                })
            );

        $plugin = $this->enabledPlugin();
        // The recording leg matches; the release leg has NO response, so the
        // album section comes back empty for this run and must be carried.
        $responses = $this->recordingMatchResponses();
        unset($responses['/release/f1409172-1d05-42d5-83ea-f703bb3beedb']);
        $this->injectApi($plugin, new MusicBrainzApi($this->countingClient($responses), self::VALID_UA, 0));
        $plugin->onEnable($this->container($repo));

        $plugin->onMediaItemAdded(new MediaItemAdded('item-1', 'lib-1', '/music/a.flac', 'track'));

        $this->assertTrue($plugin->drainOne(), 'First drain must dispatch the queued item.');
    }

    /**
     * phlix-musicbrainz-038 (lost-update conviction): a host-side
     * metadata_json update landing INSIDE the multi-second enrich leg must
     * survive the persist. The fake repository serves the pre-update row on
     * the leg-start read and the host-corrected row on the persist-time
     * re-read; the written blob must carry the HOST keys (the stale
     * leg-start copy never contained them — the old whole-map write silently
     * clobbered them) while the `musicbrainz` namespace stays ours, and the
     * leg must still perform exactly ONE DB write.
     */
    public function testHostSideMetadataUpdateLandingMidLegSurvivesPersist(): void
    {
        $repo = new class extends ItemRepository {
            public int $findByIdCalls = 0;
            public int $updateCalls = 0;
            /** @var array<string, mixed>|null */
            public ?array $written = null;

            public function findById(string $id): ?array
            {
                $this->findByIdCalls++;
                // Call 2 is the persist-time re-read: the scanner rewrote
                // metadata_json inside the leg window (corrected artist +
                // a brand-new id3 section).
                $afterHostUpdate = $this->findByIdCalls >= 2;

                return [
                    'id' => 'item-1',
                    'name' => 'Test Track',
                    'type' => 'track',
                    'path' => '/music/a.flac',
                    'metadata_json' => json_encode($afterHostUpdate
                        ? ['artist' => 'Scanner-Corrected Artist', 'id3' => ['album' => 'Host Album']]
                        : ['artist' => 'Test Artist']),
                ];
            }

            public function update(string $id, array $data): void
            {
                $this->updateCalls++;
                $this->written = $data;
            }
        };

        $plugin = $this->enabledPlugin();
        $this->injectApi($plugin, new MusicBrainzApi($this->countingClient($this->recordingMatchResponses()), self::VALID_UA, 0));
        $plugin->onEnable($this->container($repo));

        $plugin->onMediaItemAdded(new MediaItemAdded('item-1', 'lib-1', '/music/a.flac', 'track'));

        $this->assertTrue($plugin->drainOne());

        $this->assertSame(2, $repo->findByIdCalls, 'Leg-start read plus the persist-time re-read — no more.');
        $this->assertSame(1, $repo->updateCalls, 'The guard adds a read, never a second write.');

        $metadata = is_array($repo->written) ? ($repo->written['metadata_json'] ?? null) : null;
        $this->assertIsArray($metadata);
        // Other-keys law: the mid-leg host update survives the persist.
        $this->assertSame('Scanner-Corrected Artist', $metadata['artist'] ?? null);
        $this->assertSame(['album' => 'Host Album'], $metadata['id3'] ?? null);
        // Section-scoped law: the musicbrainz namespace is ours.
        $this->assertSame('Test Track', $metadata['musicbrainz']['tracks']['title'] ?? null);
    }

    /**
     * phlix-musicbrainz-038 (fallback arm): a row DELETED inside the leg
     * window leaves the persist on the leg-start map — the guard neither
     * invents an empty write nor skips the final update (host-side no-op for
     * a vanished id), keeping the pre-guard shape for that race.
     */
    public function testPersistFallsBackToLegStartMapWhenRowVanishesMidLeg(): void
    {
        $repo = new class extends ItemRepository {
            public int $findByIdCalls = 0;
            public int $updateCalls = 0;
            /** @var array<string, mixed>|null */
            public ?array $written = null;

            public function findById(string $id): ?array
            {
                $this->findByIdCalls++;
                if ($this->findByIdCalls >= 2) {
                    return null;
                }

                return [
                    'id' => 'item-1',
                    'name' => 'Test Track',
                    'type' => 'track',
                    'path' => '/music/a.flac',
                    'metadata_json' => json_encode(['artist' => 'Test Artist']),
                ];
            }

            public function update(string $id, array $data): void
            {
                $this->updateCalls++;
                $this->written = $data;
            }
        };

        $plugin = $this->enabledPlugin();
        $this->injectApi($plugin, new MusicBrainzApi($this->countingClient($this->recordingMatchResponses()), self::VALID_UA, 0));
        $plugin->onEnable($this->container($repo));

        $plugin->onMediaItemAdded(new MediaItemAdded('item-1', 'lib-1', '/music/a.flac', 'track'));

        $this->assertTrue($plugin->drainOne());

        $this->assertSame(2, $repo->findByIdCalls);
        $this->assertSame(1, $repo->updateCalls);

        $metadata = is_array($repo->written) ? ($repo->written['metadata_json'] ?? null) : null;
        $this->assertIsArray($metadata);
        $this->assertSame('Test Artist', $metadata['artist'] ?? null, 'Vanished-row fallback keeps the leg-start keys.');
        $this->assertSame('Test Track', $metadata['musicbrainz']['tracks']['title'] ?? null);
    }

    /**
     * M-MUSICBRAINZ-12: host metadata_json is open-ended mixed (ID3-style
     * multi-value tags persist as arrays). Before the boundary parse, an
     * array artist/duration flowed raw into strict_types ?string/?int params
     * and killed the drain with a TypeError. After it, non-conforming values
     * parse away and enrichment proceeds with what survives.
     */
    public function testEnrichItemSurvivesWronglyTypedHostMetadata(): void
    {
        $repo = $this->createMock(ItemRepository::class);
        $repo->method('findById')->willReturn([
            'id' => 'item-1',
            'name' => 'Test Track',
            'type' => 'track',
            'path' => '/music/a.flac',
            'metadata_json' => json_encode([
                'artist' => ['First Name', 'Second Name'],
                'album' => 42,
                'duration' => ['not', 'a', 'number'],
                'isrc' => ['USRC12345678'],
            ]),
        ]);
        $repo->expects($this->never())->method('update');

        $plugin = $this->enabledPlugin();
        $client = $this->countingClient([]);
        $this->injectApi($plugin, new MusicBrainzApi($client, self::VALID_UA, 0));
        $plugin->onEnable($this->container($repo));

        $result = $plugin->enrichItem('item-1');

        $this->assertNotNull($result, 'Wrongly-typed host metadata must degrade to null, never throw.');
        $this->assertFalse($result->hasData());
    }

    /**
     * phlix-musicbrainz-025 (S-mb-019): the 512-codepoint cap counts ACROSS
     * newlines, not up to the first one. Without the `s` modifier `.` refuses
     * \n, so a multi-line raw tag value reached the enricher truncated to its
     * first line — a 601-codepoint value with a newline at offset 200 was
     * silently clipped to 200. Pinned through reflection because stringMeta
     * is the plugin's private boundary parse.
     */
    public function testStringMetaCapCountsCodepointsAcrossNewlines(): void
    {
        $cap = new \ReflectionMethod(MusicBrainzPlugin::class, 'stringMeta');

        // 200 + newline + 400 = 601 codepoints: past the cap, with the first
        // line alone nowhere near it.
        $value = str_repeat('a', 200) . "\n" . str_repeat('b', 400);

        $parsed = $cap->invoke(null, $value);

        $this->assertNotNull($parsed);
        $this->assertSame(512, mb_strlen($parsed), 'The cap must count codepoints across the newline.');
        $this->assertStringContainsString("\n", $parsed, 'The newline itself must survive the slice.');
        $this->assertSame(mb_substr($value, 0, 512), $parsed, 'The slice is the first 512 codepoints of the raw value.');

        // Codepoints, not bytes: 2 + 600 multibyte characters past the cap.
        $multibyte = 'x' . "\n" . str_repeat('é', 600);

        $parsed = $cap->invoke(null, $multibyte);

        $this->assertNotNull($parsed);
        $this->assertSame(512, mb_strlen($parsed), 'The cap binds at 512 codepoints.');
        $this->assertGreaterThan(512, strlen($parsed), '...however many bytes that is.');
    }

    /**
     * M-MUSICBRAINZ-12 (drain guard): a throw inside enrichItem must abort
     * only the one item. drainOne() swallows+logs and reports the dispatch,
     * so the Workerman timer chain survives a poisoned item.
     */
    public function testDrainOneSurvivesEnrichmentThrowAndKeepsTheTimerAlive(): void
    {
        $repo = $this->createStub(ItemRepository::class);
        $repo->method('findById')->willThrowException(new \RuntimeException('DB exploded'));

        $plugin = $this->enabledPlugin();
        $this->injectApi($plugin, new MusicBrainzApi($this->countingClient([]), self::VALID_UA, 0));
        $plugin->onEnable($this->container($repo));

        $plugin->onMediaItemAdded(new MediaItemAdded('item-1', 'lib-1', '/music/a.flac', 'track'));

        $this->assertTrue($plugin->drainOne(), 'Dispatched item must report true even when its leg exploded.');
        $this->assertSame(0, $plugin->queueSize());
    }

    public function testOnEnablePerformsZeroHttp(): void
    {
        $client = $this->countingClient($this->recordingMatchResponses());
        $plugin = $this->enabledPlugin();
        $this->injectApi($plugin, new MusicBrainzApi($client, self::VALID_UA, 0));

        $plugin->onEnable($this->container(null));

        $this->assertSame(0, $client->calls, 'onEnable must not perform any HTTP (boot-safe wire step).');
    }

    /**
     * Read the plugin's live queue instance (test seam).
     */
    private function queueOf(MusicBrainzPlugin $plugin): EnrichmentQueue
    {
        $prop = (new \ReflectionObject($plugin))->getProperty('queue');

        return $prop->getValue($plugin);
    }

    /**
     * Swap in a queue with a controlled clock and an explicit in-flight
     * window, so window behaviour is observable without waiting on wall time.
     * onEnable() never rebuilds the queue, so injection order is free.
     */
    private function injectQueue(MusicBrainzPlugin $plugin, float &$now, int $window): EnrichmentQueue
    {
        $queue = new EnrichmentQueue(1.0, 10000, static function () use (&$now): float {
            return $now;
        }, $window);

        $prop = (new \ReflectionObject($plugin))->getProperty('queue');
        $prop->setValue($plugin, $queue);

        return $queue;
    }

    /**
     * phlix-musicbrainz-006 (pins 1-2): a running leg must observe its own
     * in-flight slot — that is what blocks the next timer coroutine — and a
     * successful drain must leave the ledger empty.
     */
    public function testLegSeesItsOwnInFlightSlotAndReleasesItOnSuccess(): void
    {
        $plugin = $this->enabledPlugin();
        $this->injectApi($plugin, new MusicBrainzApi($this->countingClient($this->recordingMatchResponses()), self::VALID_UA, 0));

        $observed = [];
        $repo = $this->createMock(ItemRepository::class);
        $repo->method('findById')->willReturnCallback(
            function (string $id) use (&$observed, $plugin): ?array {
                // Read the live queue at leg time (window default 2).
                $observed[] = $this->queueOf($plugin)->inFlightCount();

                return [
                    'id' => 'item-1',
                    'name' => 'Test Track',
                    'type' => 'track',
                    'path' => '/music/a.flac',
                    'metadata_json' => json_encode(['artist' => 'Test Artist']),
                ];
            }
        );
        $repo->expects($this->once())->method('update');

        $plugin->onEnable($this->container($repo));

        $plugin->onMediaItemAdded(new MediaItemAdded('item-1', 'lib-1', '/music/a.flac', 'track'));

        $this->assertTrue($plugin->drainOne());
        // phlix-musicbrainz-038: a leg now reads twice — at start and inside
        // persist() immediately before its single write. Both reads happen
        // while the leg owns its slot, so EVERY observation must be exactly 1
        // (the pin's law is slot ownership, not the call count).
        $this->assertNotSame([], $observed);
        foreach ($observed as $seen) {
            $this->assertSame(1, $seen, 'A running leg must hold exactly its own window slot.');
        }
        $this->assertSame(0, $plugin->inFlightCount(), 'A completed leg must free its slot.');
        $this->assertSame(0, $plugin->queueSize());
    }

    /**
     * phlix-musicbrainz-006 (pin 1): with the window full, a drain tick is
     * refused outright — the pending backlog stays untouched — and dispatch
     * resumes only when a completion frees a slot (and spacing allows).
     */
    public function testDrainTickIsRefusedWhileTheWindowIsFullOfInFlightLegs(): void
    {
        $now = 0.0;

        $plugin = $this->enabledPlugin();
        $this->injectApi($plugin, new MusicBrainzApi($this->countingClient([]), self::VALID_UA, 0));
        $plugin->onEnable($this->container(null));
        $queue = $this->injectQueue($plugin, $now, 1);

        $plugin->onMediaItemAdded(new MediaItemAdded('item-1', 'lib-1', '/music/a.flac', 'track'));
        $plugin->onMediaItemAdded(new MediaItemAdded('item-2', 'lib-1', '/music/b.flac', 'track'));
        $this->assertSame(2, $plugin->queueSize());

        // A leg that started before this tick owns the only window slot.
        $queue->adoptInFlight('sibling-leg');

        $this->assertFalse($plugin->drainOne(), 'Window-full must refuse the drain tick.');
        $this->assertSame(2, $plugin->queueSize(), 'Refused dispatch must consume nothing.');

        $this->assertTrue($queue->completeLeg('sibling-leg'));
        $now = 1.0;
        $this->assertTrue($plugin->drainOne(), 'Freeing the slot must re-open dispatch.');
        $this->assertSame(1, $plugin->queueSize());
        $this->assertSame(0, $plugin->inFlightCount());
    }

    /**
     * phlix-musicbrainz-006 (pin 2): release is on completion — failure
     * included. A leg whose repository throws must still free its slot, or
     * one DB hiccup would deadlock the whole window.
     */
    public function testFailedLegStillReleasesTheWindowSlot(): void
    {
        $now = 0.0;

        $plugin = $this->enabledPlugin();
        $this->injectApi($plugin, new MusicBrainzApi($this->countingClient([]), self::VALID_UA, 0));

        $observed = [];
        $repo = $this->createStub(ItemRepository::class);
        $repo->method('findById')->willReturnCallback(
            function (string $id) use (&$observed, $plugin): array {
                $observed[] = $this->queueOf($plugin)->inFlightCount();
                throw new \RuntimeException('DB exploded');
            }
        );

        $plugin->onEnable($this->container($repo));
        $this->injectQueue($plugin, $now, 1);

        $plugin->onMediaItemAdded(new MediaItemAdded('item-1', 'lib-1', '/music/a.flac', 'track'));

        $this->assertTrue($plugin->drainOne(), 'Exploded leg still reports its dispatch.');
        $this->assertSame([1], $observed, 'The failing leg still owned its slot while running.');
        $this->assertSame(0, $plugin->inFlightCount(), 'A failed leg must not poison the window.');

        $plugin->onMediaItemAdded(new MediaItemAdded('item-2', 'lib-1', '/music/b.flac', 'track'));
        $now = 1.0;
        $this->assertTrue($plugin->drainOne(), 'The next leg must dispatch right after the release.');
        $this->assertSame(0, $plugin->inFlightCount());
    }

    /**
     * phlix-musicbrainz-006 (rebuild carry-over): configure() replaces the
     * queue; a leg dispatched before the rebuild must still own (and be able
     * to free) its slot on the new instance, while pending work carries too.
     */
    public function testConfigureRebuildCarriesInFlightLedger(): void
    {
        $now = 0.0;

        $plugin = $this->enabledPlugin();
        $this->injectApi($plugin, new MusicBrainzApi($this->countingClient([]), self::VALID_UA, 0));
        $plugin->onEnable($this->container(null));
        $oldQueue = $this->injectQueue($plugin, $now, 2);

        $oldQueue->adoptInFlight('leg-in-flight');
        $oldQueue->enqueue('pending-item');

        $plugin->configure([
            'enabled' => true,
            'user_agent' => self::VALID_UA,
            'auto_enrich' => true,
            'fetch_album_art' => false,
            'search_depth' => 'fast',
            'rate_limit_delay' => 1100,
        ]);

        $this->assertSame(1, $plugin->inFlightCount(), 'The in-flight slot must survive the rebuild.');
        $this->assertSame(1, $plugin->queueSize(), 'Pending backlog carry stays intact.');

        // The real completion lands on the NEW instance — it must bind.
        $newQueue = $this->queueOf($plugin);
        $this->assertTrue(
            $newQueue->completeLeg('leg-in-flight'),
            'Completion after rebuild must free the carried slot, not no-op on the dead instance.'
        );
        $this->assertSame(0, $plugin->inFlightCount());

        // The fresh queue uses the wall clock; first dispatch is immediate.
        $this->assertTrue($plugin->drainOne());
        $this->assertSame(0, $plugin->queueSize());
        $this->assertSame(0, $plugin->inFlightCount());
    }
}
