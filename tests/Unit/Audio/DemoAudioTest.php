<?php

declare(strict_types=1);

namespace Codance\Tests\Unit\Audio;

use Codance\Audio\DemoAudio;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DemoAudioTest extends TestCase
{
    public function testDefaultCacheSurvivesRepeatedRequests() : void
    {
        $file = DemoAudio::path(42);
        self::assertSame(getenv("XDG_CACHE_HOME") . "/codance/demo/42.wav", $file);
        self::assertSame($file, DemoAudio::path(42));
        self::assertSame("RIFF", file_get_contents($file, false, null, 0, 4));
    }

    public function testCacheCannotReplaceAnExistingFile() : void
    {
        $file = tempnam(sys_get_temp_dir(), 'codance-');
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Cannot create audio cache');
            DemoAudio::path(0, $file);
        } finally {
            unlink($file);
        }
    }
}
