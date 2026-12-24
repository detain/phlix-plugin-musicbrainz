<?php

/**
 * MusicBrainz settings value object.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugin\MusicBrainz;

/**
 * Settings for the MusicBrainz plugin.
 *
 * Encapsulates all configuration values with validation and defaults.
 *
 * @package Phlix\Plugin\MusicBrainz
 * @since 0.1.0
 */
final class MusicBrainzSettings
{
    /**
     * Default MusicBrainz API User-Agent — THE single source (M-MUSICBRAINZ-09/19).
     *
     * plugin.json's settings default, the MusicBrainzApi constructor default
     * and the HttpClient fallback all reference this constant, and the unit
     * suite pins manifest + code equality, so the identity can never again
     * freeze at a stale version while the manifest moves on. The version
     * segment must track plugin.json `version` (test-pinned).
     */
    public const DEFAULT_USER_AGENT =
        'PhlixMusicBrainzPlugin/0.4.0 (https://github.com/detain/phlix-plugin-musicbrainz)';

    /**
     * MusicBrainz ToS floor for the API-layer pacing delay, in milliseconds
     * (no more than one request per second). Mirrors the EnrichmentQueue's
     * MIN_INTERVAL_FLOOR_SECONDS law: one queue item performs several API
     * calls, so the pacing floor must be enforced here too, not only at
     * dispatch spacing (M-MUSICBRAINZ-10).
     */
    public const MIN_RATE_LIMIT_DELAY_MS = 1000;

    /**
     * Ceiling for the API-layer pacing delay, in milliseconds
     * (M-MUSICBRAINZ-39): the floor guards the server's courtesy budget,
     * this guards the plugin's own pipeline from self-inflicted stalls. The
     * parsed value feeds per-request pacing, queue
     * dispatch spacing and the Workerman drain-timer interval at once, so a
     * mistyped 110000 (ms-vs-seconds confusion) used to space every item by
     * two minutes — and 999999999 parked the pipeline for days — silently.
     * 60000 mirrors the API layer's own MAX_BACKOFF_MS ceiling; plugin.json
     * and the README state it, pinned against this constant itself by
     * PluginManifestReadmeMirrorTest so prose and parse cannot drift apart.
     */
    public const MAX_RATE_LIMIT_DELAY_MS = 60000;

    /**
     * Ceiling for the User-Agent length, in codepoints (MBS-19): completes
     * the parse-don't-validate boundary alongside isHeaderSafe — an absurdly
     * long value is refused whole to the safe default, never shipped as an
     * oversized header or persisted unbounded.
     */
    public const MAX_USER_AGENT_LENGTH = 512;

    /**
     * The exact field set the SPA projection exposes (M-MUSICBRAINZ-36): a
     * future persistence field stays OUT of the SPA payload until it is
     * declared here. The projection is derived over this list from
     * toArray(), never re-typed by hand — the verbatim-copy shape let the
     * two arrays drift a field apart silently.
     *
     * @var list<string>
     */
    private const SPA_FIELDS = [
        'enabled',
        'user_agent',
        'rate_limit_delay',
        'auto_enrich',
        'fetch_album_art',
        'search_depth',
    ];

    public function __construct(
        public readonly bool $enabled = false,
        public readonly string $userAgent = self::DEFAULT_USER_AGENT,
        public readonly int $rateLimitDelay = 1100,
        public readonly bool $autoEnrich = true,
        public readonly bool $fetchAlbumArt = true,
        public readonly string $searchDepth = 'normal',
    ) {
    }

