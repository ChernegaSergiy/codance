<?php

declare(strict_types=1);

namespace Codance\Library;

use InvalidArgumentException;
use PDO;

final class Sources
{
    public function __construct(private PDO $db) {}

    public function all() : array
    {
        return $this->db->query('SELECT * FROM sources ORDER BY id')->fetchAll();
    }

    public function add(string $folder) : int
    {
        $path = '' === $folder ? false : realpath($folder);
        if (! $path || '/' === $path || ! is_dir($path) || ! is_readable($path)) {
            throw new InvalidArgumentException('Choose a readable music folder.');
        }

        foreach ($this->all() as $source) {
            $existing = $source['path'];
            if ($existing === $path) {
                return $source['id'];
            }
            if (str_starts_with($path, $existing . '/') || str_starts_with($existing, $path . '/')) {
                throw new InvalidArgumentException('Music folders cannot overlap.');
            }
        }

        $this->db->prepare('INSERT INTO sources(path) VALUES (?)')->execute([$path]);

        return (int) $this->db->lastInsertId();
    }

    public function remove(int $id) : void
    {
        $this->db->prepare('DELETE FROM sources WHERE id = ?')->execute([$id]);
    }
}
