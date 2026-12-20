<?php

declare(strict_types=1);

namespace Codance\Library;

use PDO;
use Throwable;
use RuntimeException;

final class Index
{
    public readonly Sources $sources;

    public function __construct(private PDO $db)
    {
        $this->sources = new Sources($db);
    }

    /** @return array<int, array> Playable tracks keyed by permanent database ID. */
    public function tracks() : array
    {
        $tracks = $this->db->query(<<<'SQL'
            SELECT t.id, t.title, t.artist, t.album, t.cover, t.path
            FROM tracks t JOIN sources s ON s.id = t.source_id
            WHERE s.available = 1
            SQL)->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        uasort($tracks, fn ($a, $b) => strnatcasecmp($a['path'], $b['path']));

        return $tracks;
    }

    /** @return list<string> Folders unavailable during this pass. */
    public function refresh() : array
    {
        clearstatcache(true);
        $unavailable = [];
        foreach ($this->sources->all() as $source) {
            $root = $source['path'];
            try {
                $files = iterator_to_array(Scanner::files($root));
            } catch (RuntimeException $e) {
                $this->db->prepare('UPDATE sources SET available = 0 WHERE id = ?')->execute([$source['id']]);
                $unavailable[] = $root;
                continue;
            }

            $this->db->beginTransaction();
            try {
                $this->sync($source['id'], $root, $files);
                $this->db->commit();
            } catch (Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        }

        return $unavailable;
    }

    private function sync(int $source, string $root, array $files) : void
    {
        $query = $this->db->prepare('SELECT path, id, device, inode, mtime, size FROM tracks WHERE source_id = ?');
        $query->execute([$source]);
        $old = $query->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $missing = array_diff_key($old, $files);
        $moves = [];
        foreach ($missing as $row) {
            $moves[$row['device']][$row['inode']][] = $row['id'];
        }

        $save = $this->db->prepare(<<<'SQL'
            INSERT INTO tracks (id, source_id, device, inode, mtime, size, title, artist, album, cover, path)
            VALUES (:id, :source, :device, :inode, :mtime, :size, :title, :artist, :album, :cover, :path)
            ON CONFLICT(id) DO UPDATE SET
                device = excluded.device, inode = excluded.inode, mtime = excluded.mtime, size = excluded.size,
                title = excluded.title, artist = excluded.artist, album = excluded.album,
                cover = excluded.cover, path = excluded.path
            SQL);
        $removed = array_column($missing, 'id', 'id');
        foreach ($files as $path => $stat) {
            $id = $old[$path]['id'] ?? null;
            if (null !== $id && $old[$path] === ['id' => $id] + $stat) {
                continue;
            }

            $candidates = &$moves[$stat['device']][$stat['inode']];
            if (null === $id && $candidates) {
                $id = array_pop($candidates);
                unset($removed[$id]);
            }
            unset($candidates);

            $save->execute(compact('id', 'source') + $stat + Library::describe($root, $path));
        }

        $delete = $this->db->prepare('DELETE FROM tracks WHERE id = ?');
        foreach ($removed as $id) {
            $delete->execute([$id]);
        }
        $this->db->prepare('UPDATE sources SET available = 1 WHERE id = ? AND available = 0')->execute([$source]);
    }
}
