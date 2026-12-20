<?php

declare(strict_types=1);

namespace Codance\Library;

final class Library
{
    public static function load(?string $folder) : array
    {
        return null === $folder ? self::demo() : self::scan($folder);
    }

    public static function demo() : array
    {
        $albums = [
            ['Amber Coast', 'Sunroom', ['Daybreak', 'Tidal Glass', 'Last Ferry']],
            ['Orbital', 'Mono Lake', ['Arc Light', 'Relay', 'Gravity']],
            ['Soft Focus', 'Mira Lane', ['Petals', 'Rosewater', 'Afterglow']],
            ['Pine Lines', 'Northbound', ['Understory', 'Green Hours', 'Still Air']],
            ['Heatwave', 'Sunroom', ['Solstice', 'Low Sun', 'Golden Hour']],
            ['After Hours', 'Elin Park', ['Night Bus', 'Violet', 'Quiet Streets']],
            ['Blue Static', 'Mono Lake', ['Saltwater', 'Ripples', 'Deep End']],
            ['In Sequence', 'Studio Nine', ['Offset', 'Interlude', 'Fine Lines']],
        ];

        $tracks = [];

        foreach ($albums as $cover => [$album, $artist, $songs]) {
            foreach ($songs as $title) {
                $tracks[] = compact('title', 'artist', 'album', 'cover') + ['path' => null];
            }
        }

        return $tracks;
    }

    public static function scan(string $folder, ?\Closure $progress = null) : array
    {
        $folder = realpath($folder) ?: $folder;
        $tracks = [];
        $files = iterator_to_array(Scanner::files($folder));
        foreach ($files as $path => $stat) {
            $progress?->__invoke(1, 1, count($tracks), count($files));
            $track = self::describe($folder, $path);
            $track['cover'] ??= Artwork::sibling($path);
            $tracks[] = $track;
        }

        usort($tracks, fn ($a, $b) => strnatcasecmp($a['path'], $b['path']));

        return $tracks;
    }

    public static function describe(string $folder, string $path) : array
    {
        $info = [];
        if (is_readable($path) && filesize($path) > 0) {
            try {
                $reader = new \getID3();
                $reader->encoding = 'UTF-8';
                $info = $reader->analyze($path);
            } catch (\Exception) {
                // Keep malformed files browsable by filename.
            }
        }

        $tags = [];
        foreach ($info['tags'] ?? [] as $values) {
            foreach ($values as $key => $items) {
                $value = $items[0] ?? null;
                if (is_string($value) && '' !== trim($value)) {
                    $tags[$key] ??= trim($value);
                }
            }
        }

        $title = $tags['title'] ?? pathinfo($path, PATHINFO_FILENAME);
        $album = $tags['album'] ?? basename(dirname($path));
        $artist = $tags['artist'] ?? $tags['album_artist'] ?? (dirname($path) === $folder ? 'Local music' : basename(dirname($path, 2)));
        $duration = $info['playtime_seconds'] ?? null;
        $year = (int) substr($tags['year'] ?? $tags['date'] ?? '', 0, 4) ?: null;
        $track_number = (int) ($tags['track_number'] ?? $tags['track'] ?? 0) ?: null;
        $cover = Artwork::cache($info['comments']['picture'] ?? []);

        $fingerprint = self::fingerprint($path, $info);

        return compact('title', 'artist', 'album', 'cover', 'path', 'duration', 'year', 'track_number', 'fingerprint');
    }

    private static function fingerprint(string $path, array $info) : ?string
    {
        // Hash the media range reported by getID3, excluding leading and trailing tags.
        $start = (int) ($info['avdataoffset'] ?? 0);
        $end = (int) ($info['avdataend'] ?? @filesize($path));
        if ($start < 0 || $end <= $start || ! ($stream = @fopen($path, 'rb'))) {
            return null;
        }
        try {
            $hash = hash_init('sha256');
            if (0 !== fseek($stream, $start) || hash_update_stream($hash, $stream, $end - $start) !== $end - $start) {
                return null;
            }

            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }
}
