<?php

/**
 * MusicBrainz rate-limit park refusal exception.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugin\MusicBrainz;

/**
 * Thrown by {@see MusicBrainzApi} when a backoff park would exceed what the
 * caller can honour — the refusal phlix-musicbrainz-003 raises instead of
 * raw-usleeping a resident worker into a multi-second freeze.
 *
 * Retryable-decline law (phlix-musicbrainz-014): a refused park is NOT a
 * failed exchange — the window "stays open, caller should retry later" says
 * so in terms. It is therefore the one rate-limit outcome the collapse law
 * (M-MUSICBRAINZ-04) must NOT swallow into the empty/null result that makes
 * a failure indistinguishable from a genuine miss. The API funnels rethrow
 * it, and {@see MusicBrainzPlugin::drainOne()} honours it with a bounded
 * head-requeue ({@see EnrichmentQueue::requeueHead()}) so the item is
 * retried when the window clears instead of being consumed by the refusal.
 *
 * @package Phlix\Plugin\MusicBrainz
 * @since 0.4.0
 */
final class MusicBrainzParkRefusal extends \RuntimeException
{
}
