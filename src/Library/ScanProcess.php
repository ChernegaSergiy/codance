<?php

declare(strict_types=1);

namespace Codance\Library;

use Closure;
use Codance\Storage\Database;
use RuntimeException;
use Throwable;

final class ScanProcess
{
    private $process = null;
    private $output;
    private string $buffer = '';
    private array $tracks = [];
    private ?int $offline = null;

    public function __construct(?Index $index, ?string $folder = null)
    {
        $command = [
            PHP_BINARY, '-d', 'display_errors=stderr', '-r',
            'require $argv[1]; Codance\\Library\\ScanProcess::worker($argv[2], $argv[3]);',
            '--', dirname(__DIR__, 2) . '/vendor/autoload.php',
            $index ? 'library' : 'folder', $index?->directory() ?? $folder
        ];
        $this->process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w']], $pipes);
        if (! is_resource($this->process)) {
            throw new RuntimeException('Cannot start the music scanner.');
        }
        $this->output = $pipes[1];
        stream_set_blocking($this->output, false);
    }

    public static function worker(string $mode, string $path) : void
    {
        $send = static function (array $message) {
            echo json_encode($message, JSON_THROW_ON_ERROR) . "\n";
            flush();
        };
        $last = 0;
        $progress = static function (...$counts) use (&$last, $send) {
            $now = hrtime(true);
            if ($now - $last >= 100000000) {
                $send(['progress' => $counts]);
                $last = $now;
            }
        };

        try {
            $offline = [];
            if ('library' === $mode) {
                $offline = (new Index(Database::open($path)))->refresh($progress);
            } else {
                foreach (Library::scan($path, $progress) as $track) {
                    $send(['track' => $track]);
                }
            }
            $send(['offline' => count($offline)]);
        } catch (Throwable $error) {
            $send(['error' => $error->getMessage()]);
        }
    }

    /** Read a bounded chunk per GLib tick. Null means the scan is still running. */
    public function poll(Closure $progress) : ?array
    {
        $this->buffer .= stream_get_contents($this->output, 262144);
        $lines = explode("\n", $this->buffer);
        $this->buffer = array_pop($lines);
        foreach ($lines as $line) {
            $message = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if (isset($message['error'])) {
                throw new RuntimeException($message['error']);
            }
            if (isset($message['progress'])) {
                $progress(...$message['progress']);
            } elseif (isset($message['track'])) {
                $this->tracks[] = $message['track'];
            } elseif (isset($message['offline'])) {
                $this->offline = $message['offline'];
            }
        }

        if (! feof($this->output) || proc_get_status($this->process)['running']) {
            return null;
        }
        $this->close();
        if (null === $this->offline) {
            throw new RuntimeException('The music scanner stopped unexpectedly.');
        }

        return [$this->tracks, $this->offline];
    }

    private function close() : void
    {
        fclose($this->output);
        proc_close($this->process);
        $this->process = null;
    }

    public function cancel() : void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            $this->close();
        }
    }

    public function __destruct()
    {
        $this->cancel();
    }
}
