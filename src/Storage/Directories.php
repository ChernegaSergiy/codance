<?php

declare(strict_types=1);

namespace Codance\Storage;

use RuntimeException;

final class Directories
{
    public static function home() : string
    {
        $home = (string) getenv('HOME');
        if (! str_starts_with($home, '/')) {
            throw new RuntimeException('Cannot locate the home directory.');
        }

        return rtrim($home, '/') ?: '/';
    }

    private static function base(string $name, string $fallback) : string
    {
        $value = (string) getenv($name);

        return str_starts_with($value, '/') ? rtrim($value, '/') : self::home() . '/' . $fallback;
    }

    public static function config() : string
    {
        return self::base('XDG_CONFIG_HOME', '.config');
    }

    public static function data() : string
    {
        return self::base('XDG_DATA_HOME', '.local/share') . '/codance';
    }

    public static function cache() : string
    {
        return self::base('XDG_CACHE_HOME', '.cache') . '/codance';
    }
}
