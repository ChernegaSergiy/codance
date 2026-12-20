<?php

declare(strict_types=1);

namespace Codance\Tests\Integration\Library;

use Codance\Library\Index;
use Codance\Library\ScanProcess;
use Codance\Storage\Database;
use PHPUnit\Framework\TestCase;

final class ScanProcessTest extends TestCase
{
    public function testFolderAndPersistentScansRunInSeparateProcesses() : void
    {
        $root = sys_get_temp_dir() . '/codance music ' . bin2hex(random_bytes(6));
        $index = new Index(Database::open($root));
        try {
            $index->sources->add($root);
            touch("$root/Трек.mp3");
            $scan = new ScanProcess($index);
            $scan->cancel();
            self::assertSame([], $index->tracks());
            foreach ([new ScanProcess(null, $root), new ScanProcess($index)] as $scan) {
                $progress = [];
                $deadline = microtime(true) + 10;
                do {
                    $result = $scan->poll(static function (...$counts) use (&$progress) {
                        $progress[] = $counts;
                    });
                    usleep(10000);
                } while (null === $result && microtime(true) < $deadline);
                self::assertNotNull($result);
                self::assertNotEmpty($progress);
                self::assertSame(0, $result[1]);
                self::assertSame(['Трек'], array_column($result[0] ?: $index->tracks(), 'title'));
            }
            self::assertCount(1, $index->tracks());
        } finally {
            unset($scan, $index);
            foreach (glob("$root/*") as $path) {
                unlink($path);
            }
            rmdir($root);
        }
    }
}
