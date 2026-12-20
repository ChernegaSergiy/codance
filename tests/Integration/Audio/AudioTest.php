<?php

declare(strict_types=1);

namespace Codance\Tests\Integration\Audio;

use Codance\Audio\Audio;
use FFI;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AudioTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testMissingPlaybackPlugin() : void
    {
        // GStreamer reads the plugin paths only once per process.
        putenv('GST_PLUGIN_SYSTEM_PATH_1_0=');
        putenv('GST_PLUGIN_PATH_1_0=');
        $registry = sys_get_temp_dir() . '/codance-registry-' . bin2hex(random_bytes(8));
        putenv("GST_REGISTRY_1_0=$registry");

        try {
            $audio = new Audio();
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('GStreamer playbin is missing');
            $audio->start(__FILE__);
        } finally {
            if (is_file($registry)) {
                unlink($registry);
            }
        }
    }

    public function testOpeningADirectoryReleasesTheFailedPipeline() : void
    {
        $audio = new Audio();
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Could not open audio output');
            $audio->start(__DIR__);
        } finally {
            self::assertFalse($audio->loaded());
            self::assertFalse($audio->playing);
            $audio->shutdown();
        }
    }

    public function testSilentPlaybackSeekingEndOfStreamAndDecodeError() : void
    {
        $audio = new Audio();
        $audio->volume(0);
        $ended = false;
        $error = null;
        $audio->watch(static function ($finished, $message) use (&$ended, &$error) {
            $ended = $ended || $finished;
            $error ??= $message;
        });

        $file = tempnam(sys_get_temp_dir(), 'codance-');
        try {
            // Three seconds of mono PCM silence, without using the user's library.
            $header = pack(
                'a4Va4a4VvvVVvva4V',
                'RIFF',
                48036,
                'WAVE',
                'fmt ',
                16,
                1,
                1,
                8000,
                16000,
                2,
                16,
                'data',
                48000
            );
            file_put_contents($file, $header . str_repeat("\0", 48000));
            $audio->start($file);
            self::assertTrue($audio->playing);
            $this->waitUntil(static fn () => $audio->length > 0);
            self::assertEqualsWithDelta(3.0, $audio->length, 0.01);

            $audio->toggle();
            self::assertFalse($audio->playing);
            $audio->seek(-10);
            self::assertSame(0.0, $audio->elapsed);
            $audio->seek(1.5);
            self::assertEqualsWithDelta(1.5, $audio->elapsed, 0.01);
            $audio->toggle();
            // Check the first position change after seek(), before normal playback could catch up.
            $this->waitUntil(static fn () => 1.5 !== $audio->elapsed);
            self::assertGreaterThan(1.5, $audio->elapsed);
            self::assertLessThan(3.0, $audio->elapsed);

            $this->waitUntil(static function () use (&$ended) {
                return $ended;
            });
            self::assertFalse($audio->loaded());
            self::assertNull($error);

            $audio->start($file, 1.5);
            self::assertSame(1.5, $audio->elapsed);
            $this->waitUntil(static fn () => $audio->length > 0);
            $this->waitUntil(static fn () => $audio->elapsed > 1.5);
            self::assertLessThan(3.0, $audio->elapsed);
            $audio->start($file, 10.0);
            $this->waitUntil(static fn () => $audio->length > 0);
            self::assertSame(0.0, $audio->elapsed);
            $audio->stop();

            file_put_contents($file, 'invalid audio');
            $audio->start($file);
            $this->waitUntil(static function () use (&$error) {
                return null !== $error;
            });
            self::assertStringContainsString('Cannot play', $error);
            self::assertFalse($audio->loaded());
        } finally {
            $audio->shutdown();
            unlink($file);
        }
    }

    private function waitUntil(callable $ready) : void
    {
        $glib = FFI::cdef('int g_main_context_iteration(void *, int);', 'libglib-2.0.so.0');
        $deadline = microtime(true) + 8;
        while (! $ready() && microtime(true) < $deadline) {
            $glib->g_main_context_iteration(null, 0);
            usleep(10000);
        }
        self::assertTrue($ready(), 'GStreamer did not report the expected state');
    }
}
