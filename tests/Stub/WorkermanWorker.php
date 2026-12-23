<?php

/**
 * PHPStan stub for the soft-dependency Workerman worker handle.
 *
 * src/HttpClient.php reads `Workerman\Worker::$eventLoopClass` only behind a
 * `class_exists()` guard (the venue gate of phlix-musicbrainz-001 — the class
 * ships in the phlix-server process, not in this plugin's composer graph).
 * The stub mirrors the real v5.2.4 shape — typed public static property
 * `public static ?string $eventLoopClass = null;` (workerman v5.2.4
 * Worker.php:389), value written by the runtime as a class-name string — so
 * level 9 resolves the property read without a baseline entry
 * (M-MUSICBRAINZ-21, the tests/Stub/WorkermanHttpClient.php model).
 * Analysis-only: never runtime loadable (tests/Stub is outside every autoload
 * map); the PHPUnit bench aliases its own guarded double from
 * tests/bootstrap.php.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Workerman;

class Worker
{
    public static ?string $eventLoopClass = null;
}
