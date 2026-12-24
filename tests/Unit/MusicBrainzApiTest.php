<?php

/**
 * MusicBrainzApi unit tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use PHPUnit\Framework\TestCase;
use Phlix\Plugin\MusicBrainz\MetadataEnricher;
use Phlix\Plugin\MusicBrainz\MusicBrainzApi;
use Phlix\Plugin\MusicBrainz\MusicBrainzParkRefusal;
use Phlix\Plugin\MusicBrainz\MusicBrainzSettings;
use Phlix\Plugin\MusicBrainz\HttpClientInterface;
use Phlix\Plugin\MusicBrainz\HttpResponse;
use Psr\Log\LoggerInterface;

final class MusicBrainzApiTest extends TestCase
{

    protected function setUp(): void
    {
        parent::setUp();

        // Drop the process-wide backoff/memo state so each test starts clean.
        \Phlix\Plugin\MusicBrainz\MusicBrainzApi::clearProcessState();
    }
    public function testSearchArtistsReturnsEmptyArrayOnFailure(): void
    {
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                return HttpResponse::failure();
            }
        };

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 0);
        $result = $api->searchArtists('test');

        $this->assertSame([], $result);
    }

    public function testSearchArtistsParsesResponse(): void
    {
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                if (str_contains($url, '/artist')) {
                    return HttpResponse::fromBody(is_string(json_encode([
                        'artists' => [
                            ['id' => '54736453-1283-7eb6-02ab-1bae8501ee4c', 'name' => 'Test Artist', 'score' => 100],
                        ],
                    ])) ? (string)json_encode([
                        'artists' => [
                            ['id' => '54736453-1283-7eb6-02ab-1bae8501ee4c', 'name' => 'Test Artist', 'score' => 100],
                        ],
                    ]) : null);
                }
                return HttpResponse::failure();
            }
        };

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 0);
        $result = $api->searchArtists('test');

        $this->assertCount(1, $result);
        $this->assertSame('54736453-1283-7eb6-02ab-1bae8501ee4c', $result[0]['id']);
        $this->assertSame('Test Artist', $result[0]['name']);
    }

    public function testSearchReleasesReturnsEmptyArrayOnFailure(): void
    {
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                return HttpResponse::failure();
            }
        };

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 0);
        $result = $api->searchReleases('test album');

        $this->assertSame([], $result);
    }

    public function testSearchRecordingsReturnsEmptyArrayOnFailure(): void
    {
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                return HttpResponse::failure();
            }
        };

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 0);
        $result = $api->searchRecordings('test track');

        $this->assertSame([], $result);
    }

    public function testGetArtistReturnsNullOnFailure(): void
    {
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                return HttpResponse::failure();
            }
        };

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 0);
        $result = $api->getArtist('54736453-1283-7eb6-02ab-1bae8501ee4c');

        $this->assertNull($result);
    }

    /**
     * phlix-musicbrainz-005 [S-musicbrainz-10]: the bounded MBID→result memo.
     * A rescan used to re-walk the search→release→artist chain and re-pay a
     * pacing slot per exchange even when the ETag memo answered every leg
     * with a 304 — header-cheap, never PACING-cheap. This layer sits ABOVE
     * requestCached and answers stable entity lookups outright.
     */
    public function testResultMemoServesSecondReleaseLookupWithoutTransport(): void
    {
        $mbid = '46e86bb0-da81-fc70-4f3a-17ae0ab7c8e2';
        $client = new class ($mbid) implements HttpClientInterface {
            /** @var list<string> */
            public array $urls = [];

            public function __construct(private readonly string $mbid)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->urls[] = $url;

                return HttpResponse::fromBody((string) json_encode([
                    'id' => $this->mbid,
                    'title' => 'Memoized Album',
                ]));
            }
        };

        $api = new MusicBrainzApi($client, 'Test/1.0 (test@example.com)', 0);
        $first = $api->getRelease($mbid);
        $second = $api->getRelease($mbid);

        $this->assertNotNull($first);
        $this->assertSame($first, $second, 'The second lookup must serve the identical verdict.');
        $this->assertCount(1, $client->urls, 'A memo hit must cost ZERO HTTP — no pacing slot re-paid.');
    }

    public function testResultMemoNeverFossilizesNullVerdicts(): void
    {
        // Acceptance law (c): a null collapse is miss-or-failure
        // (M-MUSICBRAINZ-04) and must never become a memo verdict — the
        // same discipline that keeps transport failures out of the negative
        // memo. The next attempt re-pays and may succeed.
        $mbid = '54736453-1283-7eb6-02ab-1bae8501ee4c';
        $client = new class ($mbid) implements HttpClientInterface {
            /** @var list<string> */
            public array $urls = [];

            public function __construct(private readonly string $mbid)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->urls[] = $url;
                if (count($this->urls) === 1) {
                    return HttpResponse::failure();
                }

                return HttpResponse::fromBody((string) json_encode(['id' => $this->mbid, 'name' => 'Healed Artist']));
            }
        };

        $api = new MusicBrainzApi($client, 'Test/1.0 (test@example.com)', 0);
        $this->assertNull($api->getArtist($mbid), 'Transport failure collapses to null (M-MUSICBRAINZ-04).');
        $this->assertSame(
            'Healed Artist',
            $api->getArtist($mbid)['name'] ?? null,
            'A null verdict must not fossilize — the retry re-pays and heals.'
        );
        $this->assertCount(2, $client->urls, 'Failure re-paid, success served; the store stays verdict-clean.');
        $this->assertCount(1, $this->resultMemoStore(), 'Only the successful verdict is retained.');
    }

    public function testResultMemoKeysTheFinalIncludeVocabulary(): void
    {
        // Distinct vocabularies are distinct verdicts (S-09 leg-shape law):
        // a base-shape memo must never answer a widened request.
        $mbid = '46e86bb0-da81-fc70-4f3a-17ae0ab7c8e2';
        $client = new class ($mbid) implements HttpClientInterface {
            /** @var list<string> */
            public array $urls = [];

            public function __construct(private readonly string $mbid)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->urls[] = $url;

                return HttpResponse::fromBody((string) json_encode(['id' => $this->mbid]));
            }
        };

        $api = new MusicBrainzApi($client, 'Test/1.0 (test@example.com)', 0);
        $api->getRelease($mbid);
        $api->getRelease($mbid);
        $api->getRelease($mbid, ['recordings']);

        $this->assertCount(2, $client->urls, 'Same vocabulary is free; a different one re-pays.');
        $this->assertCount(2, $this->resultMemoStore(), 'Memo keys carry the inc vocabulary as its own discriminator.');
    }

    public function testMalformedMbidRefusalNeverBecomesAMemoVerdict(): void
    {
        $client = new class implements HttpClientInterface {
            /** @var list<string> */
            public array $urls = [];

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->urls[] = $url;

                return HttpResponse::failure();
            }
        };
        $api = new MusicBrainzApi($client, 'Test/1.0 (test@example.com)', 0);

        $this->assertNull($api->getRelease('not-an-mbid'));
        $this->assertNull($api->getRelease('not-an-mbid'));
        $this->assertSame([], $client->urls, 'A format refusal must not dial the transport.');
        $this->assertSame([], $this->resultMemoStore(), 'Refusals are rejected at the gate, never memoized.');
    }

    public function testResultMemoEntryExpiresAtItsTtlWindow(): void
    {
        $mbid = '54736453-1283-7eb6-02ab-1bae8501ee4c';
        $client = new class ($mbid) implements HttpClientInterface {
            /** @var list<string> */
            public array $urls = [];

            public function __construct(private readonly string $mbid)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->urls[] = $url;

                return HttpResponse::fromBody((string) json_encode(['id' => $this->mbid]));
            }
        };

        $clock = new class {
            public int $t = 100000;
        };
        $api = new MusicBrainzApi(
            $client,
            'Test/1.0 (test@example.com)',
            0,
            null,
            null,
            static fn (): int => $clock->t
        );
        $api->getArtist($mbid);
        $api->getArtist($mbid);
        $this->assertCount(1, $client->urls);

        // S-musicbrainz-19: the entry expires at the pinned RESULT_MEMO_TTL_MS
        // of 3_600_000 ms (one hour) — literal, never re-read from the class.
        $memo = MusicBrainzApi::processStateForTesting()['resultMemo'];
        $key = (string) array_key_first($memo);
        $this->assertSame(
            100000 + 3_600_000,
            $memo[$key]['expiresAtHrMs'],
            'Entries must expire exactly one pinned hour after the verdict.'
        );

        $clock->t = 100000 + 3_600_000; // the stale check is <=, the boundary itself re-pays
        $api->getArtist($mbid);
        $this->assertCount(2, $client->urls, 'Stale entries re-pay — this memo re-arms, it never pins forever.');
    }

    public function testResultMemoAggregateBytesStayUnderCeiling(): void
    {
        // Acceptance law (b): bounds mirror the ETag 256 KiB / 4 MiB style.
        // ~100 KiB payloads fit the per-entry ceiling, so the AGGREGATE cap
        // must be what evicts — with the tracked sum exact.
        $client = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $mbid = substr($url, strrpos($url, '/') + 1);

                return HttpResponse::fromBody((string) json_encode([
                    'id' => $mbid,
                    'name' => str_repeat('z', 100 * 1024),
                ]));
            }
        };

        $api = new MusicBrainzApi($client, 'Test/1.0 (test@example.com)', 0);
        for ($i = 0; $i < 60; $i++) {
            $api->getArtist(sprintf('11111111-2222-3333-4444-%012d', $i));
        }

        $state = MusicBrainzApi::processStateForTesting();
        $memo = $state['resultMemo'];
        $tracked = $state['resultMemoBytes'];

        $this->assertGreaterThan(0, count($memo), 'The memo must retain real working set, not evict everything.');
        $this->assertLessThan(60, count($memo), 'Distinct lookups beyond the bounds must FIFO/cap-evict.');
        $this->assertLessThanOrEqual(4 * 1024 * 1024, $tracked, 'The aggregate byte ceiling binds.');
        $sum = 0;
        foreach ($memo as $entry) {
            $sum += $entry['bytes'];
        }
        $this->assertSame($sum, $tracked, 'Tracked sum must stay exact against the entries held (MBS-6 discipline).');
    }

    public function testResultMemoCountCeilingEvictsOldestFirst(): void
    {
        // Acceptance law (b), count arm: trivially small entries can never
        // reach the 4 MiB aggregate ceiling, so the RESULT_MEMO_SIZE (256)
        // count bound alone must bind — and eviction must be FIFO: oldest
        // key first, newest retained.
        $client = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $mbid = substr($url, strrpos($url, '/') + 1);

                return HttpResponse::fromBody((string) json_encode([
                    'id' => $mbid,
                    'title' => 'tiny',
                ]));
            }
        };

        $api = new MusicBrainzApi($client, 'Test/1.0 (test@example.com)', 0);
        $ids = [];
        for ($i = 0; $i < 300; $i++) {
            $ids[] = sprintf('33333333-4444-5555-6666-%012d', $i);
        }
        foreach ($ids as $mbid) {
            $api->getRelease($mbid);
        }

        $memo = MusicBrainzApi::processStateForTesting()['resultMemo'];

        $this->assertCount(
            256,
            $memo,
            'Retained window must sit at the RESULT_MEMO_SIZE (256) count ceiling.'
        );
        $this->assertArrayNotHasKey('release|' . $ids[0] . '|', $memo, 'FIFO eviction: the oldest entry must be gone.');
        $this->assertArrayHasKey('release|' . $ids[299] . '|', $memo, 'The newest verdict must still be retained.');
    }

    public function testCoverArtListingMemoServesRepeatReleasesWithoutTransport(): void
    {
        $mbid = '094ec1a7-6fea-aae2-2781-9f166f0b2e95';
        $client = new class implements HttpClientInterface {
            /** @var list<string> */
            public array $urls = [];

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->urls[] = $url;

                return HttpResponse::fromBody((string) json_encode([
                    'images' => [['front' => true, 'image' => 'https://covers.coverartarchive.org/i/memo']],
                ]));
            }
        };

        $api = new MusicBrainzApi($client, 'Test/1.0 (test@example.com)', 0);
        $first = $api->getCoverArt($mbid);
        $second = $api->getCoverArt($mbid);

        $this->assertNotNull($first);
        $this->assertSame($first, $second);
        $this->assertCount(1, $client->urls, 'A non-empty listing is a successful verdict — the repeat is free.');
    }

    public function testEmptyCoverArtListingIsNotFossilized(): void
    {
        // images:[] collapses to an empty list — indistinguishable from "no
        // art" at this boundary, so it is NOT a retained verdict: genuine
        // absence stays owned by the TTL-bounded negative memo at the
        // request layer, and a later upload heals on the next lookup.
        $mbid = '094ec1a7-6fea-aae2-2781-9f166f0b2e95';
        $client = new class implements HttpClientInterface {
            /** @var list<string> */
            public array $urls = [];

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->urls[] = $url;

                return HttpResponse::fromBody((string) json_encode(['images' => []]));
            }
        };

        $api = new MusicBrainzApi($client, 'Test/1.0 (test@example.com)', 0);
        $api->getCoverArt($mbid);
        $api->getCoverArt($mbid);

        $this->assertCount(2, $client->urls, 'An empty listing re-pays — only non-empty verdicts are retained.');
        $this->assertSame([], $this->resultMemoStore());
    }

    /**
     * phlix-musicbrainz-005 [S-musicbrainz-10b]: per-entry ceiling mirror of
     * the ETag law (M-MUSICBRAINZ-34) — a verdict serializing past 256 KiB
     * reaches its caller but never takes a slot, and its refusal must not
     * evict a healthy entry on the way out. The unretained verdict re-pays.
     */
    public function testOversizedResultMemoVerdictIsServedNotRetained(): void
    {
        $small = '54736453-1283-7eb6-02ab-1bae8501ee4c';
        $big = '46e86bb0-da81-fc70-4f3a-17ae0ab7c8e2';
        $client = new class ($small, $big) implements HttpClientInterface {
            /** @var list<string> */
            public array $urls = [];

            public function __construct(private readonly string $small, private readonly string $big)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->urls[] = $url;
                if (str_contains($url, $this->big)) {
                    return HttpResponse::fromBody((string) json_encode([
                        'id' => $this->big,
                        'name' => str_repeat('x', 300 * 1024),
                    ]));
                }

                return HttpResponse::fromBody((string) json_encode([
                    'id' => $this->small,
                    'name' => 'Healthy Artist',
                ]));
            }
        };

        $api = new MusicBrainzApi($client, 'Test/1.0 (test@example.com)', 0);
        $api->getArtist($small);
        $bigVerdict = $api->getArtist($big);

        $this->assertNotNull($bigVerdict, 'An oversized verdict is SERVED to its caller.');
        $this->assertSame(
            300 * 1024,
            strlen((string) ($bigVerdict['name'] ?? '')),
            'The full value arrives, unmangled.'
        );

        $memo = $this->resultMemoStore();
        $this->assertCount(1, $memo, 'The oversized verdict is never RETAINED.');
        $this->assertArrayHasKey(
            'artist|' . $small . '|aliases+tags+genres',
            $memo,
            'The refusal must not evict the healthy entry.'
        );

        $this->assertSame(
            $memo['artist|' . $small . '|aliases+tags+genres']['bytes'],
            MusicBrainzApi::processStateForTesting()['resultMemoBytes'],
            'Tracked bytes cover only what is held.'
        );

        $api->getArtist($big);
        $this->assertCount(3, $client->urls, 'Served-not-retained: the repeat re-pays the slot.');
    }

    /**
     * phlix-musicbrainz-005 [S-musicbrainz-10b] — the acceptance leg the card
     * names: the SECOND enrichment of the same item re-pays only the unbounded
     * query leg. The entity tail the finding pointed at — release lookup →
     * cover-art listing → artist lookup — answers entirely from the bounded
     * memo with ZERO HTTP calls, and the produced data is identical.
     */
    public function testResultMemoAnswersTheEnricherTailOnRescanWithoutTransport(): void
    {
        $recording = '1a1b1c1d-2e3f-4a5b-6c7d-8e9f0a1b2c3d';
        $release = '46e86bb0-da81-fc70-4f3a-17ae0ab7c8e2';
        $artist = '54736453-1283-7eb6-02ab-1bae8501ee4c';

        // Pattern order follows the harness law (MetadataEnricherAlbumArtTest):
        // the Cover Art Archive host precedes the release path — the CAA URL
        // embeds /release/. Entity URLs stay distinct from /ws/2/recording.
        $client = new class ($recording, $release, $artist) implements HttpClientInterface {
            /** @var list<string> */
            public array $dialed = [];

            public function __construct(
                private readonly string $recording,
                private readonly string $release,
                private readonly string $artist
            ) {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->dialed[] = $url;

                if (str_contains($url, 'coverartarchive.org')) {
                    return HttpResponse::fromBody((string) json_encode([
                        'images' => [['front' => true, 'image' => 'https://covers.coverartarchive.org/i/tail']],
                    ]));
                }

                if (str_contains($url, '/ws/2/release/' . $this->release)) {
                    return HttpResponse::fromBody((string) json_encode([
                        'id' => $this->release,
                        'title' => 'Memoized Tail Album',
                        'date' => '2026-05-04',
                        'country' => 'US',
                    ]));
                }

                if (str_contains($url, '/ws/2/artist/' . $this->artist)) {
                    return HttpResponse::fromBody((string) json_encode([
                        'id' => $this->artist,
                        'name' => 'Tail Artist',
                        'sort-name' => 'Artist, Tail',
                    ]));
                }

                if (str_contains($url, '/ws/2/recording')) {
                    return HttpResponse::fromBody((string) json_encode([
                        'recordings' => [[
                            'id' => $this->recording,
                            'title' => 'Rescan Tail Track',
                            'length' => 210000,
                            'score' => 100,
                            'artist-credit' => [[
                                'name' => 'Tail Artist',
                                'joinphrase' => '',
                                'artist' => ['id' => $this->artist, 'name' => 'Tail Artist'],
                            ]],
                            'releases' => [['id' => $this->release]],
                        ]],
                    ]));
                }

                return HttpResponse::failure();
            }
        };

        $api = new MusicBrainzApi($client, 'Test/1.0 (test@example.com)', 0);
        $enricher = new MetadataEnricher($api, new MusicBrainzSettings());

        $first = $enricher->enrich('Rescan Tail Track', 'Tail Artist');
        $this->assertTrue($first->hasAlbumArt, 'The art leg ran the CAA listing on the first pass.');
        $this->assertNotSame([], $first->albumData, 'The release leg landed on the first pass.');
        $this->assertNotSame([], $first->artistData, 'The artist leg landed on the first pass.');
        $this->assertCount(
            4,
            $client->dialed,
            'The first pass pays the full tail: query, release, cover-art listing, artist.'
        );

        $second = $enricher->enrich('Rescan Tail Track', 'Tail Artist');
        $rescanDials = array_slice($client->dialed, 4);

        $this->assertSame(
            $first->toArray(),
            $second->toArray(),
            'A rescan must produce byte-identical enrichment — the memo answers, it does not degrade.'
        );
        $this->assertSame(
            ['https://musicbrainz.org/ws/2/recording'],
            $rescanDials,
            'The rescan re-pays ONLY the unbounded query leg; release, cover-art and artist cost zero HTTP.'
        );
    }

    /**
     * Read the result-memo store through the @internal test seam (shape asserted live).
     *
     * @return array<string, array{value: array<array-key, mixed>, bytes: int, expiresAtHrMs: int}>
     */
    private function resultMemoStore(): array
    {
        /** @var array<string, array{value: array<array-key, mixed>, bytes: int, expiresAtHrMs: int}> $memo */
        $memo = MusicBrainzApi::processStateForTesting()['resultMemo'];

        return $memo;
    }

    public function testGetArtistReturnsDataOnSuccess(): void
    {
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                if (str_contains($url, '/artist/54736453-1283-7eb6-02ab-1bae8501ee4c')) {
                    return HttpResponse::fromBody(is_string(json_encode([
                        'id' => '54736453-1283-7eb6-02ab-1bae8501ee4c',
                        'name' => 'Test Artist',
                        'sort-name' => 'Artist, Test',
                    ])) ? (string)json_encode([
                        'id' => '54736453-1283-7eb6-02ab-1bae8501ee4c',
                        'name' => 'Test Artist',
                        'sort-name' => 'Artist, Test',
                    ]) : null);
                }
                return HttpResponse::failure();
            }
        };

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 0);
        $result = $api->getArtist('54736453-1283-7eb6-02ab-1bae8501ee4c');

        $this->assertNotNull($result);
        $this->assertSame('54736453-1283-7eb6-02ab-1bae8501ee4c', $result['id']);
        $this->assertSame('Test Artist', $result['name']);
    }

    /**
     * musicbrainz-038: a wrong-entity body — an ok 2xx whose top-level `id`
     * is a DIFFERENT valid MBID than the one requested (a compromised hop or
     * an upstream error answering with someone else's document) — must be
     * declined outright: null back to the caller and NOTHING taken into the
     * result memo under the requested key. The old hasEntityId law only
     * checked non-empty, so such a body memoized for the full TTL.
     */
    public function testGetArtistWrongEntityIdDeclinesMemoAndReturnsNull(): void
    {
        $requested = '54736453-1283-7eb6-02ab-1bae8501ee4c';
        $impostor = '46e86bb0-da81-fc70-4f3a-17ae0ab7c8e2';
        $client = new class ($impostor) implements HttpClientInterface {
            /** @var list<string> */
            public array $urls = [];

            public function __construct(private readonly string $impostor)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->urls[] = $url;

                return HttpResponse::fromBody((string) json_encode([
                    'id' => $this->impostor,
                    'name' => 'Impostor Artist',
                ]));
            }
        };

        $api = new MusicBrainzApi($client, 'Test/1.0 (test@example.com)', 0);
        $result = $api->getArtist($requested);

        $this->assertNull($result, 'A body whose id is not the requested MBID is declined.');
        $this->assertSame([], $this->resultMemoStore(), 'The wrong-entity verdict is never memoized.');

        $api->getArtist($requested);
        $this->assertCount(2, $client->urls, 'Declined verdicts re-pay; the memo never armed.');
    }

    public function testGetReleaseWrongEntityIdDeclinesMemoAndReturnsNull(): void
    {
        $requested = '46e86bb0-da81-fc70-4f3a-17ae0ab7c8e2';
        $impostor = '54736453-1283-7eb6-02ab-1bae8501ee4c';
        $client = new class ($impostor) implements HttpClientInterface {
            public function __construct(private readonly string $impostor)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                return HttpResponse::fromBody((string) json_encode([
                    'id' => $this->impostor,
                    'title' => 'Impostor Album',
                ]));
            }
        };

        $api = new MusicBrainzApi($client, 'Test/1.0 (test@example.com)', 0);
        $result = $api->getRelease($requested);

        $this->assertNull($result, 'A release body whose id is not the requested MBID is declined.');
        $this->assertSame([], $this->resultMemoStore(), 'The wrong-entity verdict is never memoized.');
    }

    public function testGetRecordingWrongEntityIdDeclinesMemoAndReturnsNull(): void
    {
        $requested = '1a1b1c1d-2e3f-4a5b-6c7d-8e9f0a1b2c3d';
        $impostor = '54736453-1283-7eb6-02ab-1bae8501ee4c';
        $client = new class ($impostor) implements HttpClientInterface {
            public function __construct(private readonly string $impostor)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                return HttpResponse::fromBody((string) json_encode([
                    'id' => $this->impostor,
                    'title' => 'Impostor Recording',
                ]));
            }
        };

        $api = new MusicBrainzApi($client, 'Test/1.0 (test@example.com)', 0);
        $result = $api->getRecording($requested);

        $this->assertNull($result, 'A recording body whose id is not the requested MBID is declined.');
        $this->assertSame([], $this->resultMemoStore(), 'The wrong-entity verdict is never memoized.');
    }

    /**
     * musicbrainz-038, the acceptance leg the card names: a legitimate match
     * is unaffected. MBID_PATTERN admits both spellings of the same UUID while
     * ws/2 answers in canonical lowercase, so the comparison is case-
     * insensitive — an uppercase request against the lowercase answer still
     * memoizes and serves. A missing/empty id on the entity store path is
     * declined too (the M-MUSICBRAINZ-18 non-empty law is subsumed).
     */
    public function testGetArtistIdCaseMatchIsAcceptedAndMemoized(): void
    {
        $requested = '54736453-1283-7EB6-02AB-1BAE8501EE4C';
        $canonical = '54736453-1283-7eb6-02ab-1bae8501ee4c';
        $client = new class ($canonical) implements HttpClientInterface {
            /** @var list<string> */
            public array $urls = [];

            public function __construct(private readonly string $canonical)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->urls[] = $url;

                return HttpResponse::fromBody((string) json_encode([
                    'id' => $this->canonical,
                    'name' => 'Case Match Artist',
                ]));
            }
        };

        $api = new MusicBrainzApi($client, 'Test/1.0 (test@example.com)', 0);
        $result = $api->getArtist($requested);

        $this->assertNotNull($result, 'A case-differing but identical MBID is a legitimate match.');
        $this->assertSame($canonical, $result['id']);
        $this->assertCount(1, $this->resultMemoStore(), 'The matched verdict arms the memo.');

        $api->getArtist($requested);
        $this->assertCount(1, $client->urls, 'The second lookup answers from the memo, zero HTTP.');
    }

    public function testGetArtistMissingEntityIdIsDeclined(): void
    {
        $requested = '54736453-1283-7eb6-02ab-1bae8501ee4c';
        $client = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                return HttpResponse::fromBody((string) json_encode(['name' => 'Idless Body']));
            }
        };

        $api = new MusicBrainzApi($client, 'Test/1.0 (test@example.com)', 0);
        $result = $api->getArtist($requested);

        $this->assertNull($result, 'A body with no id is declined (M-MUSICBRAINZ-18 subsumed).');
        $this->assertSame([], $this->resultMemoStore());
    }

    public function testGetCoverArtReturnsNullOnFailure(): void
    {
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                return HttpResponse::failure();
            }
        };

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 0);
        $result = $api->getCoverArt('46e86bb0-da81-fc70-4f3a-17ae0ab7c8e2');

        $this->assertNull($result);
    }

    public function testGetCoverArtParsesImages(): void
    {
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                if (str_contains($url, 'coverartarchive.org')) {
                    return HttpResponse::fromBody(is_string(json_encode([
                        'images' => [
                            ['front' => true, 'image' => 'http://example.com/front.jpg'],
                            ['front' => false, 'image' => 'http://example.com/back.jpg'],
                        ],
                    ])) ? (string)json_encode([
                        'images' => [
                            ['front' => true, 'image' => 'http://example.com/front.jpg'],
                            ['front' => false, 'image' => 'http://example.com/back.jpg'],
                        ],
                    ]) : null);
                }
                return HttpResponse::failure();
            }
        };

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 0);
        $result = $api->getCoverArt('46e86bb0-da81-fc70-4f3a-17ae0ab7c8e2');

        $this->assertNotNull($result);
        $this->assertCount(2, $result);
    }

    /**
     * M-MUSICBRAINZ-11: the ws/2 lookup include vocabulary is plural for
     * artist genres — live probe (musicbrainz.org, 2026-10-30) answers
     * `inc=...+genre` with HTTP 400 "genre is not a valid inc parameter for
     * the artist resource." and `inc=...+genres` with 200 + a genres key.
     * A wrong default made every default artist lookup silently die.
     * These pins capture the actual shipped query values.
     */
    public function testGetArtistDefaultIncIsThePluralGenresVocabulary(): void
    {
        $captured = new class implements HttpClientInterface {
            public ?string $inc = null;

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->inc = isset($query['inc']) ? (string) $query['inc'] : null;
                return HttpResponse::fromBody(is_string(json_encode(['id' => '54736453-1283-7eb6-02ab-1bae8501ee4c'])) ? (string)json_encode(['id' => '54736453-1283-7eb6-02ab-1bae8501ee4c']) : null);
            }
        };

        $api = new MusicBrainzApi($captured, 'Test/1.0 (test@example.com)', 0);
        $api->getArtist('54736453-1283-7eb6-02ab-1bae8501ee4c');

        $this->assertSame('aliases+tags+genres', $captured->inc);
    }

    /**
     * phlix-musicbrainz-014: the shipped release default used to carry the
     * recordings+artist-rels+release-rels vocabulary — nothing in the plugin
     * reads it, and `inc=recordings` embeds multi-megabyte tracklists into
     * every default lookup. The default is now the BASE ws/2 release shape
     * (media/format and every other enrichment field live there), and the
     * request ships no `inc` key at all.
     */
    public function testGetReleaseDefaultShipsNoIncludeVocabulary(): void
    {
        $captured = new class implements HttpClientInterface {
            public ?string $inc = null;

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->inc = isset($query['inc']) ? (string) $query['inc'] : null;
                return HttpResponse::fromBody(is_string(json_encode(['id' => '54736453-1283-7eb6-02ab-1bae8501ee4c'])) ? (string)json_encode(['id' => '54736453-1283-7eb6-02ab-1bae8501ee4c']) : null);
            }
        };

        $api = new MusicBrainzApi($captured, 'Test/1.0 (test@example.com)', 0);
        $api->getRelease('54736453-1283-7eb6-02ab-1bae8501ee4c');

        $this->assertNull(
            $captured->inc,
            'the default release lookup must not ship the unread inc vocabulary.'
        );
    }

    /**
     * The opt-in leg of the same law (phlix-musicbrainz-014): callers that
     * DO pass includes still get them on the wire — only the unread default
     * was dropped.
     */
    public function testGetReleaseExplicitIncStillShipsTheVocabulary(): void
    {
        $captured = new class implements HttpClientInterface {
            public ?string $inc = null;

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->inc = isset($query['inc']) ? (string) $query['inc'] : null;
                return HttpResponse::fromBody(is_string(json_encode(['id' => '54736453-1283-7eb6-02ab-1bae8501ee4c'])) ? (string)json_encode(['id' => '54736453-1283-7eb6-02ab-1bae8501ee4c']) : null);
            }
        };

        $api = new MusicBrainzApi($captured, 'Test/1.0 (test@example.com)', 0);
        $api->getRelease('54736453-1283-7eb6-02ab-1bae8501ee4c', ['recordings', 'release-rels']);

        $this->assertSame('recordings+release-rels', $captured->inc);
    }

    /**
     * musicbrainz-041: the shipped recording default used to carry the
     * artist-rels+releases vocabulary — nothing in the plugin reads it, and
     * `inc=releases` embeds the recording's full release roster. The default
     * is now the BASE ws/2 recording shape and the request ships no `inc`
     * key at all (the getRelease law of phlix-musicbrainz-014, applied to the
     * sibling leg).
     */
    public function testGetRecordingDefaultShipsNoIncludeVocabulary(): void
    {
        $captured = new class implements HttpClientInterface {
            public ?string $inc = null;

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->inc = isset($query['inc']) ? (string) $query['inc'] : null;
                return HttpResponse::fromBody(is_string(json_encode(['id' => '54736453-1283-7eb6-02ab-1bae8501ee4c'])) ? (string)json_encode(['id' => '54736453-1283-7eb6-02ab-1bae8501ee4c']) : null);
            }
        };

        $api = new MusicBrainzApi($captured, 'Test/1.0 (test@example.com)', 0);
        $api->getRecording('54736453-1283-7eb6-02ab-1bae8501ee4c');

        $this->assertNull(
            $captured->inc,
            'the default recording lookup must not ship the unread inc vocabulary.'
        );
    }

    /**
     * The opt-in leg of the same law (musicbrainz-041): a caller that DOES
     * pass includes still gets them on the wire — only the unread default
     * was dropped.
     */
    public function testGetRecordingExplicitIncStillShipsTheVocabulary(): void
    {
        $captured = new class implements HttpClientInterface {
            public ?string $inc = null;

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->inc = isset($query['inc']) ? (string) $query['inc'] : null;
                return HttpResponse::fromBody(is_string(json_encode(['id' => '54736453-1283-7eb6-02ab-1bae8501ee4c'])) ? (string)json_encode(['id' => '54736453-1283-7eb6-02ab-1bae8501ee4c']) : null);
            }
        };

        $api = new MusicBrainzApi($captured, 'Test/1.0 (test@example.com)', 0);
        $api->getRecording('54736453-1283-7eb6-02ab-1bae8501ee4c', ['artist-rels', 'releases']);

        $this->assertSame('artist-rels+releases', $captured->inc);
    }

    /**
     * musicbrainz-041, the consequence the finding names: the roster default
     * serialized past RESULT_MEMO_MAX_ENTRY_BYTES, so the memo declined
     * retention while the fetch cost stood — the repeat re-paid. The narrowed
     * default is a small enough verdict to be RETAINED, so the second lookup
     * is free: the economy is the memo working as designed, not merely a
     * smaller body.
     */
    public function testNarrowedRecordingDefaultIsRetainedByTheMemo(): void
    {
        $mbid = '54736453-1283-7eb6-02ab-1bae8501ee4c';
        $client = new class ($mbid) implements HttpClientInterface {
            /** @var list<string> */
            public array $urls = [];

            public function __construct(private readonly string $mbid)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->urls[] = $url;

                return HttpResponse::fromBody((string) json_encode([
                    'id' => $this->mbid,
                    'title' => 'Memoized Recording',
                    'length' => 200000,
                ]));
            }
        };

        $api = new MusicBrainzApi($client, 'Test/1.0 (test@example.com)', 0);
        $first = $api->getRecording($mbid);
        $second = $api->getRecording($mbid);

        $this->assertNotNull($first);
        $this->assertSame($first, $second, 'The second lookup must serve the identical verdict.');
        $this->assertCount(1, $client->urls, 'A retained base-shape verdict costs ZERO HTTP on the repeat.');
        $this->assertArrayHasKey('recording|' . $mbid . '|', $this->resultMemoStore(), 'The empty vocabulary is its own memo key.');
    }

    /**
     * musicbrainz-044: the deliberate-scope half of the search-memo law. A
     * search verdict is keyed over a corpus MusicBrainz grows hourly, so
     * retaining it would fossilize the ranking the enrichment chain picks
     * its best match from. Identical queries therefore RE-PAY the transport
     * inside the window and write nothing to the result memo — pinned in the
     * chosen direction so the asymmetry cannot drift silently.
     */
    public function testSearchLegsDeliberatelyBypassTheResultMemo(): void
    {
        $client = new class implements HttpClientInterface {
            /** @var list<string> */
            public array $urls = [];

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->urls[] = $url;

                return HttpResponse::fromBody((string) json_encode(['artists' => [['id' => '54736453-1283-7eb6-02ab-1bae8501ee4c']]]));
            }
        };

        $api = new MusicBrainzApi($client, 'Test/1.0 (test@example.com)', 0);
        $first = $api->searchArtists('Nirvana');
        $second = $api->searchArtists('Nirvana');
        $api->searchReleases('Nevermind');
        $api->searchRecordings('Lithium');

        $this->assertSame($first, $second, 'A repeat search still answers, it is merely not free.');
        $this->assertCount(4, $client->urls, 'Every repeated search leg re-pays its slot — no result memo.');
        $this->assertSame([], $this->resultMemoStore(), 'Search verdicts never enter the result memo.');
    }

    public function testRateLimitingDelaysSubsequentCalls(): void
    {
        $callTimes = [];

        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                return HttpResponse::fromBody(is_string(json_encode(['artists' => []])) ? (string)json_encode(['artists' => []]) : null);
            }
        };

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 100);

        // First call
        $api->searchArtists('test1');
        $callTimes[] = microtime(true);

        // Second call (should be delayed)
        $api->searchArtists('test2');
        $callTimes[] = microtime(true);

        $elapsed = ($callTimes[1] - $callTimes[0]) * 1000;
        $this->assertGreaterThanOrEqual(90, $elapsed);
    }

    /**
     * phlix-musicbrainz-004 (High): every request site must hand the
     * configured User-Agent to the transport. Three legs share the header
     * construction — the JSON lookup leg (private get()), the Cover Art
     * Archive listing leg (getCoverArt()) and the image-bytes leg
     * (fetchImage(), reached through getFrontCover()). A dropped header is
     * invisible to a throwing fake: the API layer collapses \Throwable into
     * null/[ ] exactly as it swallows a real transport fault, so a fake
     * that asserted or threw would BE the blind spot it guards. This pin
     * instead RECORDS every outbound header set and asserts over the
     * recording after the exchange has completed normally.
     */
    public function testEveryRequestSiteHandsTheTransportTheConfiguredUserAgent(): void
    {
        $userAgent = 'Test/1.0 (test@example.com)';
        $artistMbid = '54736453-1283-7eb6-02ab-1bae8501ee4c';
        $releaseMbid = '46e86bb0-da81-fc70-4f3a-17ae0ab7c8e2';

        $client = new UserAgentRecordingClient();
        $client->expectUserAgent = $userAgent;

        $api = new MusicBrainzApi($client, $userAgent, 0);

        $artist = $api->getArtist($artistMbid);
        $coverArt = $api->getCoverArt($releaseMbid);
        $front = $api->getFrontCover($releaseMbid);

        // The exchanges must SUCCEED while the violation is caught from the
        // recording — catching the bug without changing the observable
        // outcome is the whole point of the record-then-assert shape.
        $this->assertSame($artistMbid, $artist['id'] ?? null);
        $this->assertIsArray($coverArt);
        $this->assertCount(2, $coverArt);
        $this->assertSame(base64_encode('FAKE-IMAGE-BYTES'), $front);

        // Vacuity guard: all three site families must actually have reached
        // the transport, or "zero violations" would only prove nothing was
        // dialed.
        $this->assertContains('https://musicbrainz.org/ws/2/artist/' . $artistMbid, $client->urls());
        $this->assertContains('https://coverartarchive.org/release/' . $releaseMbid, $client->urls());
        $this->assertContains('https://coverartarchive.org/release/' . $releaseMbid . '/front-250.jpg', $client->urls());

        $this->assertSame([], $client->violations, implode('; ', $client->violations));
    }

    /**
     * M-MUSICBRAINZ-037 (public-boundary half): until this step only
     * fromArray() parsed; the constructor assigned raw, so a direct call
     * like `new MusicBrainzApi($fake, "not\theader-safe", 5)` shipped the
     * Cc string straight into the transport header map. The settings law
     * (refuse-whole-to-default) must bind at construction itself. The
     * record-then-assert shape is the phlix-musicbrainz-004 law: the
     * exchange SUCCEEDS while the violation is caught from the recording.
     */
    public function testConstructorRefusesHeaderUnsafeUserAgentToTheSettingsDefault(): void
    {
        $client = new UserAgentRecordingClient();
        $client->expectUserAgent = MusicBrainzSettings::DEFAULT_USER_AGENT;

        $api = new MusicBrainzApi(
            $client,
            "not\theader-safe",
            5,
            null,
            static function (int $ms): void {
                unset($ms);
            }
        );

        $artist = $api->getArtist('54736453-1283-7eb6-02ab-1bae8501ee4c');

        $this->assertSame('54736453-1283-7eb6-02ab-1bae8501ee4c', $artist['id'] ?? null, 'Exchange must succeed.');
        $this->assertNotSame([], $client->calls, 'Vacuity guard: the transport was actually dialed.');
        $this->assertSame(
            [],
            $client->violations,
            'The transport saw the settings-law default, never the raw Cc string: ' . implode('; ', $client->violations)
        );
    }

    /**
     * M-MUSICBRAINZ-037: a sub-floor pacing value handed to the public
     * constructor must arrive at the transport spacing the ToS law
     * mandates, not 5 ms. The sleeper seam observes the reserved wait
     * without burning wall-clock (MBS-1 first dispatch never waits).
     */
    public function testConstructorClampsSubFloorDelayUpToTheOneSecondFloor(): void
    {
        $waits = [];
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                return HttpResponse::fromBody((string) json_encode(['artists' => []]));
            }
        };

        $api = new MusicBrainzApi(
            $httpClient,
            'Test/1.0 (test@example.com)',
            5,
            null,
            static function (int $ms) use (&$waits): void {
                $waits[] = $ms;
            }
        );

        $api->searchArtists('one');
        $api->searchArtists('two');

        $this->assertCount(1, $waits, 'First dispatch dispatches immediately.');
        $this->assertEqualsWithDelta(MusicBrainzSettings::MIN_RATE_LIMIT_DELAY_MS, $waits[0], 50);
    }

    /**
     * M-MUSICBRAINZ-037 (with -39): the ceiling binds the constructor too —
     * a mistyped 100000 can no longer park one client's pacing for two
     * minutes; it clamps to MAX_RATE_LIMIT_DELAY_MS. The seam records the
     * reservation, so the sixty seconds never actually sleep.
     */
    public function testConstructorClampsOverCeilingDelayDownToTheSixtySecondCeiling(): void
    {
        $waits = [];
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                return HttpResponse::fromBody((string) json_encode(['artists' => []]));
            }
        };

        $api = new MusicBrainzApi(
            $httpClient,
            'Test/1.0 (test@example.com)',
            100000,
            null,
            static function (int $ms) use (&$waits): void {
                $waits[] = $ms;
            }
        );

        $api->searchArtists('one');
        $api->searchArtists('two');

        $this->assertCount(1, $waits);
        $this->assertEqualsWithDelta(MusicBrainzSettings::MAX_RATE_LIMIT_DELAY_MS, $waits[0], 50);
    }

    /**
     * M-MUSICBRAINZ-037 law kept honest in the other direction: 0 and
     * negative stay the caller's EXPLICIT pacing-disable (omdb PG-198
     * idiom) — the whole estate test suite (and embedders) pace through
     * that seam, so the constructor law must bound positive values and
     * never manufacture a delay from an intentional zero. Admins cannot
     * reach it: fromArray maps 0/junk to the documented 1100 (pinned in
     * MusicBrainzSettingsTest).
     */
    public function testConstructorKeepsNonPositiveDelayAsTheExplicitPacingDisable(): void
    {
        $waits = [];
        $httpClient = new class implements HttpClientInterface {
            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                return HttpResponse::fromBody((string) json_encode(['artists' => []]));
            }
        };
        $sleeper = static function (int $ms) use (&$waits): void {
            $waits[] = $ms;
        };

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', 0, null, $sleeper);
        $api->searchArtists('one');
        $api->searchArtists('two');
        $api->searchArtists('three');
        $this->assertSame([], $waits, 'Delay 0 must never reserve a pacing slot.');

        MusicBrainzApi::clearProcessState();

        $api = new MusicBrainzApi($httpClient, 'Test/1.0 (test@example.com)', -5, null, $sleeper);
        $api->searchArtists('one');
        $api->searchArtists('two');
        $this->assertSame([], $waits, 'A negative is an explicit disable too, not a wrap-around into a huge interval.');
    }

    /**
     * PSR-3 sink capturing every record verbatim (level, message, context).
     */
    private function refusalRecordingLogger(): LoggerInterface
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
     * [S-musicbrainz-04] / phlix-musicbrainz-003 refusal leg: with the
     * PRODUCTION sleeper outside a coroutine, a park beyond slot-normal
     * pacing (here: an open backoff/Retry-After window under a pacing-
     * disabled delay 0) must be REFUSED, never raw-uslept — the old code
     * froze the caller for ~500ms before dialing. [S-mb-011 /
     * phlix-musicbrainz-014] the refusal is a RETRYABLE decline, not a
     * failed exchange: it surfaces as the typed MusicBrainzParkRefusal
     * instead of collapsing into the empty result (M-MUSICBRAINZ-04 covers
     * every OTHER failure shape), never reaches the transport, and consumes
     * no pacing reservation; once the window clears the next exchange runs.
     * The window is opened through the production 429 path and the clock
     * seam ages it out — no wall-clock dependence, no reflection.
     */
    public function testMultiSecondBackoffParkIsRefusedNotSleptOutsideCoroutine(): void
    {
        $client = new class implements HttpClientInterface {
            public int $dialed = 0;

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->dialed++;

                return $this->dialed === 1
                    ? new HttpResponse(429, null, ['retry-after' => '1'])
                    : HttpResponse::fromBody((string) json_encode(['artists' => []]));
            }
        };

        $logger = $this->refusalRecordingLogger();
        // No sleeper seam => production blocking sleeper; delay 0 keeps any
        // wait beyond slot-normal attributable to the backoff window alone.
        $clock = new class {
            public int $t = 100000;
        };
        $api = new MusicBrainzApi(
            $client,
            'Test/1.0 (test@example.com)',
            0,
            $logger,
            null,
            static fn (): int => $clock->t
        );

        // Open a 1000ms Retry-After window through the production path.
        $api->searchArtists('x');
        $this->assertSame(1, $client->dialed, 'The opening exchange dials normally.');
        $state = MusicBrainzApi::processStateForTesting();
        $this->assertSame(100000 + 1000, $state['backoffUntilHrMs'], 'Retry-After 1s opened the window on the seam clock.');
        $this->assertSame(100000, $state['nextSlotHrMsByHost']['musicbrainz.org'], 'Delay 0 leaves the reservation at the dial slot.');

        $start = hrtime(true);
        try {
            $api->searchArtists('x');
            $this->fail('A refused park must surface the typed retryable-decline exception.');
        } catch (MusicBrainzParkRefusal $refusal) {
            $elapsedMs = (hrtime(true) - $start) / 1000000;
            $this->assertStringContainsString('refused outside coroutine context', $refusal->getMessage());
            $this->assertStringContainsString('retry later', $refusal->getMessage());
        }

        $this->assertSame(1, $client->dialed, 'The refusal must fire before the transport.');
        $this->assertLessThan(
            100,
            $elapsedMs,
            'The 1000ms window must NOT have been slept (the phlix-musicbrainz-003 freeze).'
        );
        $this->assertSame(
            100000,
            MusicBrainzApi::processStateForTesting()['nextSlotHrMsByHost']['musicbrainz.org'],
            'A refused exchange must not consume a pacing reservation — it defers.'
        );

        // phlix-musicbrainz-014: the refusal is NOT the collapse law's
        // silent [] anymore — the typed throw carries it to the drain, so
        // the get() funnel logs nothing for it (the drain speaks once).
        $refusalWarnings = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => $r['level'] === 'warning'
                && str_contains((string) ($r['context']['error'] ?? ''), 'refused')
        ));
        $this->assertCount(
            0,
            $refusalWarnings,
            'The refusal surfaces as the typed exception, never as a swallowed collapse warning.'
        );

        // Deferral, not death: once the seam clock passes the window the next
        // exchange runs and the reservation advances for the request that ran.
        $clock->t = 100000 + 1001;
        $api->searchArtists('y');
        $this->assertSame(2, $client->dialed);
        $this->assertNotSame(
            100000,
            MusicBrainzApi::processStateForTesting()['nextSlotHrMsByHost']['musicbrainz.org'],
            'The exchange that actually ran advanced the reservation.'
        );
    }

    /**
     * [S-musicbrainz-04] exemption leg: the refuse guard is keyed on the
     * production blocking sleeper, not on the raw wait length. A test-owned
     * seam still RECEIVES the multi-second park outside a coroutine (the
     * seam harms no wall clock) — exactly what keeps the M-MUSICBRAINZ-08
     * StatusFlow observation pins alive on the serial bench. If the guard
     * ever binds on seams too, this pin reddens. The park is pinned EXACT
     * through the clock seam: a 1000ms Retry-After window pays 1000ms.
     */
    public function testSeamOwnedSleeperStillReceivesBackoffParksOutsideCoroutine(): void
    {
        $waits = [];
        $client = new class implements HttpClientInterface {
            public int $dialed = 0;

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->dialed++;

                return $this->dialed === 1
                    ? new HttpResponse(429, null, ['retry-after' => '1'])
                    : HttpResponse::fromBody((string) json_encode(['artists' => []]));
            }
        };
        $sleeper = static function (int $ms) use (&$waits): void {
            $waits[] = $ms;
        };

        $clock = new class {
            public int $t = 100000;
        };
        $api = new MusicBrainzApi(
            $client,
            'Test/1.0 (test@example.com)',
            0,
            null,
            $sleeper,
            static fn (): int => $clock->t
        );

        // Call 1 opens the window; call 2 pays it through the seam, then dials.
        $api->searchArtists('x');
        $api->searchArtists('x');

        $this->assertCount(1, $waits);
        $this->assertSame(1000, $waits[0], 'The seam observes the full window park, exactly.');
        $this->assertSame(2, $client->dialed, 'Seam-owned parks are honored, never refused.');
    }

    /**
     * [phlix-musicbrainz-005 observability half of S-mb-001] The backoff
     * LEVEL and WINDOW are readable on the process-state snapshot across the
     * whole escalation lifecycle — open, climb, cap, reset — so an operator
     * can tell "enrichment parked in a 429 backoff" from "enrichment stalled
     * on a frozen worker" (the posture phlix-server
     * docs/dev/BLOCKING_IO_EXCEPTIONS.md Exception 21 registers). Every
     * number is the production path's own: level = consecutive 429s capped at
     * MAX_BACKOFF_LEVEL, window = min(MAX_BACKOFF_MS, max(delay × 2^level,
     * Retry-After)) stamped on the seam clock, cleared only by a 200 WITH a
     * body. The 60 s cap row is the one Exception 21's cost arithmetic cites.
     */
    public function testBackoffLevelAndWindowAreVisibleOnTheProcessStateSnapshot(): void
    {
        $waits = [];
        $script = [
            new HttpResponse(429, null, ['retry-after' => '2']),
            new HttpResponse(429, null, ['retry-after' => '2']),
            HttpResponse::fromBody((string) json_encode(['artists' => []])),
            new HttpResponse(429, null, ['retry-after' => '120']),
        ];
        $client = new class ($script) implements HttpClientInterface {
            public int $dialed = 0;

            /** @param array<int, HttpResponse> $script */
            public function __construct(private array $script)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                return $this->script[$this->dialed++];
            }
        };
        $sleeper = static function (int $ms) use (&$waits): void {
            $waits[] = $ms;
        };
        $clock = new class {
            public int $t = 100000;
        };
        // Delay 1100 (the shipped default) so the escalated arm, not just
        // Retry-After, decides the window on the climb legs. Seam sleeper:
        // parks are recorded, never slept.
        $api = new MusicBrainzApi(
            $client,
            'Test/1.0 (test@example.com)',
            1100,
            null,
            $sleeper,
            static fn (): int => $clock->t
        );

        $api->searchArtists('x');
        $state = MusicBrainzApi::processStateForTesting();
        $this->assertSame(1, $state['backoffLevel'], 'One 429 escalates one level.');
        $this->assertSame(
            102200,
            $state['backoffUntilHrMs'],
            'Window = max(1100×2^1, 2000) stamped on the seam clock.'
        );

        $api->searchArtists('x');
        $state = MusicBrainzApi::processStateForTesting();
        $this->assertSame(2, $state['backoffLevel'], 'A second 429 climbs the level.');
        $this->assertSame(
            104400,
            $state['backoffUntilHrMs'],
            'The climb pays 1100×2^2, above the Retry-After hint.'
        );

        $api->searchArtists('x');
        $state = MusicBrainzApi::processStateForTesting();
        $this->assertSame(0, $state['backoffLevel'], 'A 200 WITH a body resets the climb.');
        $this->assertNull($state['backoffUntilHrMs'], 'The window closes with the reset.');

        $api->searchArtists('x');
        $state = MusicBrainzApi::processStateForTesting();
        $this->assertSame(1, $state['backoffLevel'], 'The post-reset 429 restarts at level 1.');
        $this->assertSame(
            160000,
            $state['backoffUntilHrMs'],
            'A 120 s Retry-After hint is parked at the 60 s cap, not the hint.'
        );

        $this->assertSame([2200, 4400, 5500], $waits, 'Every park rides the seam exactly.');
    }
}

