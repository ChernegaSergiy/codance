<?php

declare(strict_types=1);

namespace Codance\Library;

final class Fingerprint
{
    public static function compute(string $path, array $info, bool $legacy = false) : ?string
    {
        // Hash the media range reported by getID3, excluding leading and trailing tags.
        $start = (int) ($info['avdataoffset'] ?? 0);
        $end = (int) ($info['avdataend'] ?? @filesize($path));
        if ($start < 0 || $end <= $start || ! ($stream = @fopen($path, 'rb'))) {
            return null;
        }
        try {
            if (! $legacy && 'ogg' === ($info['fileformat'] ?? null)) {
                return self::oggPackets($stream);
            }
            if (! $legacy && in_array($info['fileformat'] ?? null, ['mp4', 'quicktime'], true)) {
                return self::mediaBoxes($stream);
            }
            if (! $legacy && 'mp3' === ($info['fileformat'] ?? null)) {
                $start += self::seekHeaderSize($stream, $start);
            }
            if ($start >= $end) {
                return null;
            }
            $hash = hash_init('sha256');
            if (0 !== fseek($stream, $start) || hash_update_stream($hash, $stream, $end - $start) !== $end - $start) {
                return null;
            }

            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }

    private static function oggPackets($stream) : ?string
    {
        // Page boundaries, checksums and stream serials can change on remux.
        // Both Vorbis and Opus put comments in the second logical packet.
        $hash = hash_init('sha256');
        $packets = [];
        $found = false;
        while ('' !== ($header = fread($stream, 27))) {
            if (27 !== strlen($header) || ! str_starts_with($header, 'OggS')) {
                return null;
            }
            $serial = substr($header, 14, 4);
            $count = ord($header[26]);
            if (! $count) {
                continue;
            }
            $table = fread($stream, $count);
            if (strlen($table) !== $count) {
                return null;
            }
            $sizes = unpack('C*', $table);
            $length = array_sum($sizes);
            $data = $length ? fread($stream, $length) : '';
            if (strlen($data) !== $length) {
                return null;
            }

            if (ord($header[5]) & 2) {
                if (str_starts_with($data, 'OpusHead')) {
                    $packets[$serial] = [0, 2];
                } elseif (str_starts_with($data, "\x01vorbis")) {
                    $packets[$serial] = [0, 3];
                }
            }
            if (! isset($packets[$serial])) {
                continue;
            }
            [$packet, $headers] = $packets[$serial];
            $offset = 0;
            foreach ($sizes as $size) {
                if (1 !== $packet) {
                    hash_update($hash, substr($data, $offset, $size));
                    if ($packet >= $headers && $size) {
                        $found = true;
                    }
                }
                $offset += $size;
                if ($size < 255) {
                    ++$packet;
                }
            }
            $packets[$serial][0] = $packet;
        }

        return $found ? hash_final($hash) : null;
    }

    private static function mediaBoxes($stream) : ?string
    {
        // M4A tags can precede or follow the media, depending on the moov box.
        $length = fstat($stream)['size'];
        $hash = hash_init('sha256');
        $found = false;
        for ($offset = 0; $offset < $length; $offset += $size) {
            if (0 !== fseek($stream, $offset) || strlen($header = fread($stream, 8)) !== 8) {
                return null;
            }
            $size = unpack('N', $header)[1];
            $prefix = 8;
            if (1 === $size) {
                if (strlen($extended = fread($stream, 8)) !== 8) {
                    return null;
                }
                $size = unpack('J', $extended)[1];
                $prefix = 16;
            } elseif (0 === $size) {
                $size = $length - $offset;
            }
            if ($size < $prefix || $size > $length - $offset) {
                return null;
            }
            if ('mdat' === substr($header, 4) && $size > $prefix) {
                if (hash_update_stream($hash, $stream, $size - $prefix) !== $size - $prefix) {
                    return null;
                }
                $found = true;
            }
        }

        return $found ? hash_final($hash) : null;
    }

    private static function seekHeaderSize($stream, int $start) : int
    {
        // Remuxing can rebuild the first MP3 frame (Xing or Info seek table).
        if (0 !== fseek($stream, $start)) {
            return 0;
        }
        $bytes = fread($stream, 42);
        if (strlen($bytes) < 42 || 0xff !== ord($bytes[0])) {
            return 0;
        }
        $version = (ord($bytes[1]) >> 3) & 3;
        $mono = (ord($bytes[3]) >> 6) === 3;
        $offset = 4 + (3 === $version ? ($mono ? 17 : 32) : ($mono ? 9 : 17));
        if (! in_array(substr($bytes, $offset, 4), ['Xing', 'Info'], true)) {
            return 0;
        }

        $rates = 3 === $version
            ? [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320]
            : [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160];
        $header = ord($bytes[2]);
        $rate = $rates[$header >> 4] ?? 0;
        $sampleRate = [44100, 48000, 32000][($header >> 2) & 3] ?? 0;
        if (! $rate || ! $sampleRate || 1 === $version) {
            return 0;
        }

        $factor = 0 === $version ? 288000 : 144000;

        return intdiv($factor * $rate, $sampleRate) + (($header >> 1) & 1);
    }
}
