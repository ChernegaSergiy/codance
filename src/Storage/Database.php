<?php

declare(strict_types=1);

namespace Codance\Storage;

use PDO;
use RuntimeException;

final class Database
{
    public static function open(?string $directory = null) : PDO
    {
        $directory ??= Directories::data();
        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Cannot create the library directory.');
        }

        $db = new PDO('sqlite:' . $directory . '/library.sqlite', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]);
        $db->exec('PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON; PRAGMA journal_mode=WAL');
        $version = (int) $db->query('PRAGMA user_version')->fetchColumn();
        if ($version > 10) {
            throw new RuntimeException('This library requires a newer version of Codance.');
        }

        if (0 === $version) {
            $db->exec(<<<'SQL'
                BEGIN IMMEDIATE;
                CREATE TABLE IF NOT EXISTS sources (
                    id INTEGER PRIMARY KEY,
                    path TEXT NOT NULL UNIQUE,
                    available INTEGER NOT NULL DEFAULT 1
                );
                CREATE TABLE IF NOT EXISTS tracks (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    source_id INTEGER NOT NULL REFERENCES sources(id) ON DELETE CASCADE,
                    path TEXT NOT NULL UNIQUE,
                    device INTEGER NOT NULL,
                    inode INTEGER NOT NULL,
                    mtime INTEGER NOT NULL,
                    size INTEGER NOT NULL,
                    title TEXT NOT NULL,
                    artist TEXT NOT NULL,
                    album TEXT NOT NULL,
                    cover INTEGER NOT NULL
                );
                CREATE INDEX IF NOT EXISTS tracks_source ON tracks(source_id);
                PRAGMA user_version=1;
                COMMIT;
                SQL);
        }

        if ($version < 2) {
            $db->exec(<<<'SQL'
                BEGIN IMMEDIATE;
                CREATE TABLE IF NOT EXISTS preferences (key TEXT PRIMARY KEY, value TEXT NOT NULL);
                PRAGMA user_version=2;
                COMMIT;
                SQL);
        }

        if ($version < 3) {
            $db->exec(<<<'SQL'
                BEGIN IMMEDIATE;
                ALTER TABLE tracks ADD COLUMN duration REAL;
                ALTER TABLE tracks ADD COLUMN year INTEGER;
                ALTER TABLE tracks ADD COLUMN track_number INTEGER;
                UPDATE tracks SET size = -1;
                PRAGMA user_version=3;
                COMMIT;
                SQL);
        }

        if ($version < 4) {
            $db->exec(<<<'SQL'
                BEGIN IMMEDIATE;
                ALTER TABLE tracks DROP COLUMN cover;
                ALTER TABLE tracks ADD COLUMN cover TEXT;
                UPDATE tracks SET size = -1;
                PRAGMA user_version=4;
                COMMIT;
                SQL);
        }

        if ($version < 5) {
            $db->exec(<<<'SQL'
                BEGIN IMMEDIATE;
                CREATE TABLE IF NOT EXISTS favorites (
                    position INTEGER PRIMARY KEY,
                    track_id INTEGER NOT NULL UNIQUE REFERENCES tracks(id) ON DELETE CASCADE
                );
                PRAGMA user_version=5;
                COMMIT;
                SQL);
        }

        if ($version < 6) {
            $db->exec(<<<'SQL'
                BEGIN IMMEDIATE;
                ALTER TABLE tracks ADD COLUMN fingerprint TEXT;
                ALTER TABLE tracks ADD COLUMN ctime INTEGER;
                PRAGMA user_version=6;
                COMMIT;
                SQL);
        }

        if ($version < 7) {
            $db->exec(<<<'SQL'
                BEGIN IMMEDIATE;
                ALTER TABLE tracks ADD COLUMN legacy_fingerprint TEXT;
                UPDATE tracks SET ctime = NULL;
                PRAGMA user_version=7;
                COMMIT;
                SQL);
        }

        if ($version < 8) {
            $db->exec(<<<'SQL'
                BEGIN IMMEDIATE;
                ALTER TABLE tracks ADD COLUMN disc_number INTEGER;
                UPDATE tracks SET mtime = -1;
                PRAGMA user_version=8;
                COMMIT;
                SQL);
        }

        if ($version < 9) {
            $db->exec(<<<'SQL'
                BEGIN IMMEDIATE;
                ALTER TABLE tracks ADD COLUMN album_artist TEXT;
                UPDATE tracks SET mtime = -1;
                PRAGMA user_version=9;
                COMMIT;
                SQL);
        }

        if ($version < 10) {
            $db->exec(<<<'SQL'
                BEGIN IMMEDIATE;
                ALTER TABLE tracks ADD COLUMN artist_photo TEXT;
                ALTER TABLE tracks ADD COLUMN guest_photo TEXT;
                ALTER TABLE tracks ADD COLUMN folder_photo TEXT;
                UPDATE tracks SET mtime = -1;
                PRAGMA user_version=10;
                COMMIT;
                SQL);
        }

        return $db;
    }
}
