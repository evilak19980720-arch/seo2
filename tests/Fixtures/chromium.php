<?php

namespace App\Support;

/** Isolated screenshot tests replace only the external browser boundary. */
class Chromium
{
    public static string $lastError = '';

    public static \Closure $handler;

    public static function bin(): string
    {
        return '/usr/bin/chromium';
    }

    public static function run(array $args, int $timeout, callable $done): ?string
    {
        return (self::$handler)($args, $timeout, $done);
    }
}