/**
 * Header-capturing transport double for the User-Agent hand-off pin
 * (phlix-musicbrainz-004).
 *
 * A named fixture living in this test file on purpose: sibling steps
 * (S-musicbrainz-04/08/18) grow this same double — rate-signal routing,
 * conditional-GET legs — instead of minting near-duplicate anonymous
 * fakes per concern.
 *
 * Records every (url, headers) pair and every strict User-Agent violation
 * ((headers['User-Agent'] ?? null) !== the configured string, so both a
 * dropped key and a drifted value convict), while routing canned bodies
 * that let each leg's public result complete unchanged.
 */
final class UserAgentRecordingClient implements HttpClientInterface
{
    public string $expectUserAgent = '';

    /** @var list<array{url: string, headers: array<array-key, mixed>}> */
    public array $calls = [];

    /** @var list<string> */
    public array $violations = [];

    /** @return list<string> */
    public function urls(): array
    {
        return array_column($this->calls, 'url');
    }

    public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
    {
        $this->calls[] = ['url' => $url, 'headers' => $headers];

        if (($headers['User-Agent'] ?? null) !== $this->expectUserAgent) {
            $this->violations[] = sprintf(
                '%s dialed with User-Agent %s instead of the configured string',
                $url,
                var_export($headers['User-Agent'] ?? null, true),
            );
        }

        if (str_starts_with($url, 'https://coverartarchive.org/release/') && str_ends_with($url, '.jpg')) {
            return HttpResponse::fromBody('FAKE-IMAGE-BYTES');
        }

        if (str_starts_with($url, 'https://coverartarchive.org/release/')) {
            return HttpResponse::fromBody((string) json_encode([
                'images' => [
                    ['front' => true, 'image' => $url . '/front-250.jpg'],
                    ['front' => false, 'image' => $url . '/back-250.jpg'],
                ],
            ]));
        }

        if (str_starts_with($url, 'https://musicbrainz.org/ws/2/artist/')) {
            return HttpResponse::fromBody((string) json_encode([
                'id' => '54736453-1283-7eb6-02ab-1bae8501ee4c',
                'name' => 'Test Artist',
                'sort-name' => 'Artist, Test',
            ]));
        }

        return HttpResponse::failure();
    }
}
