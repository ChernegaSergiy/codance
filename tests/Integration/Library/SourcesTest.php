<?php

declare(strict_types=1);

namespace Codance\Tests\Integration\Library;

use Codance\Library\Sources;
use Codance\Storage\Database;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SourcesTest extends TestCase
{
    public function testCanonicalPathsAndRemoval() : void
    {
        $dir = sys_get_temp_dir() . '/codance-' . bin2hex(random_bytes(8));
        try {
            $sources = new Sources(Database::open($dir));
            $sources->initialize(__DIR__);
            $id = $sources->all()[0]['id'];
            self::assertSame($id, $sources->add(__DIR__ . '/.'));
            self::assertCount(1, (new Sources(Database::open($dir)))->all());
            foreach (['', '/', __FILE__, dirname(__DIR__)] as $invalid) {
                try {
                    $sources->add($invalid);
                    self::fail('Unexpectedly accepted ' . $invalid);
                } catch (InvalidArgumentException $e) {
                    self::assertNotEmpty($e->getMessage());
                }
            }
            $sources->remove($id);
            $sources->initialize(__DIR__);
            self::assertSame([], $sources->all());
            self::assertDirectoryExists(__DIR__);
        } finally {
            unset($sources);
            foreach (glob("$dir/*") as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }
}
