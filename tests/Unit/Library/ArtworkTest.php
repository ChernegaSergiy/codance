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

    public function testPortraitsFollowArtistCreditsAcrossTracks() : void
    {
        $tracks = Artwork::withPhotos([
            ['artist' => 'A, B', 'album_artist' => 'A', 'folder_photo' => 'a.jpg', 'path' => '/a/song'],
            ['artist' => 'B', 'artist_photo' => 'b.png', 'folder_photo' => 'other.jpg', 'path' => '/b/song'],
            ['artist' => 'A'],
            ['artist' => 'C', 'folder_photo' => 'mixed.jpg', 'path' => '/mix/1'],
            ['artist' => 'D', 'folder_photo' => 'mixed.jpg', 'path' => '/mix/2']
        ]);
        self::assertSame(['a.jpg', 'b.png'], $tracks[0]['photos']);
        self::assertSame(['b.png'], $tracks[1]['photos']);
        self::assertSame(['a.jpg'], $tracks[2]['photos']);
        self::assertArrayNotHasKey('photos', $tracks[3]);
        self::assertArrayNotHasKey('photos', $tracks[4]);
    }

    public function testCoverFallbackUsesTheArtistsOwnReleases() : void
    {
        $tracks = Artwork::withPhotos([
            ['artist' => 'A, B', 'album_artist' => 'A', 'cover' => 'single.jpg'],
            ['artist' => 'A', 'cover' => 'album.jpg'],
            ['artist' => 'A', 'cover' => 'album.jpg'],
            ['artist' => 'B', 'cover' => 'b.jpg'],
            ['artist' => 'A, Guest', 'album_artist' => 'A', 'cover' => null],
            ['artist' => 'C', 'cover' => 'c.jpg', 'path' => '/c/song', 'folder_photo' => 'portrait.jpg'],
            ['artist' => 'D', 'cover' => 'd.jpg', 'artist_photo' => 'embedded.jpg']
        ]);
        self::assertSame(['album.jpg', 'b.jpg'], $tracks[0]['photos']);
        self::assertSame(['album.jpg'], $tracks[4]['photos']);
        self::assertSame(['portrait.jpg'], $tracks[5]['photos']);
        self::assertSame(['embedded.jpg'], $tracks[6]['photos']);
    }

    public function testGuestWithoutSoloReleasesUsesCollaborationArtwork() : void
    {
        $tracks = Artwork::withPhotos([
            ['artist' => 'A, Guest', 'album_artist' => 'A', 'cover' => 'duet.jpg', 'artist_photo' => 'a.jpg'],
            ['artist' => 'B, Guest', 'album_artist' => 'B', 'cover' => null]
        ]);
        self::assertSame(['a.jpg', 'duet.jpg'], $tracks[0]['photos']);
        self::assertSame([1 => 'duet.jpg'], $tracks[1]['photos']);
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
            $artist = ['picturetype' => 'Artist/performer', 'data' => $png];
            $pictures = Artwork::embedded([$artist, $artist + ['description' => 'Guest']], ['Band', 'Guest']);
            self::assertNull($pictures['cover']);
            self::assertNull($pictures['artist_photo']);
            self::assertSame($path, $pictures['guest_photo']);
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
