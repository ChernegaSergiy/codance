<?php

declare(strict_types=1);

namespace Codance\Tests\Unit\Library;

use Codance\Library\Artwork;
use PHPUnit\Framework\TestCase;

final class ArtworkTest extends TestCase
{
    public function testAlbumCoverIgnoresMissingArtworkAndIndividualSingles() : void
    {
        $tracks = [
            7 => ['cover' => 'single.jpg'],
            9 => ['cover' => 'album.jpg'],
            4 => ['cover' => null],
            6 => ['cover' => 'album.jpg'],
            8 => ['cover' => 0]
        ];

        self::assertSame('album.jpg', Artwork::forAlbum($tracks, [7, 9, 4, 6]));
        self::assertSame('single.jpg', Artwork::forAlbum($tracks, [9, 7]));
        self::assertSame('single.jpg', Artwork::forAlbum($tracks, [7, 9]));
        self::assertNull(Artwork::forAlbum($tracks, [4]));
        self::assertSame(0, Artwork::forAlbum($tracks, [4, 8]));
    }

    public function testEmbeddedAndFolderArtwork() : void
    {
        $old = getenv('XDG_CACHE_HOME');
        $root = sys_get_temp_dir() . '/codance-' . bin2hex(random_bytes(6));
        putenv("XDG_CACHE_HOME=$root");
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        try {
            self::assertNull(Artwork::cache([['data' => 'invalid']]));
            $path = Artwork::cache([['data' => $png]]);
            self::assertSame($png, file_get_contents($path));
            self::assertSame($path, Artwork::cache([['data' => $png]]));
            self::assertNull(Artwork::sibling("$root/song.mp3"));
            file_put_contents("$root/front.png", $png);
            self::assertSame("$root/front.png", Artwork::sibling("$root/song.mp3"));
        } finally {
            putenv(false === $old ? 'XDG_CACHE_HOME' : "XDG_CACHE_HOME=$old");
            foreach (glob("$root/codance/covers/*") as $file) {
                unlink($file);
            }
            @unlink("$root/front.png");
            @rmdir("$root/codance/covers");
            @rmdir("$root/codance");
            @rmdir($root);
        }
    }
}
