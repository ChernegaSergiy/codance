<?php

declare(strict_types=1);

namespace Codance\Playback;

use PDO;

final class Favorites
{
    public function __construct(private array $ids = [], private ?PDO $db = null)
    {
        if ($db) {
            $this->ids = $db->query('SELECT track_id FROM favorites ORDER BY position')->fetchAll(PDO::FETCH_COLUMN);
        }
    }

    public function has(int $id) : bool
    {
        return in_array($id, $this->ids, true);
    }

    public function set(int $id, bool $starred) : void
    {
        if ($this->db) {
            $sql = $starred
                ? 'INSERT OR REPLACE INTO favorites(track_id) VALUES (?)'
                : 'DELETE FROM favorites WHERE track_id = ?';
            $this->db->prepare($sql)->execute([$id]);
        }

        $this->ids = array_values(array_diff($this->ids, [$id]));

        if ($starred) {
            $this->ids[] = $id;
        }
    }

    /** The starred tracks that exist in $trackIds. */
    public function among(array $trackIds) : array
    {
        return array_values(array_intersect($this->ids, $trackIds));
    }
}
