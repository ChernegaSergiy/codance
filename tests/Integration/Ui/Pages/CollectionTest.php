<?php

declare(strict_types=1);

namespace Codance\Tests\Integration\Ui\Pages;

use Codance\Library\Library;
use Codance\Playback\Favorites;
use Codance\Playback\Queue;
use Codance\Ui\Pages\Collection;
use Codance\Ui\SongList;
use Gtk;
use PHPUnit\Framework\TestCase;

final class CollectionTest extends TestCase
{
    public function testSelfTitledAlbumAndArtistHaveDifferentSubtitles() : void
    {
        self::assertTrue(\Adw\init());
        $tracks = Library::demo();
        $tracks[2]['album_artist'] = $tracks[1]['artist'] = $tracks[0]['artist'] = $tracks[0]['album'];
        $tracks[2]['artist'] = 'Amber Coast, Guest';
        $tracks[0]['disc_number'] = 2;
        $tracks[0]['track_number'] = 1;
        $tracks[1]['track_number'] = 10;
        $tracks[2]['track_number'] = 2;
        $noop = static fn () => null;
        $songs = new SongList(
            $tracks,
            new Favorites(),
            new Queue(array_keys($tracks)),
            static fn () => false,
            static fn () => 'Songs',
            $noop,
            $noop,
            $noop
        );

        $heading = new \Adw\WindowTitle();
        $selection = [];
        $collection = new Collection($tracks, $heading, $songs, static function ($id, $ids) use (&$selection) {
            $selection = [$id, $ids];
        });

        $body = new Gtk\Box();
        $collection->build($body, [0, 1, 2], false);
        self::assertSame('Amber Coast · 3 songs', $heading->getSubtitle());

        $meta = $body->getFirstChild()->getFirstChild()->getNextSibling();
        $play = $meta->getFirstChild()->getFirstChild();
        $play->emit('clicked');
        self::assertSame([2, [2, 1, 0]], $selection);

        $selection = [];
        // Seed 42 makes shuffle change the order of these three tracks.
        mt_srand(42);
        try {
            $play->getNextSibling()->emit('clicked');
        } finally {
            mt_srand();
        }
        self::assertSame($selection[1][0], $selection[0]);
        self::assertEqualsCanonicalizing([0, 1, 2], $selection[1]);
        self::assertNotSame([2, 1, 0], $selection[1]);

        $collection->build(new Gtk\Box(), [2], false);
        self::assertSame('Amber Coast, Guest · 1 song', $heading->getSubtitle());
        $collection->build(new Gtk\Box(), [0], true);
        self::assertSame('Artist collection · 1 song', $heading->getSubtitle());
    }
}
