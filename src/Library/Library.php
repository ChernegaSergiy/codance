<?php

declare(strict_types=1);

namespace Codance\Library;

final class Library
{
    public static function load(?string $folder) : array
    {
        return null === $folder ? self::demo() : self::scan($folder);
    }

    public static function artists(array $track) : array
    {
        $credit = $track['artist'];
        $primary = $track['album_artist'] ?? null;
        // A comma alone can also be part of a band's name.
        if (null === $primary || ! str_starts_with($credit, $primary . ', ')) {
            return [$credit];
        }

        $guest = trim(substr($credit, strlen($primary) + 2));
        return '' === $guest || $guest === $primary ? [$primary] : [$primary, $guest];
    }

    public static function artistTracks(array $tracks, string $artist) : array
    {
        return array_keys(array_filter($tracks, static fn ($track) =>
            in_array($artist, self::artists($track), true)));
    }

    public static function albumCredit(array $track, int $count) : string
    {
        if (1 === $count && count(self::artists($track)) > 1) {
            return $track['artist'];
        }

        return $track['album_artist'] ?? $track['artist'];
    }

    public static function albumKey(array $track) : string
    {
        return serialize([$track['album_artist'] ?? $track['artist'], $track['album']]);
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
        $photos = [];
        $files = iterator_to_array(Scanner::files($folder));
        foreach ($files as $path => $stat) {
            $progress?->__invoke(1, 1, count($tracks), count($files));
            $track = self::describe($folder, $path);
            $track['cover'] ??= Artwork::sibling($path);
            $dir = dirname($path);
            if (! array_key_exists($dir, $photos)) {
                $photos[$dir] = Artwork::localPhoto($dir);
            }
            $track['folder_photo'] = $photos[$dir];
            $tracks[] = $track;
        }

        usort($tracks, fn ($a, $b) => strnatcasecmp($a['path'], $b['path']));

        return Artwork::withPhotos($tracks);
    }

    public static function describe(string $folder, string $path, ?string $previous = null) : array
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
        // getID3 exposes ID3v2 TPE2 as band.
        $album_artist = $tags['album_artist'] ?? $tags['albumartist'] ?? $tags['album artist'] ?? $tags['band'] ?? null;
        $artist = $tags['artist'] ?? $album_artist ?? (dirname($path) === $folder ? 'Local music' : basename(dirname($path, 2)));
        $duration = $info['playtime_seconds'] ?? null;
        $year = (int) substr($tags['year'] ?? $tags['date'] ?? '', 0, 4) ?: null;
        $track_number = max(0, (int) ($tags['track_number'] ?? $tags['tracknumber'] ?? $tags['track'] ?? 0)) ?: null;
        $disc_number = max(0, (int) ($tags['part_of_a_set'] ?? $tags['disc_number'] ?? $tags['discnumber'] ?? $tags['disc'] ?? 0)) ?: null;

        $fingerprint = Fingerprint::compute($path, $info);

        $track = compact('title', 'artist', 'album_artist', 'album', 'path', 'duration', 'year', 'track_number', 'disc_number', 'fingerprint');
        $track += Artwork::embedded($info['comments']['picture'] ?? [], self::artists($track));
        if (null !== $previous && $previous !== $fingerprint && Fingerprint::compute($path, $info, true) === $previous) {
            $track['legacy_fingerprint'] = $previous;
        }

        return $track;
    }
}