    /**
     * Create settings from an array (e.g., loaded from plugin settings JSON).
     *
     * @param array<string, mixed> $data
     *
     * @return self
     */
    public static function fromArray(array $data): self
    {
        // M-MUSICBRAINZ-13/19/37: the whole UA law (header-safe, codepoint
        // cap, default-refusal) lives in parseUserAgent() now — the single
        // boundary shared by this persisted-config parse and the public
        // MusicBrainzApi constructor, so neither entry point can ship raw
        // caller bytes into the transport.
        $userAgent = self::parseUserAgent($data['user_agent'] ?? null);

        return new self(
            // M-MUSICBRAINZ-37 + -039: every boolean parses, never casts.
            // Real booleans and the int 0/1 shapes pass verbatim; legacy
            // strings 'true'/'false'/'1'/'0' coerce to the value they spell
            // (with a notice); absent or unrecognized values keep their
            // permissive default. `enabled` stays fail-closed (default
            // false), so junk can never switch the plugin on.
            enabled: self::parseStrictBool($data['enabled'] ?? null, false),
            userAgent: $userAgent,
            // M-MUSICBRAINZ-39: bounded on BOTH sides at this single parse
            // boundary through the shared helper. The floor (upward clamp)
            // shipped long ago; the ceiling is new — an admin typo can no
            // longer park enrichment forever, because the value feeding
            // pacing, dispatch spacing and the drain timer can never exceed
            // MAX_RATE_LIMIT_DELAY_MS. The config boundary substitutes the
            // documented 1100 default for unusable shapes.
            rateLimitDelay: self::parseRateLimitDelay($data['rate_limit_delay'] ?? null, 1100),
            autoEnrich: self::parseStrictBool($data['auto_enrich'] ?? null, true),
            fetchAlbumArt: self::parseStrictBool($data['fetch_album_art'] ?? null, true),
            searchDepth: is_string($data['search_depth'] ?? null)
                && in_array($data['search_depth'], ['fast', 'normal', 'deep'], true)
                ? $data['search_depth']
                : 'normal',
        );
    }

    /**
     * Parse ANY raw value into a transport-legal User-Agent
     * (M-MUSICBRAINZ-13/-19/-037) — the boundary law itself.
     *
     * The persisted-config parse (fromArray) and the public MusicBrainzApi
     * constructor share this one implementation: a direct constructor call
     * can no longer smuggle CR/LF (or any C0/C1/DEL) bytes into curl's
     * CURLOPT_USERAGENT and the workerman header map, where they are a
     * request-splitting vector, nor an unbounded string into an oversized
     * header. Unusable shapes — non-string, empty, header-unsafe, or over
     * MAX_USER_AGENT_LENGTH codepoints — are refused WHOLE to the canonical
     * default; usable values pass verbatim. The reachability gate (https://
     * plus a minimal host) stays in isConfigured() exactly as the README
     * states it.
     */
    public static function parseUserAgent(mixed $raw): string
    {
        if (!is_string($raw) || $raw === '') {
            return self::DEFAULT_USER_AGENT;
        }

        if (!self::isHeaderSafe($raw) || mb_strlen($raw, 'UTF-8') > self::MAX_USER_AGENT_LENGTH) {
            return self::DEFAULT_USER_AGENT;
        }

        return $raw;
    }

    /**
     * Parse ANY raw value into a pacing delay in ms, bounded on both sides
     * by the ToS floor and the pipeline-stall ceiling
     * (M-MUSICBRAINZ-10/-39/-037).
     *
     * Unusable shapes (non-int, zero, negative) do not invent their own
     * fate: $whenUnusable is the CALLER's boundary decision. The config
     * boundary (fromArray) substitutes the documented 1100 default — an
     * admin can never persist a pacing-disable. The public constructor
     * boundary substitutes 0, the caller's explicit pacing-disable seam
     * (the omdb PG-198 "negative = explicit disable" idiom): a programmatic
     * caller may lawfully burst against its own transport, the wire cannot
     * express that choice.
     */
    public static function parseRateLimitDelay(mixed $raw, int $whenUnusable): int
    {
        if (is_int($raw) && $raw > 0) {
            return min(self::MAX_RATE_LIMIT_DELAY_MS, max(self::MIN_RATE_LIMIT_DELAY_MS, $raw));
        }

        return $whenUnusable;
    }

    /**
     * Header-value safety: no C0/C1 control or DEL characters, and (a preg
     * failure on malformed UTF-8 counts as unsafe — we cannot inspect what we
     * cannot decode, so it must not reach a transport header).
     */
    private static function isHeaderSafe(string $value): bool
    {
        $controls = preg_match('/\p{Cc}/u', $value);

        return $controls === 0;
    }

