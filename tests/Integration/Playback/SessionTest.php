<?php

declare(strict_types=1);

namespace Codance\Tests\Integration\Playback;

use Codance\Library\Index;
use Codance\Playback\Queue;
use Codance\Storage\Database;
use PHPUnit\Framework\TestCase;

final class SessionTest extends TestCase
{
    public function testRestoreAfterRestartAndLibraryChanges() : void
    {
        $root = sys_get_temp_dir() . '/codance-' . bin2hex(random_bytes(6));
        $db = Database::open($root);
        try {
            $index = new Index($db);
            $index->sources->add($root);
            foreach (['a', 'b', 'c'] as $song) {
                file_put_contents("$root/$song.mp3", $song);
            }
            $index->refresh();
            $tracks = $index->tracks();
            [$a, $b, $c] = array_keys($tracks);
            $queue = new Queue([]);
            $queue->play($b, [$c, $b, $a]);
            $location = ['Now playing', null, 'isArtist' => false];
            $index->session()->save($queue, $tracks[$b], 157.123, 0.3, true, $location);
            $session = (new Index(Database::open($root)))->session();
            rename("$root/b.mp3", "$root/renamed.mp3");
            $index->refresh();
            $tracks = $index->tracks();
            $state = $session->restore($tracks);
            self::assertSame([$c, $b, $a], $state['queue']);
            self::assertSame($b, $state['current']);
            self::assertSame(157.123, $state['seconds']);
            self::assertSame(0.3, $state['volume']);
            self::assertTrue($state['repeat']);
            self::assertSame($location, $state['location']);

            $db->exec("INSERT INTO sources(path, available) VALUES ('/offline', 0)");
            $db->exec("UPDATE tracks SET source_id = 2 WHERE id = $b");
            $partial = $session->restore($index->tracks());
            self::assertSame([$c, $a], $partial['queue']);
            self::assertSame($a, $partial['current']);
            $session->save(new Queue([$c, $a]), $tracks[$c], 0, 0.5, false, []);
            $db->exec("UPDATE tracks SET source_id = 1 WHERE id = $b");
            $db->exec('DELETE FROM sources WHERE id = 2');
            self::assertSame(157.123, $index->session()->restore($tracks)['seconds']);
            $db->exec('UPDATE sources SET available = 0');
            $session->restore([]);
            $session->save(new Queue([]), [], 0, 0.5, false, []);
            $db->exec('UPDATE sources SET available = 1');
            self::assertSame(157.123, $index->session()->restore($tracks)['seconds']);
            $tracks[$b]['duration'] = 120;
            self::assertSame(0.0, $session->restore($tracks)['seconds']);
            $mtime = filemtime("$root/renamed.mp3");
            file_put_contents("$root/renamed.mp3", 'x');
            touch("$root/renamed.mp3", $mtime);
            $index->refresh();
            self::assertSame(0.0, $session->restore($index->tracks())['seconds']);
            unlink("$root/renamed.mp3");
            $index->refresh();
            $state = $session->restore($index->tracks());
            self::assertSame($a, $state['current']);
            self::assertSame([$c, $a], $state['queue']);
        } finally {
            unset($index, $session, $db);
            foreach (glob("$root/*") as $file) {
                unlink($file);
            }
            rmdir($root);
        }
    }
}
