<?php

declare(strict_types=1);

namespace VetBoard;

final class Assets
{
    /** A number that changes when a public file changes, for cache busting: /assets/css/style.css?v=<number>. */
    public static function version(string $webPath): int
    {
        $file = dirname(__DIR__, 2) . '/public/' . ltrim($webPath, '/');

        return is_file($file) ? (int) filemtime($file) : 0;
    }
}
