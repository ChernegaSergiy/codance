<?php

declare(strict_types=1);

namespace Codance\Tests\Unit\Library;

use Codance\Library\MusicDirectory;
use PHPUnit\Framework\TestCase;

final class MusicDirectoryTest extends TestCase
{
    public function testLocalizedAndDisabledDirectories() : void
    {
        $env = getenv();
        $root = sys_get_temp_dir() . '/codance-' . bin2hex(random_bytes(6));
        mkdir("$root/Моя музика", 0700, true);
        try {
            putenv("HOME=$root");
            putenv("XDG_CONFIG_HOME=$root");
            putenv('XDG_MUSIC_DIR');
            self::assertNull(MusicDirectory::resolve());
            file_put_contents("$root/user-dirs.dirs", '# comment' . PHP_EOL . 'XDG_MUSIC_DIR="$HOME/Моя музика"');
            self::assertSame("$root/Моя музика", MusicDirectory::resolve());
            putenv("XDG_MUSIC_DIR=$root/");
            self::assertNull(MusicDirectory::resolve());
            putenv('XDG_MUSIC_DIR=/');
            self::assertNull(MusicDirectory::resolve());
        } finally {
            foreach (['HOME', 'XDG_CONFIG_HOME', 'XDG_MUSIC_DIR'] as $name) {
                putenv(isset($env[$name]) ? "$name=$env[$name]" : $name);
            }
            unlink("$root/user-dirs.dirs");
            rmdir("$root/Моя музика");
            rmdir($root);
        }
    }
}
