<?php

declare(strict_types=1);

namespace Codance\Library;

use FilesystemIterator;
use Generator;
use RuntimeException;

final class Scanner
{
    public static function files(string $folder) : Generator
    {
        foreach (new FilesystemIterator($folder, FilesystemIterator::SKIP_DOTS) as $file) {
            if ($file->isLink() || str_starts_with($file->getFilename(), '.')) {
                continue;
            }

            if ($file->isDir()) {
                yield from self::files($file->getPathname());
            } elseif ($file->isFile() && preg_match('/\.(mp3|flac|m4a|ogg|opus|wav)$/iD', $file->getFilename())) {
                $path = $file->getPathname();
                $stat = @stat($path);
                if (! $stat || ! $file->isReadable()) {
                    throw new RuntimeException("Cannot read $path");
                }

                yield $path => [
                    'device' => $stat['dev'],
                    'inode' => $stat['ino'],
                    'mtime' => $stat['mtime'],
                    'size' => $stat['size']
                ];
            }
        }
    }
}
