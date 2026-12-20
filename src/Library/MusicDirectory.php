<?php

declare(strict_types=1);

namespace Codance\Library;

use Codance\Storage\Directories;

final class MusicDirectory
{
    public static function resolve() : ?string
    {
        $home = Directories::home();
        $file = Directories::config() . '/user-dirs.dirs';
        $path = getenv('XDG_MUSIC_DIR') ?: null;

        // Read XDG user directories as data, never as a shell script.
        if (null === $path && is_readable($file)) {
            foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                if (preg_match('/^\s*XDG_MUSIC_DIR\s*=\s*"(.*)"\s*$/D', $line, $match)) {
                    $path = strtr($match[1], ['\\"' => '"', '\\$' => '$', '\\\\' => '\\']);
                }
            }
        }

        $path ??= $home . '/Music';
        if (str_starts_with($path, '$HOME/')) {
            $path = $home . substr($path, 5);
        }

        if (! str_starts_with($path, '/') || ! is_dir($path)) {
            return null;
        }

        $path = realpath($path);

        return false === $path || '/' === $path || realpath($home) === $path ? null : $path;
    }
}
