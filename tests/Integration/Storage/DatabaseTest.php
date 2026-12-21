<?php

declare(strict_types=1);

namespace Codance\Tests\Integration\Storage;

use Codance\Storage\Database;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DatabaseTest extends TestCase
{
    public function testSchemaAndVersionGuard() : void
    {
        $dir = sys_get_temp_dir() . '/codance-' . bin2hex(random_bytes(6));
        try {
            $db = Database::open($dir);
            self::assertSame(10, $db->query('PRAGMA user_version')->fetchColumn());
            self::assertSame('wal', $db->query('PRAGMA journal_mode')->fetchColumn());
            self::assertSame(1, $db->query('PRAGMA foreign_keys')->fetchColumn());
            $db->exec('PRAGMA user_version=11');
            $this->expectException(RuntimeException::class);
            Database::open($dir);
        } finally {
            unset($db);
            foreach (glob("$dir/*") as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    public function testInvalidDirectory() : void
    {
        $this->expectException(RuntimeException::class);
        Database::open(__FILE__);
    }
}
