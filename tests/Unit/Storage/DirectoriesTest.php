<?php

declare(strict_types=1);

namespace Codance\Tests\Unit\Storage;

use Codance\Storage\Directories;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DirectoriesTest extends TestCase
{
    public function testAbsolutePathsAndFallbacks() : void
    {
        $env = getenv();
        try {
            putenv('HOME=/home/user/');
            putenv('XDG_CONFIG_HOME');
            putenv('XDG_DATA_HOME=relative');
            putenv('XDG_CACHE_HOME=/tmp/cache/');
            self::assertSame('/home/user/.config', Directories::config());
            self::assertSame('/home/user/.local/share/codance', Directories::data());
            self::assertSame('/tmp/cache/codance', Directories::cache());
            putenv('HOME');
            $this->expectException(RuntimeException::class);
            Directories::home();
        } finally {
            foreach (['HOME', 'XDG_CONFIG_HOME', 'XDG_DATA_HOME', 'XDG_CACHE_HOME'] as $key) {
                putenv(isset($env[$key]) ? "$key=$env[$key]" : $key);
            }
        }
    }
}
