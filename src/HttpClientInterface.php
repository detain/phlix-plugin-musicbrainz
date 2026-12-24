<?php

/**
 * HTTP client interface for MusicBrainz API requests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugin\MusicBrainz;

/**
 * HTTP client interface for making requests to MusicBrainz.
 *
 * Abstracts the HTTP layer so the API client can be tested with mock clients.
 *
 * @package Phlix\Plugin\MusicBrainz
 */
interface HttpClientInterface
{
    /**
     * Perform an HTTP GET request.
     *
     * Implementations MUST report the exchange outcome as an {@see HttpResponse}:
     * completed requests carry their status code (even error codes), requests
     * that never completed carry a null status. Bodies are present only for
     * successful (2xx-3xx) responses.
     *
     * @param string $url Full URL to request
     * @param array<string, string> $headers Request headers
     * @param array<string, mixed> $query Query parameters (appended to URL)
     * @param array<string, mixed> $options Transport options (all optional):
     *        - `followRedirects` (bool, default true): when false, a 3xx must
     *          be surfaced as the completed exchange — status and Location
     *          header delivered to the caller, never silently fetched by the
     *          transport. Callers that re-gate redirect targets depend on
     *          this fence.
     *        - `maxResponseBytes` (int, absent/0 = unbounded): once the body
     *          would exceed this budget the exchange aborts and the response
     *          reports {@see HttpResponse::isTooLarge()} with no body.
     *        - `archiveOrgReleaseMbid` (string, absent = unbound): the
     *          release MBID every archive.org leg of this exchange is bound
     *          to. Present and well-formed, an archive.org target outside
     *          `/download/mbid-<that-mbid>/` is refused — the initial dial
     *          and each re-gated hop alike. A malformed value binds nothing
     *          (see HttpClient::OPTION_ARCHIVE_ORG_MBID).
     *
     * @return HttpResponse Status, body and response headers
     */
    public function get(
        string $url,
        array $headers = [],
        array $query = [],
        array $options = []
    ): HttpResponse;
}
