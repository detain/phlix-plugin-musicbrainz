<?php

/**
 * Cover-art image trust boundary (review M2: the plugin fetched ANY URL the
 * Cover Art Archive response body named — a hostile/compromised listing
 * could point the transport at internal hosts or other schemes).
 *
 * phlix-musicbrainz-002 widened the trust set to carry the live service:
 * archive.org is accepted ONLY on the requested release's own item path
 * /download/mbid-<release-mbid>/…, every other shape still refuses.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use PHPUnit\Framework\TestCase;
use Phlix\Plugin\MusicBrainz\HttpClientInterface;
use Phlix\Plugin\MusicBrainz\HttpResponse;
use Phlix\Plugin\MusicBrainz\MusicBrainzApi;

final class MusicBrainzApiImageTrustTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Drop the process-wide backoff/memo state so each test starts clean.
        \Phlix\Plugin\MusicBrainz\MusicBrainzApi::clearProcessState();
    }
    /**
     * @param string $imageUrl the URL the (fake) cover listing names
     * @param array<int, string> $fetched captures every fetched URL
     */
    private function apiWithPoisonedListing(string $imageUrl, array &$fetched): MusicBrainzApi
    {
        $client = new class ($imageUrl, $fetched) implements HttpClientInterface {
            /** @param array<int, string> $fetched */
            public function __construct(private string $imageUrl, private array &$fetched)
            {
            }

            public function get(string $url, array $headers = [], array $query = [], array $options = []): HttpResponse
            {
                $this->fetched[] = $url;
                if (str_contains($url, 'image.bin')) {
                    return HttpResponse::fromBody(is_string('PILFERED-SECRET') ? (string)'PILFERED-SECRET' : null);
                }

                if (str_contains($url, 'coverartarchive.org')) {
                    return HttpResponse::fromBody(is_string((string)json_encode([
                        'images' => [['front' => true, 'image' => $this->imageUrl]],
                    ])) ? (string)(string)json_encode([
                        'images' => [['front' => true, 'image' => $this->imageUrl]],
                    ]) : null);
                }

                return HttpResponse::failure();
            }
        };

        return new MusicBrainzApi($client, 'PhlixTest/1.0 (https://example.com/contact)', 0);
    }

    /**
     * A listing naming the cloud metadata endpoint must never be fetched.
     */
    public function testRefusesLinkLocalMetadataHost(): void
    {
        $fetched = [];
        $api = $this->apiWithPoisonedListing('https://169.254.169.254/latest/image.bin', $fetched);

        $this->assertNull($api->getFrontCover('f1409172-1d05-42d5-83ea-f703bb3beedb'));
        foreach ($fetched as $url) {
            $this->assertStringNotContainsString('169.254.169.254', $url);
        }
    }

    public function testRefusesPlainHttpImage(): void
    {
        $fetched = [];
        $api = $this->apiWithPoisonedListing(
            'http://covers.coverartarchive.org/release/f1409172-1d05-42d5-83ea-f703bb3beedb/image.bin',
            $fetched
        );

        $this->assertNull($api->getFrontCover('f1409172-1d05-42d5-83ea-f703bb3beedb'));
    }

    public function testRefusesForeignHttpsHost(): void
    {
        $fetched = [];
        $api = $this->apiWithPoisonedListing('https://evil.example.org/image.bin', $fetched);

        $this->assertNull($api->getFrontCover('f1409172-1d05-42d5-83ea-f703bb3beedb'));
    }

    public function testRefusesFileScheme(): void
    {
        $fetched = [];
        $api = $this->apiWithPoisonedListing('file:///etc/passwd', $fetched);

        $this->assertNull($api->getFrontCover('f1409172-1d05-42d5-83ea-f703bb3beedb'));
    }

    /**
     * Lookalike host names that merely CONTAIN the domain are rejected:
     * the boundary is exact-host or true-subdomain, not substring.
     */
    public function testRefusesSuffixLookalikeHost(): void
    {
        $fetched = [];
        $api = $this->apiWithPoisonedListing('https://coverartarchive.org.evil.example/image.bin', $fetched);

        $this->assertNull($api->getFrontCover('f1409172-1d05-42d5-83ea-f703bb3beedb'));
    }

    public function testAcceptsCanonicalApexAndSubdomainUrls(): void
    {
        $fetched = [];
        $api = $this->apiWithPoisonedListing('https://coverartarchive.org/image.bin', $fetched);
        $this->assertNotNull($api->getFrontCover('f1409172-1d05-42d5-83ea-f703bb3beedb'));

        $fetched = [];
        $api = $this->apiWithPoisonedListing('https://covers.coverartarchive.org/image.bin', $fetched);
        $this->assertSame(
            base64_encode('PILFERED-SECRET'),
            $api->getFrontCover('f1409172-1d05-42d5-83ea-f703bb3beedb'),
            'A legit on-host image must still be fetched and returned.'
        );
    }

    /**
     * The MBID the listing is requested for in every test below (the same
     * one the pre-002 suites use) and a well-formed but DIFFERENT uuid used
     * as the mismatched-item decoy.
     */
    private const REQUESTED_MBID = 'f1409172-1d05-42d5-83ea-f703bb3beedb';
    private const OTHER_MBID = '0a0b0c0d-0e0f-40a1-8b2c-3d4e5f607182';

    /**
     * phlix-musicbrainz-002 acceptance, positive leg: a listing naming the
     * release's own archive.org item path is fetched and yields bytes.
     */
    public function testAcceptsArchiveOrgItemPathOfRequestedRelease(): void
    {
        $fetched = [];
        $api = $this->apiWithPoisonedListing(
            'https://archive.org/download/mbid-' . self::REQUESTED_MBID . '/image.bin',
            $fetched
        );

        $this->assertSame(
            base64_encode('PILFERED-SECRET'),
            $api->getFrontCover(self::REQUESTED_MBID),
            'The live CAA target host must be fetched on its mbid-bound path.'
        );
        $this->assertContains(
            'https://archive.org/download/mbid-' . self::REQUESTED_MBID . '/image.bin',
            $fetched
        );
    }

    /**
     * Item bytes may be served from any archive.org data node: a true
     * subdomain on the bound path is inside the trust set.
     */
    public function testAcceptsArchiveOrgSubdomainOnBoundPath(): void
    {
        $fetched = [];
        $api = $this->apiWithPoisonedListing(
            'https://beije.us.archive.org/download/mbid-' . self::REQUESTED_MBID . '/image.bin',
            $fetched
        );

        $this->assertNotNull($api->getFrontCover(self::REQUESTED_MBID));
    }

    /**
     * Paths on archive.org outside the mbid item tree (e.g. the details
     * page namespace) are outside the trust set: the gate refuses BEFORE
     * dialing, so the URL never reaches the transport.
     */
    public function testRefusesArchiveOrgForeignPath(): void
    {
        $url = 'https://archive.org/details/some-book/image.bin';
        $fetched = [];
        $api = $this->apiWithPoisonedListing($url, $fetched);

        $this->assertNull($api->getFrontCover(self::REQUESTED_MBID));
        $this->assertNotContains($url, $fetched, 'A refused image URL must never be dialed.');
    }

    /**
     * A well-formed archive.org mbid item that belongs to ANOTHER release is
     * refused: the path is matched against the requested release MBID, not
     * merely against the /download/mbid-* shape.
     */
    public function testRefusesArchiveOrgMismatchedMbidItem(): void
    {
        $url = 'https://archive.org/download/mbid-' . self::OTHER_MBID . '/image.bin';
        $fetched = [];
        $api = $this->apiWithPoisonedListing($url, $fetched);

        $this->assertNull($api->getFrontCover(self::REQUESTED_MBID));
        $this->assertNotContains($url, $fetched);
    }

    /**
     * The bare item root without the trailing path separator is refused —
     * trust extends to files UNDER the item directory only.
     */
    public function testRefusesArchiveOrgItemRootWithoutTrailingSlash(): void
    {
        $url = 'https://archive.org/download/mbid-' . self::REQUESTED_MBID;
        $fetched = [];
        $api = $this->apiWithPoisonedListing($url, $fetched);

        $this->assertNull($api->getFrontCover(self::REQUESTED_MBID));
        $this->assertNotContains($url, $fetched);
    }

    /**
     * Lookalike hosts hanging .evil.example off the archive.org suffix stay
     * outside the trust (same law as the coverart lookalike test above).
     */
    public function testRefusesArchiveOrgLookalikeHost(): void
    {
        $url = 'https://archive.org.evil.example/download/mbid-' . self::REQUESTED_MBID . '/image.bin';
        $fetched = [];
        $api = $this->apiWithPoisonedListing($url, $fetched);

        $this->assertNull($api->getFrontCover(self::REQUESTED_MBID));
        $this->assertNotContains($url, $fetched);
    }

    /**
     * evil.com carrying the EXACT mbid-bound path is still refused — the
     * path shape only counts inside the archive.org trust leg.
     */
    public function testRefusesForeignHostEvenOnMbidBoundPath(): void
    {
        $url = 'https://evil.com/download/mbid-' . self::REQUESTED_MBID . '/image.bin';
        $fetched = [];
        $api = $this->apiWithPoisonedListing($url, $fetched);

        $this->assertNull($api->getFrontCover(self::REQUESTED_MBID));
        $this->assertNotContains($url, $fetched);
    }

    /**
     * MBIDs are hexadecimal and archive.org item slugs are case-folded, so
     * the path match is case-insensitive: an uppercase spelling of the
     * requested item is the same trusted directory.
     */
    public function testAcceptsUppercaseSpellingOfRequestedItem(): void
    {
        $fetched = [];
        $api = $this->apiWithPoisonedListing(
            'https://archive.org/download/mbid-' . strtoupper(self::REQUESTED_MBID) . '/image.bin',
            $fetched
        );

        $this->assertNotNull($api->getFrontCover(self::REQUESTED_MBID));
    }

    /**
     * S-musicbrainz-11 (phlix-musicbrainz-012/033/034), cover-art fence:
     * the API gate answers the transport's shared probe list — the very
     * same HttpClientTest::FENCE_PROBE_CASES table — identically on its
     * own side. The userinfo smuggle `x@coverartarchive.org` and the
     * backslash suffix that once passed THIS gate alone now refuse; the
     * canonical apex/subdomain spellings with the port absent or pinned
     * to 443 still pass; and the archive.org mbid-bound leg is
     * authority-pinned the same way (phlix-musicbrainz-033's port half
     * reaches it through the shared law, not a copy).
     */
    public function testCoverArtFenceMatchesSharedProbeList(): void
    {
        $gate = new \ReflectionMethod(MusicBrainzApi::class, 'isSafeCoverArtUrl');

        foreach (HttpClientTest::FENCE_PROBE_CASES as [$url, $expected]) {
            $this->assertSame(
                $expected,
                $gate->invoke(null, $url, self::REQUESTED_MBID),
                'Cover-art fence must answer ' . $url . ' as ' . var_export($expected, true) . '.'
            );
        }

        $this->assertFalse(
            $gate->invoke(
                null,
                'https://archive.org:25/download/mbid-' . self::REQUESTED_MBID . '/image.bin',
                self::REQUESTED_MBID
            ),
            'The archive.org leg is authority-pinned as well: no alternate-port dials.'
        );

        // [S-mb-021 / r1-major] The dot-segment veto lives in the shared
        // predicate, so THIS fence refuses the foldable shape for the same
        // reason the transport does: libcurl removes the segment and the
        // wire names another release's bytes.
        $this->assertFalse(
            $gate->invoke(
                null,
                'https://archive.org/download/mbid-' . self::REQUESTED_MBID . '/../mbid-deadbeef/image.bin',
                self::REQUESTED_MBID
            ),
            'A dot-segment path escapes the bound item on the wire; the cover-art gate refuses it.'
        );
        $this->assertFalse(
            $gate->invoke(
                null,
                'https://archive.org/download/mbid-' . self::REQUESTED_MBID . '/%2e%2e/mbid-deadbeef/image.bin',
                self::REQUESTED_MBID
            ),
            'A percent-encoded dot segment folds to the same escape.'
        );
    }
}