    /**
     * Strict boolean parse for wire-shaped config (M-MUSICBRAINZ-37/-039).
     *
     * Real booleans and the int 0/1 shapes hosts may carry pass through
     * unchanged. The legacy persisted strings 'true'/'false'/'1'/'0' coerce
     * to the value they SPELL — silently absorbing them into the permissive
     * default was the bug: stores that serialized booleans to strings
     * re-enabled auto_enrich / fetch_album_art (default TRUE) from a stored
     * 'false', and refused a stored 'true' on the plugin gate. Each coercion
     * logs an E_USER_NOTICE so the legacy shape is observable instead of
     * inferred. Anything else — including case-misspellings — falls to the
     * default, exactly like absent junk; a (bool) cast happens nowhere.
     */
    private static function parseStrictBool(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === 0) {
            return false;
        }

        if ($value === 1) {
            return true;
        }

        if ($value === 'false' || $value === '0') {
            self::noticeLegacyBoolean($value, false);

            return false;
        }

        if ($value === 'true' || $value === '1') {
            self::noticeLegacyBoolean($value, true);

            return true;
        }

        return $default;
    }

    /**
     * The loud half of the legacy-string coercion (M-MUSICBRAINZ-039): the
     * coerce-table hit names itself and its verdict into the error log as an
     * E_USER_NOTICE, so operators can find every store still holding string
     * booleans — and tests can pin that the coercion never happens silently.
     */
    private static function noticeLegacyBoolean(string $spelled, bool $coerced): void
    {
        trigger_error(
            sprintf(
                'MusicBrainzSettings: legacy boolean string "%s" coerced to %s; store a real boolean.',
                $spelled,
                $coerced ? 'true' : 'false'
            ),
            E_USER_NOTICE
        );
    }

    /**
     * Whether the plugin is properly configured and enabled.
     *
     * The User-Agent gate is ENFORCED law, not advisory: enrichment is
     * refused unless the UA carries a reachable contact URL, so MusicBrainz
     * can always reach the operator. [S-mb-011 / phlix-musicbrainz-037] the
     * gate is no longer the bare '://' substring — that let 'http://x' and
     * other unreachable junk through while the estate UA law's whole purpose
     * is a contact the operator answers. The gate now requires an https://
     * URL with a minimal host grammar (dot-separated labels; see
     * {@see self::hasContactUrl()}), so cleartext, schemeless and
     * single-label junk all fail. An email-only UA — the shape MusicBrainz's
     * own older etiquette examples suggest — FAILS this gate. The decline is
     * NOT silent (phlix-musicbrainz-010/-052): both decline paths — enqueue
     * in {@see MusicBrainzPlugin::onMediaItemAdded()} and enrich in
     * {@see MusicBrainzPlugin::enrichItem()} (which also warns once on the
     * unwired-repository leg) — each log exactly one warning per latch
     * period, re-armed by configure(). That is the law README "Settings" and
     * the plugin.json manifest state as "declines to enqueue or enrich and
     * logs one warning".
     *
     * @return bool
     */
    public function isConfigured(): bool
    {
        return $this->enabled
            && $this->userAgent !== ''
            && self::hasContactUrl($this->userAgent);
    }

    /**
     * Minimal contact-URL grammar for the gate (phlix-musicbrainz-037): an
     * https:// URL whose host is at least two dot-separated labels of
     * alphanumerics/hyphens. Deliberately minimal — this is a reachability
     * floor, not a full RFC parser: parseUserAgent() already owns the
     * header-safety and length law, and the gate must refuse the junk the
     * old bare '://' substring accepted ('http://x', 'https://', '://',
     * bare text) while accepting every real project/contact URL (a path,
     * port or query after the host is fine).
     */
    private static function hasContactUrl(string $userAgent): bool
    {
        return preg_match('#https://[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)+#', $userAgent) === 1;
    }

    /**
     * Convert to array for persistence.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'user_agent' => $this->userAgent,
            'rate_limit_delay' => $this->rateLimitDelay,
            'auto_enrich' => $this->autoEnrich,
            'fetch_album_art' => $this->fetchAlbumArt,
            'search_depth' => $this->searchDepth,
        ];
    }

    /**
     * Convert to SPA-safe array (no secrets, read-only projection).
     *
     * Derived field-by-field over {@see SPA_FIELDS} from toArray()
     * (M-MUSICBRAINZ-36): the SPA can only ever expose declared fields.
     *
     * @return array<string, mixed>
     */
    public function toSpaArray(): array
    {
        $full = $this->toArray();
        $projection = [];
        foreach (self::SPA_FIELDS as $key) {
            $projection[$key] = $full[$key];
        }

        return $projection;
    }
}
