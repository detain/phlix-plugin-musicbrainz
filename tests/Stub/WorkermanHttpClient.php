<?php

/**
 * PHPStan stub for the soft-dependency Workerman HTTP client.
 *
 * src/HttpClient.php instantiates `Workerman\Http\Client` only when
 * `class_exists()` says the resident server runtime provides it (it ships in
 * the phlix-server process, not in this plugin's composer graph). The stub
 * mirrors the real v3.1.3 shape — non-final class, `$options` constructor
 * param, `request(): mixed` (workerman/http-client Client.php:59/:74) — so
 * level 9 resolves the instantiation and the request() call without a
 * baseline entry (M-MUSICBRAINZ-21; fidelity re-anchor S-musicbrainz-23).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Workerman\Http;

class Client
{
    /**
     * @param array<string, mixed> $options
     */
    public function __construct(array $options = [])
    {
        throw new \LogicException('PHPStan analysis stub — not for runtime use.');
    }

    /**
     * @param string               $url
     * @param array<string, mixed> $options
     *
     * @return mixed
     */
    public function request(string $url, array $options = []): mixed
    {
        throw new \LogicException('PHPStan analysis stub — not for runtime use.');
    }
}
