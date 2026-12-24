<?php

/**
 * MusicBrainzSettings unit tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use PHPUnit\Framework\TestCase;
use Phlix\Plugin\MusicBrainz\MusicBrainzSettings;

final class MusicBrainzSettingsTest extends TestCase
{

    protected function setUp(): void
    {
        parent::setUp();

        // Drop the process-wide backoff/memo state so each test starts clean.
        \Phlix\Plugin\MusicBrainz\MusicBrainzApi::clearProcessState();
    }
    public function testDefaultValues(): void
    {
        $settings = new MusicBrainzSettings();

        $this->assertFalse($settings->enabled);
        $this->assertSame(MusicBrainzSettings::DEFAULT_USER_AGENT, $settings->userAgent);
        $this->assertSame(1100, $settings->rateLimitDelay);
        $this->assertTrue($settings->autoEnrich);
        $this->assertTrue($settings->fetchAlbumArt);
        $this->assertSame('normal', $settings->searchDepth);
    }

    public function testFromArrayWithValidData(): void
    {
        $data = [
            'enabled' => true,
            'user_agent' => 'TestAgent/1.0 (test@example.com)',
            'rate_limit_delay' => 2000,
            'auto_enrich' => false,
            'fetch_album_art' => false,
            'search_depth' => 'deep',
        ];

        $settings = MusicBrainzSettings::fromArray($data);

        $this->assertTrue($settings->enabled);
        $this->assertSame('TestAgent/1.0 (test@example.com)', $settings->userAgent);
        $this->assertSame(2000, $settings->rateLimitDelay);
        $this->assertFalse($settings->autoEnrich);
        $this->assertFalse($settings->fetchAlbumArt);
        $this->assertSame('deep', $settings->searchDepth);
    }

    /**
     * M-MUSICBRAINZ-10: the API-layer pacing delay must carry the same
     * MusicBrainz ToS floor the EnrichmentQueue enforces (MIN_INTERVAL_
     * FLOOR_SECONDS = 1.0 s). A sub-second admin value used to pass through
     * raw (rate_limit_delay: 10 -> 10 ms), letting one item's 3-5 API calls
     * burst multi-request-per-second through the client's own layer.
     */
    public function testFromArrayClampsSubSecondRateLimitDelayToTheOneSecondFloor(): void
    {
        $this->assertSame(1000, MusicBrainzSettings::fromArray(['rate_limit_delay' => 10])->rateLimitDelay);
        $this->assertSame(1000, MusicBrainzSettings::fromArray(['rate_limit_delay' => 999])->rateLimitDelay);
        $this->assertSame(1000, MusicBrainzSettings::fromArray(['rate_limit_delay' => 1])->rateLimitDelay);
    }

    public function testFromArrayKeepsDelaysAtOrAboveTheFloor(): void
    {
        $this->assertSame(1000, MusicBrainzSettings::fromArray(['rate_limit_delay' => 1000])->rateLimitDelay);
        $this->assertSame(2500, MusicBrainzSettings::fromArray(['rate_limit_delay' => 2500])->rateLimitDelay);
    }

    /**
     * M-MUSICBRAINZ-39: the floor had no ceiling — a mistyped 110000
     * (ms-vs-seconds confusion) spaces every queue item by two minutes and
     * a 999999999 value parks the pipeline for days, all silently. The
     * value feeds API pacing, queue dispatch spacing and the drain-timer
     * interval at once, so one ceiling at the parse boundary bounds all
     * three: 60000 ms, mirroring the API layer's own MAX_BACKOFF_MS idiom.
     */
    public function testFromArrayClampsRateLimitDelayToTheCeiling(): void
    {
        $this->assertSame(60000, MusicBrainzSettings::MAX_RATE_LIMIT_DELAY_MS);

        $this->assertSame(60000, MusicBrainzSettings::fromArray(['rate_limit_delay' => 60001])->rateLimitDelay);
        $this->assertSame(60000, MusicBrainzSettings::fromArray(['rate_limit_delay' => 110000])->rateLimitDelay);
        $this->assertSame(60000, MusicBrainzSettings::fromArray(['rate_limit_delay' => 999999999])->rateLimitDelay);
        $this->assertSame(60000, MusicBrainzSettings::fromArray(['rate_limit_delay' => 60000])->rateLimitDelay);

        // The in-window range stays verbatim; only the extremes clamp.
        $this->assertSame(59999, MusicBrainzSettings::fromArray(['rate_limit_delay' => 59999])->rateLimitDelay);
        $this->assertSame(2500, MusicBrainzSettings::fromArray(['rate_limit_delay' => 2500])->rateLimitDelay);
    }

    public function testFromArrayWithInvalidSearchDepth(): void
    {
        $data = [
            'search_depth' => 'invalid',
        ];

        $settings = MusicBrainzSettings::fromArray($data);

        $this->assertSame('normal', $settings->searchDepth);
    }

    public function testFromArrayWithPartialData(): void
    {
        $data = [
            'enabled' => true,
        ];

        $settings = MusicBrainzSettings::fromArray($data);

        $this->assertTrue($settings->enabled);
        $this->assertSame(1100, $settings->rateLimitDelay);
        $this->assertSame('normal', $settings->searchDepth);
    }

    public function testIsConfiguredReturnsFalseWhenDisabled(): void
    {
        $settings = new MusicBrainzSettings(enabled: false);

        $this->assertFalse($settings->isConfigured());
    }

    public function testIsConfiguredReturnsFalseWhenUserAgentLacksUrl(): void
    {
        $settings = new MusicBrainzSettings(
            enabled: true,
            userAgent: 'InvalidAgent'
        );

        $this->assertFalse($settings->isConfigured());
    }

    public function testIsConfiguredReturnsTrueWhenValid(): void
    {
        $settings = new MusicBrainzSettings(
            enabled: true,
            userAgent: 'ValidAgent/1.0 (https://example.com/contact)'
        );

        $this->assertTrue($settings->isConfigured());
    }

    /**
     * [S-mb-011 / phlix-musicbrainz-037] The UA gate is no longer the bare
     * '://' substring — that let unreachable junk ('http://x', 'https://',
     * '://', single-label hosts) pass while the estate UA law's whole point
     * is a contact MusicBrainz can actually reach. The gate now requires an
     * https:// URL with a minimal two-label host grammar.
     *
     * @return array<string, array{string, bool}>
     */
    public static function contactUrlGateProvider(): array
    {
        return [
            'cleartext junk passes old substring, must fail now' => ['Agent/1.0 (http://x)', false],
            'cleartext real host must fail (unreachable contact posture)' => ['http://example.com/contact', false],
            'scheme marker alone is junk' => ['Agent :// nothing', false],
            'https without host is junk' => ['Agent/1.0 (https://)', false],
            'single-label https host is refused by the minimal grammar' => ['https://internal', false],
            'dots but no label before them' => ['https://.example.com', false],
            'email-only UA (old law, still fails)' => ['TestAgent/1.0 (test@example.com)', false],
            'bare text' => ['InvalidAgent', false],
            'valid https contact' => ['ValidAgent/1.0 (https://example.com/contact)', true],
            'valid with port and path' => ['ValidAgent/1.0 (https://example.org:8443/who)', true],
            'valid subdomain, no path' => ['https://contact.example.co.uk', true],
            'valid embedded in free text' => ['MyFork/2.0 see https://dev.example.io for contact', true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('contactUrlGateProvider')]
    public function testUserAgentGateRequiresHttpsAndMinimalHost(string $ua, bool $expected): void
    {
        $settings = new MusicBrainzSettings(enabled: true, userAgent: $ua);

        $this->assertSame($expected, $settings->isConfigured(), "Gate verdict for UA '{$ua}'.");
    }

    public function testDefaultUserAgentPassesTheContactGate(): void
    {
        // The shipped default must never fail the gate it is documented to
        // satisfy — the manifest default carries the project https URL.
        $settings = new MusicBrainzSettings(enabled: true);

        $this->assertTrue($settings->isConfigured());
    }

    public function testToArray(): void
    {
        $settings = new MusicBrainzSettings(
            enabled: true,
            userAgent: 'Test/1.0 (test@example.com)',
            rateLimitDelay: 1500,
            autoEnrich: true,
            fetchAlbumArt: false,
            searchDepth: 'fast'
        );

        $array = $settings->toArray();

        $this->assertSame(true, $array['enabled']);
        $this->assertSame('Test/1.0 (test@example.com)', $array['user_agent']);
        $this->assertSame(1500, $array['rate_limit_delay']);
        $this->assertSame(true, $array['auto_enrich']);
        $this->assertSame(false, $array['fetch_album_art']);
        $this->assertArrayNotHasKey('fetch_acoustid', $array);
        $this->assertSame('fast', $array['search_depth']);
    }

    public function testToSpaArray(): void
    {
        $settings = new MusicBrainzSettings(
            enabled: true,
            userAgent: 'Test/1.0 (test@example.com)'
        );

        $array = $settings->toSpaArray();

        $this->assertSame(true, $array['enabled']);
        $this->assertSame('Test/1.0 (test@example.com)', $array['user_agent']);
    }

    public function testSpaProjectionIsDerivedOverTheFieldAllowlist(): void
    {
        // M-MUSICBRAINZ-36: the SPA payload is a projection, not a copy. Every SPA key
        // must exist in the persistence array with the same value, the key
        // set is exactly the reviewed field list, and — the drift alarm — a
        // future persistence key stays OUT of the SPA until it is declared
        // in the allowlist itself (mutation-proven: a canary key added to
        // toArray() must not surface here).
        $settings = new MusicBrainzSettings(
            enabled: true,
            userAgent: 'Test/1.0 (test@example.com)',
            rateLimitDelay: 1500,
            autoEnrich: false,
            fetchAlbumArt: true,
            searchDepth: 'deep'
        );

        $full = $settings->toArray();
        $spa = $settings->toSpaArray();

        $this->assertSame(
            ['enabled', 'user_agent', 'rate_limit_delay', 'auto_enrich', 'fetch_album_art', 'search_depth'],
            array_keys($spa),
            'The SPA field set is an explicit reviewed list, in order.'
        );
        foreach ($spa as $key => $value) {
            $this->assertArrayHasKey($key, $full, 'The projection can only ever carry persistence fields.');
            $this->assertSame($full[$key], $value);
        }
    }

    /**
     * Run a parse while capturing every E_USER_NOTICE it triggers.
     * Two-sided conviction for the M-MUSICBRAINZ-039 coerce table: the
     * value must arrive AND the notice must fire — and on legs that must
     * stay silent (real bools, int 0/1, absent, junk) the list must be
     * empty. PHPUnit has no handler-side assertion for notices, so the
     * test installs its own and restores unconditionally.
     *
     * @param callable():mixed $parse
     *
     * @return array{value: mixed, notices: list<string>}
     */
    private function withNoticeCapture(callable $parse): array
    {
        $notices = [];

        set_error_handler(
            static function (int $severity, string $message) use (&$notices): bool {
                if ($severity === E_USER_NOTICE) {
                    $notices[] = $message;

                    return true;
                }

                return false;
            }
        );

        try {
            $value = $parse();
        } finally {
            restore_error_handler();
        }

        return ['value' => $value, 'notices' => $notices];
    }

    public function testEnabledIsParsedStrictlyAndNeverCast(): void
    {
        // M-MUSICBRAINZ-37 + -039: a loose (bool) cast maps any non-empty
        // string — including a serialized 'false' — to true, which switches
        // the plugin ON from junk input. Parse, do not cast: real booleans
        // and the int 0/1 shapes pass verbatim, the legacy strings
        // 'true'/'false'/'1'/'0' coerce to the value they SPELL (with a
        // notice), and any other shape means the fail-closed default.
        $this->assertTrue(MusicBrainzSettings::fromArray(['enabled' => true])->enabled);
        $this->assertFalse(MusicBrainzSettings::fromArray(['enabled' => false])->enabled);
        $this->assertTrue(MusicBrainzSettings::fromArray(['enabled' => 1])->enabled, 'Host may carry int 0/1.');
        $this->assertFalse(MusicBrainzSettings::fromArray(['enabled' => 0])->enabled);

        $off = $this->withNoticeCapture(
            static fn(): bool => MusicBrainzSettings::fromArray(['enabled' => 'false'])->enabled
        );
        $this->assertFalse($off['value'], 'A serialized-form "false" string parses false and says so.');
        $this->assertCount(1, $off['notices'], 'The coercion must be logged, never silent.');

        $this->assertTrue(
            $this->withNoticeCapture(static fn(): bool => MusicBrainzSettings::fromArray(['enabled' => 'true'])->enabled)['value'],
            'A legacy "true" string parses the value it spells (M-MUSICBRAINZ-039), not the default.'
        );
        $this->assertTrue(
            $this->withNoticeCapture(static fn(): bool => MusicBrainzSettings::fromArray(['enabled' => '1'])->enabled)['value'],
            'The string "1" spells true as surely as the int 1.'
        );
        $this->assertFalse(
            $this->withNoticeCapture(static fn(): bool => MusicBrainzSettings::fromArray(['enabled' => '0'])->enabled)['value']
        );

        $this->assertFalse(MusicBrainzSettings::fromArray(['enabled' => 2])->enabled);
        $this->assertFalse(MusicBrainzSettings::fromArray(['enabled' => 1.0])->enabled);
        $this->assertFalse(MusicBrainzSettings::fromArray(['enabled' => null])->enabled);
        $this->assertFalse(MusicBrainzSettings::fromArray([])->enabled, 'Missing stays default-off.');

        $junk = $this->withNoticeCapture(
            static fn(): bool => MusicBrainzSettings::fromArray(['enabled' => 'TRUE'])->enabled
        );
        $this->assertFalse($junk['value'], 'A table miss (case-exact law) is junk: default, never cast-truthified.');
        $this->assertSame([], $junk['notices'], 'Junk announces nothing; only real coercions notify.');
    }

    public function testSubBooleansAreParsedStrictlyWithDefaults(): void
    {
        foreach (['auto_enrich' => 'autoEnrich', 'fetch_album_art' => 'fetchAlbumArt'] as $key => $prop) {
            $this->assertTrue(MusicBrainzSettings::fromArray([])->$prop, 'Missing keeps default true.');
            $this->assertFalse(MusicBrainzSettings::fromArray([$key => false])->$prop);
            $this->assertFalse(MusicBrainzSettings::fromArray([$key => 0])->$prop);
            $this->assertTrue(MusicBrainzSettings::fromArray([$key => 1])->$prop);
            $this->assertTrue(MusicBrainzSettings::fromArray([$key => null])->$prop);

            // M-MUSICBRAINZ-039, THE bug this leg pins shut: a stored
            // 'false' used to fall to the permissive TRUE default,
            // silently re-enabling the flag from its own disabled value.
            // The spelled value now wins — loudly.
            $off = $this->withNoticeCapture(
                static fn(): bool => MusicBrainzSettings::fromArray([$key => 'false'])->$prop
            );
            $this->assertFalse($off['value'], 'Legacy "false" string parses FALSE, never the permissive default.');
            $this->assertCount(1, $off['notices']);

            $offZero = $this->withNoticeCapture(
                static fn(): bool => MusicBrainzSettings::fromArray([$key => '0'])->$prop
            );
            $this->assertFalse($offZero['value'], 'Legacy "0" string parses FALSE.');
            $this->assertCount(1, $offZero['notices']);

            $on = $this->withNoticeCapture(
                static fn(): bool => MusicBrainzSettings::fromArray([$key => 'true'])->$prop
            );
            $this->assertTrue($on['value'], 'Legacy "true" string parses TRUE, the value it spells.');
            $this->assertCount(1, $on['notices']);

            $onOne = $this->withNoticeCapture(
                static fn(): bool => MusicBrainzSettings::fromArray([$key => '1'])->$prop
            );
            $this->assertTrue($onOne['value']);
            $this->assertCount(1, $onOne['notices']);

            // The permissive default survives — for the values it was
            // designed for: absent and genuinely unrecognized junk.
            $junk = $this->withNoticeCapture(
                static fn(): bool => MusicBrainzSettings::fromArray([$key => 'yes-please'])->$prop
            );
            $this->assertTrue($junk['value'], 'Unrecognized junk keeps the permissive default.');
            $this->assertSame([], $junk['notices'], 'A coercion that never happened must never log.');
        }
    }

    public function testParseUserAgentCarriesTheWholeConfigLaw(): void
    {
        // M-MUSICBRAINZ-037: the law moved from an inline fromArray ternary
        // into a named shared boundary. Behavior is identical in both
        // directions: usable verbatim, every unusable shape refused whole to
        // the canonical default (constructor leg pinned in MusicBrainzApiTest).
        $safe = 'TestAgent/1.0 (https://example.com/contact)';

        $this->assertSame($safe, MusicBrainzSettings::parseUserAgent($safe));
        $this->assertSame(
            str_repeat('a', MusicBrainzSettings::MAX_USER_AGENT_LENGTH),
            MusicBrainzSettings::parseUserAgent(str_repeat('a', MusicBrainzSettings::MAX_USER_AGENT_LENGTH)),
            'Exactly at the cap stays usable.'
        );
        $this->assertSame(
            MusicBrainzSettings::DEFAULT_USER_AGENT,
            MusicBrainzSettings::parseUserAgent(str_repeat('a', MusicBrainzSettings::MAX_USER_AGENT_LENGTH + 1))
        );
        $this->assertSame(
            MusicBrainzSettings::DEFAULT_USER_AGENT,
            MusicBrainzSettings::parseUserAgent("evil\r\nInjected-Header: 1"),
            'CR/LF never survives the boundary.'
        );
        $this->assertSame(MusicBrainzSettings::DEFAULT_USER_AGENT, MusicBrainzSettings::parseUserAgent(''));
        $this->assertSame(MusicBrainzSettings::DEFAULT_USER_AGENT, MusicBrainzSettings::parseUserAgent(null));
        $this->assertSame(MusicBrainzSettings::DEFAULT_USER_AGENT, MusicBrainzSettings::parseUserAgent(42));
    }

    public function testParseRateLimitDelayBoundsPositiveAndLetsTheCallerRuleUnusable(): void
    {
        $this->assertSame(2500, MusicBrainzSettings::parseRateLimitDelay(2500, 1100));
        $this->assertSame(1000, MusicBrainzSettings::parseRateLimitDelay(10, 1100));
        $this->assertSame(1000, MusicBrainzSettings::parseRateLimitDelay(999, 1100));
        $this->assertSame(60000, MusicBrainzSettings::parseRateLimitDelay(60001, 1100));
        $this->assertSame(60000, MusicBrainzSettings::parseRateLimitDelay(999999999, 1100));

        // Unusable shapes do NOT invent their own fate: $whenUnusable is the
        // calling boundary's decision — 1100 for persisted config (an admin
        // can never express pacing-disable), 0 for the API seam (tested in
        // MusicBrainzApiTest). Note the string '1500' is unusable too: the
        // wire law is int-typed, and coercion is not this parser's job.
        $this->assertSame(1100, MusicBrainzSettings::parseRateLimitDelay('1500', 1100));
        $this->assertSame(1100, MusicBrainzSettings::parseRateLimitDelay(0, 1100));
        $this->assertSame(1100, MusicBrainzSettings::parseRateLimitDelay(-7, 1100));
        $this->assertSame(1100, MusicBrainzSettings::parseRateLimitDelay(null, 1100));
        $this->assertSame(0, MusicBrainzSettings::parseRateLimitDelay(0, 0));
        $this->assertSame(0, MusicBrainzSettings::parseRateLimitDelay(-7, 0));
    }
}
