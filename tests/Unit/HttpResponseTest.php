<?php

/**
 * HttpResponse value object semantics (M-MUSICBRAINZ-08 transport contract).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugin\MusicBrainz;

use PHPUnit\Framework\TestCase;
use Phlix\Plugin\MusicBrainz\HttpResponse;

final class HttpResponseTest extends TestCase
{
    public function testFromBodyBridgeMapsStringToOkAndNullToFailure(): void
    {
        $ok = HttpResponse::fromBody('payload');
        $this->assertTrue($ok->ok());
        $this->assertSame(200, $ok->status);
        $this->assertSame('payload', $ok->body);

        $failed = HttpResponse::fromBody(null);
        $this->assertNull($failed->status);
        $this->assertNull($failed->body);
        $this->assertFalse($failed->ok());
    }

    public function testStatusClassification(): void
    {
        $this->assertTrue((new HttpResponse(200, 'x'))->ok());
        $this->assertFalse((new HttpResponse(304, null))->ok());
        $this->assertTrue((new HttpResponse(304, null))->notModified());
        $this->assertTrue((new HttpResponse(404, null))->notFound());
        $this->assertTrue((new HttpResponse(429, null))->isRateLimited());
        $this->assertTrue((new HttpResponse(503, null))->isRateLimited());
        $this->assertFalse((new HttpResponse(500, null))->isRateLimited());
        $this->assertFalse((HttpResponse::failure())->isRateLimited());
    }

    public function testEtagAndRetryAfterHeaders(): void
    {
        $response = new HttpResponse(200, 'x', ['etag' => 'W/"abc"', 'retry-after' => '120']);
        $this->assertSame('W/"abc"', $response->etag());
        $this->assertSame(120, $response->retryAfterSeconds());

        $httpDate = new HttpResponse(503, null, ['retry-after' => gmdate('D, d M Y H:i:s', time() + 45) . ' GMT']);
        $seconds = $httpDate->retryAfterSeconds();
        $this->assertNotNull($seconds);
        $this->assertGreaterThanOrEqual(40, $seconds);
        $this->assertLessThanOrEqual(46, $seconds);

        $this->assertNull((new HttpResponse(200, 'x'))->etag());
        $this->assertNull((new HttpResponse(429, null, ['retry-after' => 'soon maybe']))->retryAfterSeconds());
        $this->assertNull((new HttpResponse(429, null))->retryAfterSeconds());
    }

    /**
     * musicbrainz-036: the delay arm is validated with is_numeric and
     * clamped with min() BEFORE any (int) cast — a 4000-digit hint must
     * land on the parse-time ceiling, never saturate through float
     * promotion to PHP_INT_MAX. Exponent notation reaching INF and signed
     * / fractional numerics take the same bounded path.
     */
    public function testRetryAfterIsClampedAtParse(): void
    {
        $huge = new HttpResponse(429, null, ['retry-after' => str_repeat('9', 4000)]);
        $this->assertSame(HttpResponse::MAX_RETRY_AFTER_SECONDS, $huge->retryAfterSeconds());

        $exp = new HttpResponse(429, null, ['retry-after' => '1e999']);
        $this->assertSame(HttpResponse::MAX_RETRY_AFTER_SECONDS, $exp->retryAfterSeconds());

        $frac = new HttpResponse(503, null, ['retry-after' => '1.5']);
        $this->assertSame(1, $frac->retryAfterSeconds(), 'A fractional hint truncates after the clamp.');

        $neg = new HttpResponse(503, null, ['retry-after' => '-30']);
        $this->assertSame(0, $neg->retryAfterSeconds(), 'A past hint floors at zero.');

        // The HTTP-date arm (wall-clock based, per the source note) shares
        // the same parse-time ceiling: a hint a day out is garbage for
        // pacing and must not reach the caller unbounded.
        $far = new HttpResponse(503, null, ['retry-after' => gmdate('D, d M Y H:i:s', time() + 86400) . ' GMT']);
        $this->assertSame(HttpResponse::MAX_RETRY_AFTER_SECONDS, $far->retryAfterSeconds());
    }
}
