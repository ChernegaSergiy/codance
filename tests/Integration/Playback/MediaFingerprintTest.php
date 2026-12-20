<?php

declare(strict_types=1);

namespace Codance\Tests\Integration\Playback;

use Codance\Library\Fingerprint;
use Codance\Library\Index;
use Codance\Playback\Queue;
use Codance\Storage\Database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaFingerprintTest extends TestCase
{
    public static function formats() : iterable
    {
        yield 'MP3' => ['mp3', 'libmp3lame'];
        yield 'FLAC' => ['flac', 'flac'];
        yield 'M4A' => ['m4a', 'aac'];
        yield 'Ogg Vorbis' => ['ogg', 'libvorbis'];
        yield 'Opus' => ['opus', 'libopus'];
        yield 'WAV' => ['wav', 'pcm_s16le'];
    }

    #[DataProvider('formats')]
    public function testOnlyAudioChangesResetThePosition(string $extension, string $codec) : void
    {
        $root = sys_get_temp_dir() . '/codance-' . bin2hex(random_bytes(6));
        $db = Database::open($root);
        $index = new Index($db);
        $file = "$root/song.$extension";
        $copy = "$root/edited.$extension";
        try {
            $index->sources->add($root);
            $this->tone($file, $codec, 440);
            $index->refresh();
            $tracks = $index->tracks();
            self::assertCount(1, $tracks);
            $id = array_key_first($tracks);
            self::assertNotEmpty($tracks[$id]['fingerprint']);
            self::assertSame('First', $tracks[$id]['title']);
            $legacy = Fingerprint::compute($file, (new \getID3())->analyze($file), true);
            $db->prepare('UPDATE tracks SET fingerprint = ?, ctime = NULL')->execute([$legacy]);
            $original = $tracks[$id]['fingerprint'];
            $tracks[$id]['fingerprint'] = $legacy;
            $index->session()->save(new Queue([$id]), $tracks[$id], 0.375, 0.5, false, []);

            $index->refresh();
            $tracks = $index->tracks();
            self::assertSame($original, $tracks[$id]['fingerprint']);
            self::assertSame(0.375, $index->session()->restore($tracks)['seconds']);
            $index->session()->save(new Queue([$id]), $tracks[$id], 0.375, 0.5, false, []);

            $metadata = in_array($extension, ['opus', 'ogg'], true) ? '-metadata:s:a:0' : '-metadata';
            $this->ffmpeg('-i', $file, '-c:a', 'copy', $metadata, 'title=Updated title', $copy);
            rename($copy, $file);
            $index->refresh();
            $edited = $index->tracks();
            self::assertSame('Updated title', $edited[$id]['title']);
            self::assertSame($tracks[$id]['fingerprint'], $edited[$id]['fingerprint']);
            self::assertSame(0.375, $index->session()->restore($edited)['seconds']);

            $this->tone($copy, $codec, 880);
            rename($copy, $file);
            $index->refresh();
            $replacement = $index->tracks();
            self::assertNotEmpty($replacement[$id]['fingerprint']);
            self::assertNotSame($tracks[$id]['fingerprint'], $replacement[$id]['fingerprint']);
            self::assertSame(0.0, $index->session()->restore($replacement)['seconds']);
        } finally {
            unset($index, $db);
            foreach (glob("$root/*") as $path) {
                unlink($path);
            }
            rmdir($root);
        }
    }

    private function tone(string $path, string $codec, int $frequency) : void
    {
        $this->ffmpeg('-f', 'lavfi', '-i', "sine=frequency=$frequency:duration=1", '-c:a', $codec, '-metadata', 'title=First', $path);
    }

    private function ffmpeg(string ...$arguments) : void
    {
        $process = proc_open(['ffmpeg', '-nostdin', '-loglevel', 'error', ...$arguments], [2 => ['pipe', 'w']], $pipes);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $error);
    }
}
