<?php

declare(strict_types=1);

namespace Codance\Tests\Integration\Library;

use Codance\Library\Scanner;
use PHPUnit\Framework\TestCase;

final class ScannerTest extends TestCase
{
    public function testUnreadableTracksDoNotHideOtherSongs() : void
    {
        $root = sys_get_temp_dir() . '/codance-' . bin2hex(random_bytes(6));
        mkdir($root, 0700);
        touch("$root/ok.wav");
        touch("$root/locked.mp3");
        chmod("$root/locked.mp3", 0000);
        try {
            if (is_readable("$root/locked.mp3")) {
                self::markTestSkipped('Process can bypass file permissions');
            }
            self::assertSame(["$root/ok.wav"], array_keys(iterator_to_array(Scanner::files($root))));
        } finally {
            unlink("$root/ok.wav");
            unlink("$root/locked.mp3");
            rmdir($root);
        }
    }

    public function testOnlyVisibleRegularMusicFilesAreDiscovered() : void
    {
        $root = sys_get_temp_dir() . '/codance-' . bin2hex(random_bytes(6));
        mkdir("$root/.hidden", 0700, true);
        $files = ['.hidden/track.wav', '.hidden.mp3', 'readme', 'track.OpUs'];
        try {
            foreach ($files as $file) {
                file_put_contents("$root/$file", 'audio');
            }
            symlink($root, "$root/loop");
            symlink("$root/track.OpUs", "$root/alias.opus");
            $found = iterator_to_array(Scanner::files($root));
            self::assertSame(["$root/track.OpUs"], array_keys($found));
            self::assertSame(5, current($found)['size']);
        } finally {
            foreach ([...$files, 'loop', 'alias.opus'] as $file) {
                unlink("$root/$file");
            }
            rmdir("$root/.hidden");
            rmdir($root);
        }
    }
}
