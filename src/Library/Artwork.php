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

    /** Keep performer pictures out of the album cover candidates. */
    public static function embedded(array $pictures, array $artists) : array
    {
        $covers = [];
        $photos = [];
        foreach ($pictures as $picture) {
            $type = $picture['picturetype'] ?? '';
            $lead = 'Lead artist/lead performer/soloist' === $type;
            if (! $lead && ! in_array($type, ['Artist/performer', 'Band/Orchestra'], true)) {
                $covers[] = $picture;
                continue;
            }

            $name = trim($picture['description'] ?? '');
            $index = array_search($name, $artists, true);
            if (false === $index) {
                if (count($artists) > 1 && ! $lead) {
                    continue;
                }
                $index = 0;
            }
            $photos[$index][] = $picture;
        }

        return [
            'cover' => self::cache($covers),
            'artist_photo' => self::cache($photos[0] ?? []),
            'guest_photo' => self::cache($photos[1] ?? [])
        ];
    }

    public static function localPhoto(string $dir) : ?string
    {
        $file = $dir . '/artist.jpg';
        if (is_link($file) || ! is_file($file) || ! is_readable($file) || filesize($file) > 16777216) {
            return null;
        }

        return self::cache([['data' => @file_get_contents($file, false, null, 0, 16777217)]]);
    }

    /** Share portraits by credit, ignoring ambiguous artist.jpg files in mixed folders. */
    public static function withPhotos(array $tracks) : array
    {
        $embedded = [];
        $folders = [];
        $releases = [];
        $collaborations = [];
        foreach ($tracks as $id => $track) {
            $artists = Library::artists($track);
            if ('Local music' !== $artists[0] && is_string($track['cover'] ?? null)) {
                $releases[$artists[0]][] = $id;
                if (isset($artists[1])) {
                    $collaborations[$artists[1]][] = $id;
                }
            }
            foreach ($artists as $i => $name) {
                if ('Local music' === $name) {
                    continue;
                }
                $embedded[$name] ??= $track[0 === $i ? 'artist_photo' : 'guest_photo'] ?? null;
            }
            if (isset($track['folder_photo'])) {
                $folders[dirname($track['path'])][$artists[0]] = $track['folder_photo'];
            }
        }

        $local = [];
        foreach ($folders as $dir => $names) {
            if (1 !== count($names)) {
                unset($folders[$dir]);
                continue;
            }
            $local += $names;
        }
        // Prefer primary credits even when guest appearances are more frequent.
        foreach ($releases + $collaborations as $name => $ids) {
            if (! isset($embedded[$name])) {
                $local[$name] ??= self::forAlbum($tracks, $ids);
            }
        }

        foreach ($tracks as $id => $track) {
            foreach (Library::artists($track) as $i => $name) {
                $photo = 'Local music' === $name
                    ? ($track['artist_photo'] ?? $folders[dirname($track['path'])][$name] ?? null)
                    : ($embedded[$name] ?? $local[$name] ?? null);
                if (null !== $photo) {
                    $tracks[$id]['photos'][$i] = $photo;
                }
            }
            unset($tracks[$id]['artist_photo'], $tracks[$id]['guest_photo'], $tracks[$id]['folder_photo']);
        }

        return $tracks;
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
