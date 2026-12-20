<?php

declare(strict_types=1);

namespace Codance\Playback;

/** The play order and the track that is current in it. */
final class Queue
{
    private int $current;

    public function __construct(private array $ids)
    {
        $this->current = $ids[0] ?? 0;
    }

    public function ids() : array
    {
        return $this->ids;
    }

    public function current() : int
    {
        return $this->current;
    }

    public function play(int $id, array $ids) : void
    {
        $this->current = $id;
        $this->ids = $ids;
    }

    /** Returns false when the track is already the current one. */
    public function playNext(int $id) : bool
    {
        if ($this->current === $id) {
            return false;
        }

        $this->ids = array_values(array_diff($this->ids, [$id]));
        $position = array_search($this->current, $this->ids, true);
        array_splice($this->ids, $position + 1, 0, [$id]);

        return true;
    }

    public function playNow(int $id) : void
    {
        $this->playNext($id);
        $this->current = $id;
    }

    public function append(int $id) : bool
    {
        if ($this->current === $id) {
            return false;
        }
        $this->remove($id);
        $this->ids[] = $id;

        return true;
    }

    public function clearUpcoming() : void
    {
        $this->ids = array_slice($this->ids, 0, array_search($this->current, $this->ids, true) + 1);
    }

    public function remove(int $id) : void
    {
        $this->ids = array_values(array_diff($this->ids, [$id]));
    }

    /** Returns false when either boundary is crossed and wrapping is off. */
    public function step(int $delta, bool $wrap = true) : bool
    {
        $index = array_search($this->current, $this->ids) + $delta;
        $count = count($this->ids);

        if (0 === $count || (! $wrap && ($index < 0 || $index >= $count))) {
            return false;
        }

        $this->current = $this->ids[($index + $count) % $count];

        return true;
    }
}
