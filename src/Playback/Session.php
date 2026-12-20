<?php

declare(strict_types=1);

namespace Codance\Playback;

use PDO;

final class Session
{
    private array $state;
    private array $offline = [];
    private bool $waiting = false;
    private array $visible = [];
    private array $library = [];

    public function __construct(private PDO $db)
    {
        $raw = $db->query("SELECT value FROM preferences WHERE key = 'playback'")->fetchColumn();
        $decoded = json_decode((string) $raw, true);
        $this->state = is_array($decoded) ? $decoded : [];
    }

    public function restore(array $tracks) : array
    {
        $this->offline = $this->db->query(<<<'SQL'
            SELECT t.id FROM tracks t JOIN sources s ON t.source_id = s.id WHERE s.available = 0
            SQL)->fetchAll(PDO::FETCH_COLUMN);
        $this->offline = array_fill_keys($this->offline, true);
        $ids = $this->state['queue'] ?? [];
        $current = $this->state['current'] ?? 0;
        $this->waiting = isset($this->offline[$current]);
        $available = $this->library = array_keys($tracks);
        $queue = array_values(array_intersect($ids, $available));
        if (! $queue || ($this->state['wholeLibrary'] ?? false)) {
            $queue = $available;
        }
        $this->visible = $queue;
        $offset = array_search($current, $ids, true);
        $after = false === $offset ? [] : array_intersect(array_slice($ids, $offset + 1), $queue);
        $selected = in_array($current, $queue, true) ? $current : (reset($after) ?: ($queue[0] ?? 0));
        $track = $tracks[$selected] ?? [];
        $seconds = max(0, $this->state['milliseconds'] ?? 0) / 1000;
        if ($selected !== $current || empty($track['fingerprint'])
            || empty($this->state['fingerprint'])
            || ! in_array($this->state['fingerprint'], [$track['fingerprint'], $track['legacy_fingerprint'] ?? null], true)
            || (! empty($track['duration']) && $seconds >= $track['duration'])) {
            $seconds = 0.0;
        }

        $location = $this->state['location'] ?? ['Albums', null, 'isArtist' => false];
        if (isset($location[1])) {
            $location[1] = array_values(array_intersect($location[1], $available));
            if (! $location[1]) {
                $location = ['Albums', null, 'isArtist' => false];
            }
        }

        return [
            'queue' => $queue, 'current' => $selected, 'seconds' => (float) $seconds,
            'volume' => $this->state['volume'] ?? 0.65, 'repeat' => $this->state['repeat'] ?? false,
            'location' => $location
        ];
    }

    public function save(Queue $queue, array $track, float $seconds, float $volume, bool $repeat, array $location, bool $selected = false) : void
    {
        $state = $this->state;
        $state['volume'] = $volume;
        $state['repeat'] = $repeat;
        if ($selected) {
            $this->waiting = false;
        }
        if (! $this->waiting && $track) {
            $state['current'] = $queue->current();
            $state['fingerprint'] = $track['fingerprint'] ?? null;
            $state['milliseconds'] = (int) round(max(0, $seconds) * 1000);
            if ($location) {
                $state['location'] = $location;
            }
        }

        if ($track && (! $this->waiting || $queue->ids() !== $this->visible)) {
            $visible = $queue->ids();
            $ids = [];
            $next = 0;
            foreach ($this->state['queue'] ?? [] as $id) {
                if (isset($this->offline[$id])) {
                    $ids[] = $id;
                } elseif (isset($visible[$next])) {
                    $ids[] = $visible[$next++];
                }
            }
            $ids = array_merge($ids, array_slice($visible, $next));
            $state['queue'] = $ids;
            if (! $this->offline || $queue->ids() !== $this->visible) {
                $state['wholeLibrary'] = $queue->ids() === $this->library;
            }
        }

        if ($state !== $this->state) {
            $this->db->prepare("INSERT OR REPLACE INTO preferences VALUES ('playback', ?)")
                ->execute([json_encode($state, JSON_THROW_ON_ERROR)]);
            $this->state = $state;
        }
    }
}
