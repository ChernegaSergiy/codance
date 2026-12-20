<?php

declare(strict_types=1);

namespace Codance\Tests\Integration\Desktop;

use PHPUnit\Framework\TestCase;

final class MprisTest extends TestCase
{
    public function testCommandsAndMetadataOnPrivateBus() : void
    {
        $script = <<<'SCRIPT'
            require 'vendor/autoload.php';
            $commands = [];
            $service = new Codance\Desktop\Mpris(static function (...$args) use (&$commands) {
                $commands[] = $args;
            });
            $service->update(['title' => 'Лілеї', 'album' => 'Test', 'artist' => 'Artist', 'cover' => null], 5, 'Paused', 0.45, 8, 90, true);
            $glib = FFI::cdef('int g_main_context_iteration(void*, int);', 'libglib-2.0.so.0');
            $process = proc_open(['sh', '-ec', '
                for i in $(seq 1 50); do
                    playerctl -p Codance status 2>/dev/null && break
                    sleep 0.05
                done
                playerctl -p Codance metadata xesam:title
                playerctl -p Codance play
                playerctl -p Codance position 12
                playerctl -p Codance volume 0.6
            '], [], $pipes);
            while (proc_get_status($process)['running']) {
                $glib->g_main_context_iteration(null, 0);
                usleep(1000);
            }
            proc_close($process);
            $service->close();
            echo json_encode($commands);
            SCRIPT;
        $process = proc_open(['dbus-run-session', '--', PHP_BINARY, '-r', $script], [1 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $result = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process));
        self::assertSame("Paused\nЛілеї\n" . '[["Play",0],["SetPosition",12],["Volume",0.6]]', $result);
    }
}
