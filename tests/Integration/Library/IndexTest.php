<?php

declare(strict_types=1);

namespace Codance\Tests\Integration\Library;

use Codance\Library\Index;
use Codance\Storage\Database;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

final class IndexTest extends TestCase
{
    private string $dir;
    private PDO $db;
    private Index $index;

    protected function setUp() : void
    {
        $this->dir = sys_get_temp_dir() . '/codance-' . bin2hex(random_bytes(6));
        $this->db = Database::open($this->dir);
        $this->index = new Index($this->db);
        mkdir("$this->dir/music");
        $this->index->sources->add("$this->dir/music");
        touch("$this->dir/music/10.wav");
    }

    protected function tearDown() : void
    {
        unset($this->index, $this->db);
        foreach (glob("$this->dir/*") as $item) {
            if (is_dir($item)) {
                foreach (glob("$item/*") as $file) {
                    unlink($file);
                }
                rmdir($item);
            } else {
                unlink($item);
            }
        }
        rmdir($this->dir);
    }

    public function testArtistPhotoChangesWithoutEditingTheTrack() : void
    {
        $old = getenv('XDG_CACHE_HOME');
        putenv("XDG_CACHE_HOME=$this->dir");
        $file = "$this->dir/music/artist.jpg";
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        try {
            $this->index->refresh();
            $id = array_key_first($this->index->tracks());
            file_put_contents($file, $png);
            $this->index->refresh();
            $track = $this->index->tracks()[$id];
            self::assertSame($png, file_get_contents($track['photos'][0]));
            self::assertNull($track['cover']);
            unlink($file);
            $this->index->refresh();
            self::assertArrayNotHasKey('photos', $this->index->tracks()[$id]);

            // A real ID3v2.3 APIC frame with picture type 7 (lead artist).
            $data = "\0image/png\0\x07\0" . $png;
            $frame = 'APIC' . pack('N', strlen($data)) . "\0\0" . $data;
            $mp3 = "$this->dir/music/portrait.mp3";
            file_put_contents($mp3, "ID3\x03\0\0\0\0\0" . chr(strlen($frame)) . $frame . str_repeat("\xff\xfb\x90\x00" . str_repeat("\0", 413), 8));
            $this->index->refresh();
            $tracks = array_column($this->index->tracks(), null, 'path');
            self::assertNull($tracks[$mp3]['cover']);
            self::assertSame($track['photos'][0], $tracks[$mp3]['photos'][0]);
        } finally {
            putenv(false === $old ? 'XDG_CACHE_HOME' : "XDG_CACHE_HOME=$old");
            foreach (glob("$this->dir/codance/covers/*") as $cached) {
                unlink($cached);
            }
            @rmdir("$this->dir/codance/covers");
        }
    }

    public function testFavoritesSurviveRestartRenameAndOfflineFolders() : void
    {
        $root = "$this->dir/music";
        touch("$root/20.wav");
        $this->index->refresh();
        $ids = array_keys($this->index->tracks());
        $favorites = $this->index->favorites();
        $favorites->set($ids[1], true);
        $favorites->set($ids[0], true);

        unset($favorites, $this->index, $this->db);
        $this->db = Database::open($this->dir);
        $this->index = new Index($this->db);
        self::assertSame(array_reverse($ids), $this->index->favorites()->among($ids));

        rename($root, "$root-offline");
        try {
            $this->index->refresh();
            self::assertSame([], $this->index->tracks());
        } finally {
            rename("$root-offline", $root);
        }
        rename("$root/10.wav", "$root/30.wav");
        $this->index->refresh();
        self::assertSame(array_reverse($ids), $this->index->favorites()->among(array_keys($this->index->tracks())));
        $this->index->favorites()->set($ids[1], false);
        self::assertSame([$ids[0]], $this->index->favorites()->among($ids));
        unlink("$root/30.wav");
        $this->index->refresh();
        self::assertSame([], $this->index->favorites()->among($ids));
    }

