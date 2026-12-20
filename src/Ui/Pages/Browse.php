<?php

declare(strict_types=1);

namespace Codance\Ui\Pages;

use Adw;
use Closure;
use Codance\Library\Artwork;
use Codance\Library\Library;
use Codance\Ui\AlbumCover;
use Codance\Ui\CountFormatter;
use Codance\Ui\EllipsizedLabel;
use Gtk;

/** The album and artist grids. */
final class Browse
{
    public function __construct(private array $tracks, private Adw\WindowTitle $heading, private Closure $open) {}

    public function build(Gtk\Box $body, string $name) : void
    {
        $groups = [];

        foreach ($this->tracks as $id => $t) {
            $keys = 'Albums' === $name ? [Library::albumKey($t)] : Library::artists($t);
            foreach ($keys as $key) {
                $groups[$key][] = $id;
            }
        }

        $this->heading->setSubtitle(CountFormatter::format(count($groups), 'Albums' === $name ? 'album' : 'artist')
            . ' · ' . CountFormatter::format(count($this->tracks), 'song'));

        $flow = new Gtk\FlowBox();
        $flow->setSelectionMode(Gtk\SelectionMode::NONE);
        $flow->setHomogeneous(true);
        $flow->setMinChildrenPerLine(1);
        $flow->setMaxChildrenPerLine(5);
        $flow->setRowSpacing(16);
        $flow->setColumnSpacing(8);
        $body->append($flow);

        foreach ($groups as $key => $group) {
            $t = $this->tracks[$group[0]];
            $title = 'Albums' === $name ? $t['album'] : (string) $key;

            $card = new Gtk\Box(Gtk\Orientation::VERTICAL, 4);
            $cover = 'Albums' === $name ? Artwork::forAlbum($this->tracks, $group) : $t['cover'];
            $card->append(new AlbumCover($cover, 156));

            $caption = new EllipsizedLabel($title, 'heading');
            $caption->setMarginTop(5);
            $caption->setXalign(0.5);
            $card->append($caption);

            $subtitle = new EllipsizedLabel('Albums' === $name ? Library::albumCredit($t, count($group)) : CountFormatter::format(count($group), 'song'), 'dim-label');
            $subtitle->setXalign(0.5);
            $card->append($subtitle);

            $button = new Gtk\Button();
            $button->setChild($card);
            $button->addCssClass('flat');
            $button->connect('clicked', fn () => ($this->open)($title, $group, isArtist: 'Artists' === $name));
            $flow->append($button);
        }
    }
}
