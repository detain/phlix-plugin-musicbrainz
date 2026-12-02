<?php

/**
 * Shared log fence for the MusicBrainz plugin.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugin\MusicBrainz;

/**
 * Single definition of the log-scrub fence (phlix-musicbrainz-031/032).
 *
 * The body used to live duplicated verbatim as a private helper on both
 * MusicBrainzApi and MusicBrainzPlugin, each declaring its own cap
 * constant. This is a security fence — log-forging defense — so a
 * scrub-regex fix made in one copy and not the other was a silent drift
 * hazard, not a cosmetic one. One definition now serves every log site in
 * the plugin.
 *
 * @package Phlix\Plugin\MusicBrainz
 */
final class Log
{
    /**
     * Shared cap (M-MUSICBRAINZ-40, codepoints) for every untrusted value
     * placed in log context — refused MBIDs, dialed image URLs, remote
     * Locations, and the exception messages behind the failed-leg lines.
     * One bound instead of hand-tuned per-site substrs that drift; the
     * echo stays diagnostic while never bloating the sink or smuggling an
     * unbounded hostile string.
     */
    public const VALUE_MAX_CHARS = 256;

    /** Static-only fence; there is nothing to instance. */
    private function __construct()
    {
    }

    /**
     * Parse an untrusted string for log context (M-MUSICBRAINZ-40): strip
     * Unicode control/format characters (C0/C1, DEL, zero-width and bidi
     * marks — the payload shapes that forge adjacent lines or spoof a sink
     * render), trim, then cap at $cap codepoints. Refused MBIDs, dialed
     * image URLs, remote Locations and exception messages (which can carry
     * upstream URL/response fragments) are attacker-influenced at the
     * boundary — the same inputs the gate and the host fence exist to
     * police — so the log may quote them only in this sanitized shape.
     * Same discipline MetadataEnricher::strValue() applies to persisted
     * values; unlike that parser this one always returns a string (an empty
     * render is a legitimate log fact, not a missing one). The cap is a
     * codepoint bound, so multi-byte payloads can no longer smuggle past a
     * byte-wise substr.
     */
    public static function logSafe(string $value, int $cap = self::VALUE_MAX_CHARS): string
    {
        $scrubbed = preg_replace('/[\p{Cc}\p{Cf}]/u', '', $value);
        if ($scrubbed === null) {
            // Invalid UTF-8 — preg refuses the /u pass. The byte-level C0/C1
            // scrub is the honest fallback; it may leave a mangled shape but
            // never a control byte, which is the property the log needs.
            $scrubbed = preg_replace('/[\x00-\x1F\x7F]/', '', $value) ?? '';
        }

        $trimmed = trim($scrubbed);
        if (preg_match('/^.{0,' . $cap . '}/u', $trimmed, $cut) === 1) {
            return $cut[0];
        }

        return substr($trimmed, 0, $cap);
    }
}