    public function testEmbeddedTagsOverrideFolderNames() : void
    {
        $frames = '';
        foreach (['TIT2' => 'Dream', 'TPE1' => 'Artist', 'TPE2' => 'Band', 'TALB' => 'Garden', 'TYER' => '2021', 'TRCK' => '2/3', 'TPOS' => '1/2'] as $key => $value) {
            $frames .= $key . pack('N', strlen($value) + 1) . "\0\0\0" . $value;
        }
        $header = "ID3\x03\0\0" . pack('N', strlen($frames));
        $audio = str_repeat("\xff\xfb\x90\x00" . str_repeat("\0", 413), 20);
        file_put_contents("$this->dir/music/01.mp3", $header . $frames . $audio);
        $this->index->refresh();
        $track = array_values($this->index->tracks())[0];
        self::assertSame('Dream', $track['title']);
        self::assertSame('Artist', $track['artist']);
        self::assertSame('Band', $track['album_artist']);
        self::assertSame('Garden', $track['album']);
        self::assertSame(2021, $track['year']);
        self::assertSame(2, $track['track_number']);
        self::assertSame(1, $track['disc_number']);
        self::assertGreaterThan(0, $track['duration']);
        self::assertNotNull($track['fingerprint']);
        $path = "$this->dir/music/01.mp3";
        file_put_contents($path, $header . str_replace('Dream', 'Music', $frames) . $audio);
        touch($path, time() + 5);
        $this->index->refresh();
        self::assertSame($track['fingerprint'], array_values($this->index->tracks())[0]['fingerprint']);
        $audio[100] = 'x';
        file_put_contents($path, $header . $frames . $audio);
        $this->index->refresh();
        self::assertNotSame($track['fingerprint'], array_values($this->index->tracks())[0]['fingerprint']);
    }

    public function testIncrementalChangesAndStableIds() : void
    {
        $root = "$this->dir/music";
        self::assertSame([], $this->index->refresh());
        $id = array_key_first($this->index->tracks());
        self::assertGreaterThan(0, $id);
        $changes = $this->db->query('SELECT total_changes()')->fetchColumn();
        $this->index->refresh();
        self::assertSame($changes, $this->db->query('SELECT total_changes()')->fetchColumn());
        file_put_contents("$root/10.wav", 'new');
        touch("$root/2.mp3");
        $this->index->refresh();
        self::assertSame(3, $this->db->query("SELECT size FROM tracks WHERE id=$id")->fetchColumn());
        self::assertSame(['2', '10'], array_column($this->index->tracks(), 'title'));
        rename("$root/10.wav", "$root/Renamed.wav");
        unlink("$root/2.mp3");
        $this->index->refresh();
        $tracks = (new Index(Database::open($this->dir)))->tracks();
        self::assertSame([$id], array_keys($tracks));
        self::assertSame('Renamed', $tracks[$id]['title']);
    }

    public function testUnavailableSourceRetainsRowsUntilItReturns() : void
    {
        $this->index->refresh();
        $tracks = $this->index->tracks();
        rename("$this->dir/music", "$this->dir/out");
        self::assertSame(["$this->dir/music"], $this->index->refresh());
        self::assertSame([], $this->index->tracks());
        self::assertSame(1, $this->db->query('SELECT COUNT(*) FROM tracks')->fetchColumn());
        rename("$this->dir/out", "$this->dir/music");
        $this->index->refresh();
        self::assertSame($tracks, $this->index->tracks());
        $this->index->sources->remove($this->index->sources->all()[0]['id']);
        self::assertSame([], $this->index->tracks());
        self::assertFileExists("$this->dir/music/10.wav");
    }

    public function testEmptyMountPointPreservesDisconnectedDriveTracks() : void
    {
        $this->index->refresh();
        $this->db->exec('UPDATE tracks SET device = -1');
        unlink("$this->dir/music/10.wav");
        self::assertSame(["$this->dir/music"], $this->index->refresh());
        self::assertSame(1, $this->db->query('SELECT COUNT(*) FROM tracks')->fetchColumn());
    }

    public function testWriteFailureRollsBack() : void
    {
        $this->db->exec("CREATE TRIGGER reject BEFORE INSERT ON tracks BEGIN SELECT RAISE(ABORT, 'fail'); END");
        try {
            $this->index->refresh();
            self::fail('Expected a write error');
        } catch (PDOException $e) {
            self::assertFalse($this->db->inTransaction());
            self::assertSame([], $this->index->tracks());
        }
    }
}
