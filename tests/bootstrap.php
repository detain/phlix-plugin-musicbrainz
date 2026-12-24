<?php

/**
 * bootstrap.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

// Load the composer autoloader
require_once __DIR__ . '/../vendor/autoload.php';

/**
 * Suite-scoped home for the machine-wide shared pacing file (S-mb-002 r1).
 *
 * MusicBrainzPlugin::buildApi() wires every plugin-built client onto the
 * default SharedRateLedger, whose path resolves from the venue
 * (MusicBrainzApi::RATE_STATE_PATH_ENV). Without an override here, any test
 * that drives a real pacing leg transacts the ONE temp-dir file the whole
 * machine shares: the suite would stack slots against other processes, and
 * a window another process legitimately left there (backoffUntilMs in the
 * future) makes the refused park throw, the collapse law swallows it and
 * legs silently stop dialing — order- and host-coupled failures on a box
 * where lanes run suites in parallel. Point the run at a private scratch
 * file instead; the production posture (unset env → temp-dir file) is
 * untouched.
 */
$suiteRateStatePath = sprintf(
    '%s/%s-%d-%s.json',
    sys_get_temp_dir(),
    'phlix-musicbrainz-rate-suite',
    getmypid(),
    bin2hex(random_bytes(4))
);
putenv(Phlix\Plugin\MusicBrainz\MusicBrainzApi::RATE_STATE_PATH_ENV . '=' . $suiteRateStatePath);
register_shutdown_function(static function () use ($suiteRateStatePath): void {
    @unlink($suiteRateStatePath);
});
unset($suiteRateStatePath);

/**
 * Stub for host-supplied Phlix\Media\Library\ItemRepository class.
 *
 * The real ItemRepository lives in the Phlix server and is not part of this
 * plugin's dependency closure. We register a minimal stub so that the plugin
 * can be instantiated in unit tests.
 *
 * NOTE: This class must NOT be final because PHPUnit needs to create a mock.
 */
if (!class_exists(\Phlix\Media\Library\ItemRepository::class)) {
    class ItemRepositoryStub
    {
        public function findById(string $id): ?array
        {
            return null;
        }

        public function findByQuery(array $query): array
        {
            return [];
        }

        /**
         * Mirrors the real host signature so PHPUnit can mock/assert the
         * enrichment persistence call.
         *
         * @param array<string, mixed> $data
         */
        public function update(string $id, array $data): void
        {
        }
    }

    class_alias(ItemRepositoryStub::class, \Phlix\Media\Library\ItemRepository::class);
}

/**
 * Stub for host-supplied Phlix\Media\Library\MediaItem class.
 *
 * Mirrors the pattern used in other plugin tests. The promoted properties are
 * readonly and fromRow() carries the host's `metadata_json` decode law (JSON
 * string decoded to a string-keyed array; every scalar fallback is '' — see
 * phlix-server MediaItem::fromRow) so this runtime stub and the phpstan-side
 * tests/Stub/PhlixMediaItem agree on the mirrored shape (the zero-baseline
 * scheme promises verbatim signatures; re-anchored by S-musicbrainz-23);
 * src/ and tests/ only ever read items, never mutate them.
 */
if (!class_exists(\Phlix\Media\Library\MediaItem::class)) {
    final class MediaItemStubForMusicBrainz
    {
        public function __construct(
            public readonly string $id,
            public readonly string $name,
            public readonly string $type,
            public readonly string $path,
            public readonly array $metadata = [],
        ) {
        }

        public static function fromRow(array $row): self
        {
            $metadata = [];
            $rawJson = $row['metadata_json'] ?? null;
            if (is_string($rawJson)) {
                $decoded = json_decode($rawJson, true);
                if (is_array($decoded)) {
                    foreach ($decoded as $key => $value) {
                        if (is_string($key)) {
                            $metadata[$key] = $value;
                        }
                    }
                }
            }

            return new self(
                id: is_string($row['id'] ?? null) ? $row['id'] : '',
                name: is_string($row['name'] ?? null) ? $row['name'] : '',
                type: is_string($row['type'] ?? null) ? $row['type'] : '',
                path: is_string($row['path'] ?? null) ? $row['path'] : '',
                metadata: $metadata,
            );
        }
    }

    class_alias(MediaItemStubForMusicBrainz::class, \Phlix\Media\Library\MediaItem::class);
}

/**
 * Runtime venue double for the resident Workerman worker handle.
 *
 * src/HttpClient.php string-compares `Workerman\Worker::$eventLoopClass`
 * behind a class_exists() guard (phlix-musicbrainz-001 transport gate); the
 * real class ships in the phlix-server process, not in this plugin's
 * composer graph. This guarded alias lets the selection tests set the venue
 * on a bare bench exactly like the host tests do. Never transports anything
 * — it is the runtime twin of the analysis-only tests/Stub/WorkermanWorker.php.
 */
if (!class_exists(\Workerman\Worker::class)) {
    class VenueWorkerStub
    {
        /** @var string|null */
        public static $eventLoopClass = null;
    }

    class_alias(VenueWorkerStub::class, \Workerman\Worker::class);
}

/**
 * Inert presence-double for the resident Workerman HTTP client.
 *
 * With this alias present, `class_exists(Workerman\Http\Client)` no longer
 * short-circuits the venue gate on the bench: selection of the async leg is
 * proven to ride the gate, never the accident of an absent class (the old
 * pre-[phlix-musicbrainz-001] bug shape). The double carries NO request()
 * method, so a venue-gate regression that let the real-client path be built
 * end-to-end on the bench fatals loudly in the test that tripped it. Every
 * existing async test injects its own scripted factory, so this class is
 * never constructed there.
 */
if (!class_exists(\Workerman\Http\Client::class)) {
    class ResidentHttpClientDouble
    {
    }

    class_alias(ResidentHttpClientDouble::class, \Workerman\Http\Client::class);
}

/**
 * Faux-coroutine venue double for ext-swoole, only when the extension is
 * absent (CI benches). On hosts where Swoole is loaded the real class wins
 * the race and the selection tests drive a real \Swoole\Coroutine\run()
 * context instead of this counter.
 */
if (!class_exists(\Swoole\Coroutine::class)) {
    final class CoroutineVenueDouble
    {
        public static int $cid = -1;

        public static function getCid(): int
        {
            return self::$cid;
        }
    }

    class_alias(CoroutineVenueDouble::class, \Swoole\Coroutine::class);
}
