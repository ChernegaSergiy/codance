<?php

declare(strict_types=1);

namespace Codance\Ui\Pages;

use Adw;
use Closure;
use Codance\Library\Artwork;
use Codance\Library\Library;
use Codance\Ui\AlbumCover;
use Codance\Ui\CountFormatter;
use Codance\Ui\SongList;
use Gtk;

/** One album, one artist or one mix: its summary, the play buttons and the songs. */
final class Collection
{
    public function __construct(
        private array $tracks,
        private Adw\WindowTitle $heading,
        private SongList $songs,
        private Closure $select
    ) {}

    public function build(Gtk\Box $body, array $ids, bool $isArtist) : void
    {
        if (! $isArtist) {
            // Stable sorting keeps the library order for ties and unnumbered songs.
            $position = fn (int $id) => [
                $this->tracks[$id]['disc_number'] ?? 1,
                $this->tracks[$id]['track_number'] ?? PHP_INT_MAX
            ];
            usort($ids, static fn (int $a, int $b) => $position($a) <=> $position($b));
        }

        $t = $this->tracks[$ids[0]];

        $summary = new Gtk\Box(Gtk\Orientation::VERTICAL, 12);
        $summary->setMarginStart(8);
        $summary->setMarginEnd(8);
        $summary->setMarginTop(8);
        $summary->setMarginBottom(8);
        $cover = $isArtist ? $t['cover'] : Artwork::forAlbum($this->tracks, $ids);
        $summary->append(new AlbumCover($cover, 184));

        $meta = new Gtk\Box(Gtk\Orientation::VERTICAL, 12);
        $meta->setHalign(Gtk\Align::CENTER);
        $this->heading->setSubtitle(
            ($isArtist ? 'Artist collection' : Library::albumCredit($t, count($ids))) . ' · ' . CountFormatter::format(count($ids), 'song')
        );

        $actions = new Gtk\Box(Gtk\Orientation::HORIZONTAL, 8);
        $play = new Gtk\Button('Play all');
        $play->addCssClass('suggested-action');
        $play->addCssClass('pill');
        $play->connect('clicked', fn () => ($this->select)($ids[0], $ids));
        $actions->append($play);

        $shuffle = new Gtk\Button('Shuffle');
        $shuffle->addCssClass('pill');
        $shuffle->connect('clicked', function () use ($ids) {
            shuffle($ids);
            ($this->select)($ids[0], $ids);
        });
        $actions->append($shuffle);

        $meta->append($actions);
        $summary->append($meta);
        $body->append($summary);

        $this->songs->append($body, $ids);
    }
}
