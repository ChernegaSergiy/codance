<?php

declare(strict_types=1);

namespace Codance\Library;

use Codance\Storage\Directories;

final class Artwork
{
    /** Prefer the most common cover. Break ties by track ID, independent of display order. */
    public static function forAlbum(array $tracks, array $ids) : int|string|null
    {
        $counts = [];
        $first = [];
        foreach ($ids as $id) {
            $cover = $tracks[$id]['cover'];
            if (null === $cover) {
                continue;
            }
            $counts[$cover] = ($counts[$cover] ?? 0) + 1;
            $first[$cover] = min($first[$cover] ?? $id, $id);
        }

        if (! $counts) {
            return null;
        }

        $candidates = array_keys($counts, max($counts), true);
        $id = min(array_intersect_key($first, array_flip($candidates)));

        return $tracks[$id]['cover'];
    }

    public static function cache(array $pictures) : ?string
    {
        foreach ($pictures as $picture) {
            $data = $picture['data'] ?? null;
            if (! is_string($data) || strlen($data) > 16777216) {
                continue;
            }
            $image = @getimagesizefromstring($data);
            if (! $image || $image[0] * $image[1] > 32000000 || ! in_array($image[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
                continue;
            }

            $dir = Directories::cache() . '/covers';
            if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
                return null;
            }

            $path = $dir . '/' . hash('sha256', $data) . (IMAGETYPE_JPEG === $image[2] ? '.jpg' : '.png');
            if (is_file($path) && filesize($path) === strlen($data)) {
                return $path;
            }

            $temp = @tempnam($dir, 'cover-');
            if (false === $temp) {
                return null;
            }
            if (@file_put_contents($temp, $data) === strlen($data) && @rename($temp, $path)) {
                return $path;
            }
            @unlink($temp);
        }

        return null;
    }

    public static function sibling(string $path) : ?string
    {
        foreach (['cover.jpg', 'folder.jpg', 'front.png', 'cover.png', 'folder.png', 'front.jpg'] as $name) {
            $file = dirname($path) . '/' . $name;
            if (! is_link($file) && is_file($file) && is_readable($file) && @getimagesize($file)) {
                return $file;
            }
        }

        return null;
    }
}
