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
