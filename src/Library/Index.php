<?php

declare(strict_types=1);

namespace Codance\Library;

use Codance\Playback\Favorites;
use PDO;
use RuntimeException;
use Throwable;

final class Index
{
    public readonly Sources $sources;

    public function __construct(private PDO $db)
    {
        $this->sources = new Sources($db);
    }

    public function favorites() : Favorites
    {
        return new Favorites(db: $this->db);
    }

    /** @return array<int, array> Playable tracks keyed by permanent database ID. */
    public function tracks() : array
    {
        $tracks = $this->db->query(<<<'SQL'
            SELECT t.id, t.title, t.artist, t.album, t.cover, t.path, t.duration, t.year, t.track_number
            FROM tracks t JOIN sources s ON s.id = t.source_id
            WHERE s.available = 1
            SQL)->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        foreach ($tracks as $id => $track) {
            $tracks[$id]['cover'] ??= Artwork::sibling($track['path']);
        }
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
                if (realpath($root) !== $root) {
                    throw new RuntimeException('Music folder is missing or redirected.');
                }

                $files = iterator_to_array(Scanner::files($root));
                if (! $files && $this->deviceChanged($source['id'], $root)) {
                    throw new RuntimeException('The music drive is disconnected.');
                }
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

    private function deviceChanged(int $id, string $root) : bool
    {
        $query = $this->db->prepare('SELECT device FROM tracks WHERE source_id = ? LIMIT 1');
        $query->execute([$id]);
        $device = $query->fetchColumn();

        return false !== $device && $device !== stat($root)['dev'];
    }

    private function sync(int $source, string $root, array $files) : void
    {
        $query = $this->db->prepare('SELECT path, cover, id, device, inode, mtime, size FROM tracks WHERE source_id = ?');
        $query->execute([$source]);
        $old = $query->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $missing = array_diff_key($old, $files);
        $moves = [];
        foreach ($missing as $row) {
            $moves[$row['device']][$row['inode']][] = $row['id'];
        }

        $save = $this->db->prepare(<<<'SQL'
            INSERT INTO tracks (id, source_id, device, inode, mtime, size, title, artist, album, cover, path, duration, year, track_number)
            VALUES (:id, :source, :device, :inode, :mtime, :size, :title, :artist, :album, :cover, :path, :duration, :year, :track_number)
            ON CONFLICT(id) DO UPDATE SET
                device = excluded.device, inode = excluded.inode, mtime = excluded.mtime, size = excluded.size,
                title = excluded.title, artist = excluded.artist, album = excluded.album,
                cover = excluded.cover, path = excluded.path, duration = excluded.duration,
                year = excluded.year, track_number = excluded.track_number
            SQL);
        $removed = array_column($missing, 'id', 'id');
        foreach ($files as $path => $stat) {
            $id = $old[$path]['id'] ?? null;
            $cover = $old[$path]['cover'] ?? null;
            if (null !== $id && $old[$path] === ['cover' => $cover, 'id' => $id] + $stat
                && (null === $cover || is_readable($cover))) {
                continue;
            }

            if (null === $id && ! empty($moves[$stat['device']][$stat['inode']])) {
                $id = array_pop($moves[$stat['device']][$stat['inode']]);
                unset($removed[$id]);
            }

            $save->execute(compact('id', 'source') + $stat + Library::describe($root, $path));
        }

        $delete = $this->db->prepare('DELETE FROM tracks WHERE id = ?');
        foreach ($removed as $id) {
            $delete->execute([$id]);
        }
        $this->db->prepare('UPDATE sources SET available = 1 WHERE id = ? AND available = 0')->execute([$source]);
    }
}
