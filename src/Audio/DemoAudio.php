<?php

declare(strict_types=1);

namespace Codance\Audio;

use Codance\Storage\Directories;
use RuntimeException;

final class DemoAudio
{
    // Synthesize an original eight-bar loop for each demo track, once per cache.
    public static function path(int $id, ?string $dir = null) : string
    {
        $dir ??= Directories::cache() . '/demo';
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Cannot create audio cache');
        }

        $file = "$dir/$id.wav";

        if (is_file($file)) {
            return $file;
        }

        $rate = 16000;
        $beat = (int) round(60 * $rate / (68 + $id % 9 * 5));
        $notes = [0, 3, 5, 7, 10, 12, 15, 17];
        $pcm = '';

        for ($bar = 0; $bar < 8; $bar++) {
            $base = 110 * 2 ** (($id % 7 + [0, -5, 3, -2][$bar % 4]) / 12);

            for ($step = 0; $step < 4; $step++) {
                $freq = $base * 2 ** (1 + $notes[($id * 3 + $bar + $step * (2 + $id % 3)) % 8] / 12);

                for ($i = 0; $i < $beat; $i++) {
                    $t = $i / $rate;
                    $phase = 2 * M_PI * $t;
                    $env = min(1, $t * 50, ($beat - $i) / 900);

                    $tone = sin($phase * $freq) + 0.24 * sin($phase * $freq * 2.003);
                    $bass = sin($phase * $base) + 0.45 * sin($phase * $base * 1.5);
                    $pcm .= pack('v', (int) ($env * (6600 * $tone * exp(-4 * $t) + 3600 * $bass * exp(-2 * $t))));
                }
            }
        }

        $header = pack(
            'a4Va4a4VvvVVvva4V',
            'RIFF',
            36 + strlen($pcm),
            'WAVE',
            'fmt ',
            16,
            1,
            1,
            $rate,
            2 * $rate,
            2,
            16,
            'data',
            strlen($pcm)
        );

        $tmp = tempnam($dir, 'clip');

        if (false === file_put_contents($tmp, $header . $pcm) || ! rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException('Cannot write demo track');
        }

        return $file;
    }
}
