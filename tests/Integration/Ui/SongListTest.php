<?php

declare(strict_types=1);

namespace Codance\Tests\Integration\Ui;

use Codance\Library\Library;
use Codance\Playback\Favorites;
use Codance\Playback\Queue;
use Codance\Ui\SongList;
use Gtk;
use PHPUnit\Framework\TestCase;

final class SongListTest extends TestCase
{
    public function testRowsMenusAndStaleQueueActions() : void
    {
        self::assertTrue(\Adw\init());
        $tracks = Library::demo();
        $tracks[2]['album_artist'] = $tracks[2]['artist'];
        $tracks[2]['artist'] = 'Sunroom, Guest';
        $queue = new Queue([0, 1, 2]);
        $favorites = new Favorites();
        $page = 'Play queue';
        $events = [];
        $record = static function (...$args) use (&$events) {
            $events[] = $args;
        };

        $loaded = true;
        $songs = new SongList(
            $tracks,
            $favorites,
            $queue,
            static function () use (&$loaded) : bool {
                return $loaded;
            },
            static function () use (&$page) {
                return $page;
            },
            $record,
            $record,
            $record
        );
        $body = new Gtk\Box();
        $songs->append($body, [2, 1, 0]);
        $list = $body->getFirstChild();
        $row = $list->getFirstChild();
        $indicators = [];
        for ($item = $row; $item; $item = $item->getNextSibling()) {
            $indicator = $this->find($item, Gtk\Image::class, 'accent');
            self::assertInstanceOf(Gtk\Image::class, $indicator);
            $indicators[] = $indicator;
        }
        $visibility = static fn () => array_map(static fn ($image) => $image->getVisible(), $indicators);
        self::assertSame([false, false, true], $visibility());

        $list->emit('row-activated', $row);
        self::assertSame([2, [2, 1, 0]], array_pop($events));

        $star = $this->find($row, Gtk\ToggleButton::class);
        $page = 'Favorites';
        $star->setActive(true);
        self::assertTrue($favorites->has(2));
        self::assertSame(['Favorites', null, false], array_pop($events));

        $page = 'Play queue';
        $next = $this->find($row, Gtk\MenuButton::class)->getPopover()->getChild()->getFirstChild();
        $next->emit('clicked');
        self::assertSame([0, 2, 1], $queue->ids());
        self::assertSame(['Play queue', null, false], array_pop($events));

        $album = $next->getNextSibling();
        $album->emit('clicked');
        self::assertSame(['Amber Coast', [0, 1, 2], true, false], array_pop($events));

        $artist = $album->getNextSibling();
        $artist->emit('clicked');
        self::assertSame(['Sunroom', [0, 1, 2, 12, 13, 14], true, true], array_pop($events));
        $guest = $artist->getNextSibling();
        $guest->emit('clicked');
        self::assertSame(['Guest', [2], true, true], array_pop($events));
        $remove = $guest->getNextSibling();
        $queue->step(1);
        $songs->refresh();
        self::assertSame([true, false, false], $visibility());

        $loaded = false;
        $songs->refresh();
        self::assertSame([false, false, false], $visibility());

        foreach ([$remove, $next] as $button) {
            $button->emit('clicked');
            self::assertSame(['This song is already selected'], array_pop($events));
            self::assertSame([0, 2, 1], $queue->ids());
        }

        $queue->step(-1);
        $remove->emit('clicked');
        self::assertSame([0, 1], $queue->ids());
        $playNow = $remove->getNextSibling();
        $playNow->emit('clicked');
        self::assertSame([2, [0, 2, 1]], array_pop($events));
        self::assertSame(2, $queue->current());
        $songs->reset();
        $songs->append($body, []);
        self::assertInstanceOf(\Adw\StatusPage::class, $list->getNextSibling());
    }

    private function find(Gtk\Widget $parent, string $type, ?string $cssClass = null) : ?Gtk\Widget
    {
        for ($child = $parent->getFirstChild(); $child; $child = $child->getNextSibling()) {
            if ($child instanceof $type && (null === $cssClass || $child->hasCssClass($cssClass))) {
                return $child;
            }

            if ($match = $this->find($child, $type, $cssClass)) {
                return $match;
            }
        }

        return null;
    }
}
