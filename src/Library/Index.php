<?php

declare(strict_types=1);

namespace Codance\Library;

use Closure;
use Codance\Playback\Favorites;
use Codance\Playback\Session;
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

    public function directory() : string
    {
        return dirname($this->db->query('PRAGMA database_list')->fetch()['file']);
    }

    public function session() : Session
    {
        return new Session($this->db);
    }

    public function favorites() : Favorites
    {
        return new Favorites(db: $this->db);
    }

    /** @return array<int, array> Playable tracks keyed by permanent database ID. */
    public function tracks() : array
    {
        $tracks = $this->db->query(<<<'SQL'
            SELECT t.id, t.title, t.artist, t.album_artist, t.album, t.cover, t.artist_photo, t.guest_photo, t.folder_photo, t.path, t.duration, t.year, t.track_number, t.disc_number, t.fingerprint, t.legacy_fingerprint
            FROM tracks t JOIN sources s ON s.id = t.source_id
            WHERE s.available = 1
            SQL)->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        uasort($tracks, fn ($a, $b) => strnatcasecmp($a['path'], $b['path']));

        return Artwork::withPhotos($tracks);
    }

    /** @return list<string> Folders unavailable during this pass. */
    public function refresh(?Closure $progress = null) : array
    {
        clearstatcache(true);
        $unavailable = [];
        $changes = [];
        $sources = $this->sources->all();
        foreach ($sources as $number => $source) {
            $progress?->__invoke($number + 1, count($sources), 0, 0);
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
                $changes[$source['id']] = null;
                $unavailable[] = $root;
                continue;
            }

            $changes[$source['id']] = $this->prepareChanges(
                $source['id'], $root, $files,
                fn ($done) => $progress?->__invoke($number + 1, count($sources), $done, count($files))
            );
        }

        // Hold the write lock only while publishing the completed scan.
        $this->db->beginTransaction();
        try {
            if ($sources !== $this->sources->all()) {
                throw new RuntimeException('Music folders changed during scanning. Please rescan.');
            }
            foreach ($changes as $id => $change) {
                if (null === $change) {
                    $this->db->prepare('UPDATE sources SET available = 0 WHERE id = ?')->execute([$id]);
                } else {
                    $this->sync($id, ...$change);
                }
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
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

    private function prepareChanges(int $source, string $root, array $files, Closure $progress) : array
    {
        $query = $this->db->prepare('SELECT path, fingerprint, artist_photo, guest_photo, folder_photo, cover, id, device, inode, mtime, size, ctime FROM tracks WHERE source_id = ?');
        $query->execute([$source]);
        $old = $query->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $missing = array_diff_key($old, $files);
        $moves = [];
        foreach ($missing as $row) {
            $moves[$row['device']][$row['inode']][] = $row['id'];
        }

        // File timestamps can have one-second precision. Recheck the resume target
        // even when an in-place edit kept its byte count and timestamps.
        $saved = $this->db->query("SELECT value FROM preferences WHERE key = 'playback'")->fetchColumn();
        $resumeId = json_decode((string) $saved, true)['current'] ?? null;
        $updates = [];
        $done = 0;
        $siblings = [];
        $photos = [];
        $removed = array_column($missing, 'id', 'id');
        foreach ($files as $path => $stat) {
            $progress($done++);
            $dir = dirname($path);
            if (! array_key_exists($dir, $siblings)) {
                $siblings[$dir] = Artwork::sibling($path);
                $photos[$dir] = Artwork::localPhoto($dir);
            }
            $id = $old[$path]['id'] ?? null;
            $previous = $old[$path]['fingerprint'] ?? null;
            $current = ($old[$path]['folder_photo'] ?? null) === $photos[$dir];
            foreach (['artist_photo', 'guest_photo'] as $key) {
                if (isset($old[$path][$key]) && ! is_readable($old[$path][$key])) {
                    $current = false;
                }
            }
            unset($old[$path]['fingerprint'], $old[$path]['artist_photo'], $old[$path]['guest_photo'], $old[$path]['folder_photo']);
            $cover = $old[$path]['cover'] ?? null;
            if ($current && null !== $id && $id !== $resumeId && $old[$path] === ['cover' => $cover, 'id' => $id] + $stat
                && ($cover === $siblings[$dir] || (null !== $cover && dirname($cover) !== $dir && is_readable($cover)))) {
                continue;
            }

            if (null === $id && ! empty($moves[$stat['device']][$stat['inode']])) {
                $id = array_pop($moves[$stat['device']][$stat['inode']]);
                unset($removed[$id]);
            }

            // Only verify the previous algorithm during the first scan after migration.
            $migrating = isset($old[$path]) && null === $old[$path]['ctime'];
            $track = Library::describe($root, $path, $migrating ? $previous : null);
            $track['legacy_fingerprint'] ??= null;
            $track['folder_photo'] = $photos[$dir];
            $track['cover'] ??= $siblings[$dir];
            $updates[] = compact('id', 'source') + $stat + $track;
        }
        $progress($done);

        return [$updates, $removed];
    }

    private function sync(int $source, array $updates, array $removed) : void
    {
        $save = $this->db->prepare(<<<'SQL'
            INSERT INTO tracks (id, source_id, device, inode, mtime, size, title, artist, album_artist, album, cover, artist_photo, guest_photo, folder_photo, path, duration, year, track_number, disc_number, fingerprint, legacy_fingerprint, ctime)
            VALUES (:id, :source, :device, :inode, :mtime, :size, :title, :artist, :album_artist, :album, :cover, :artist_photo, :guest_photo, :folder_photo, :path, :duration, :year, :track_number, :disc_number, :fingerprint, :legacy_fingerprint, :ctime)
            ON CONFLICT(id) DO UPDATE SET
                device = excluded.device, inode = excluded.inode, mtime = excluded.mtime, size = excluded.size,
                title = excluded.title, artist = excluded.artist, album_artist = excluded.album_artist, album = excluded.album,
                artist_photo = excluded.artist_photo, guest_photo = excluded.guest_photo, folder_photo = excluded.folder_photo,
                cover = excluded.cover, path = excluded.path, duration = excluded.duration,
                year = excluded.year, track_number = excluded.track_number, disc_number = excluded.disc_number,
                legacy_fingerprint = CASE WHEN tracks.fingerprint = excluded.fingerprint
                    THEN tracks.legacy_fingerprint ELSE excluded.legacy_fingerprint END,
                fingerprint = excluded.fingerprint, ctime = excluded.ctime
            SQL);
        foreach ($updates as $update) {
            $save->execute($update);
        }

        $delete = $this->db->prepare('DELETE FROM tracks WHERE id = ?');
        foreach ($removed as $id) {
            $delete->execute([$id]);
        }
        $this->db->prepare('UPDATE sources SET available = 1 WHERE id = ? AND available = 0')->execute([$source]);
    }
}
