<?php

declare(strict_types=1);

namespace Codance\Tests\Unit\Library;

use Codance\Library\Library;
use PHPUnit\Framework\TestCase;

final class LibraryTest extends TestCase
{
    public function testEveryDemoTrackHasArtwork() : void
    {
        $demo = Library::load(null);
        self::assertCount(24, $demo);

        foreach ($demo as $song) {
            self::assertTrue(is_file(__DIR__ . '/../../../resources/art/' . $song['cover'] . '.svg'), 'Missing cover');
        }
    }

    public function testScanningDirectoriesAndAliases() : void
    {
        $root = sys_get_temp_dir() . '/codance-' . bin2hex(random_bytes(8));
        $album = $root . '/Тріо/First Light';
        mkdir($album, 0700, true);
        $files = ['10 Song.flac', '2 Song.WAV', 'notes.txt'];

        try {
            foreach ($files as $file) {
                touch("$album/$file");
            }

            symlink("$album/missing", "$album/broken.mp3");
            $music = Library::load($root);
            self::assertSame(['2 Song', '10 Song'], array_column($music, 'title'), 'File type filtering or ordering failed');
            self::assertSame('Тріо', $music[0]['artist'], 'Wrong artist metadata');
            self::assertSame('First Light', $music[0]['album'], 'Wrong album metadata');

            foreach ($music as $track) {
                self::assertNull($track['cover']);
            }

            $flat = Library::load($album);
            self::assertTrue('Local music' === $flat[0]['artist'], 'Flat folder fallback failed');
            self::assertTrue(Library::scan($album . '/') === $flat, 'Trailing slash changed track metadata');

            $cwd = getcwd();
            self::assertTrue(chdir($root), 'Cannot enter test directory');

            try {
                self::assertTrue(Library::scan('Тріо/First Light') === $flat, 'Relative path changed track metadata');

                self::assertTrue(symlink($album, $root . '/alias'), 'Cannot create test symlink');
                self::assertTrue(Library::scan($root . '/alias') === $flat, 'Symlink changed track metadata');
            } finally {
                if (is_link($root . '/alias')) {
                    unlink($root . '/alias');
                }

                chdir($cwd);
            }
        } finally {
            unlink("$album/broken.mp3");
            foreach ($files as $file) {
                unlink("$album/$file");
            }

            rmdir($album);
            rmdir(dirname($album));
            rmdir($root);
        }
    }
}
