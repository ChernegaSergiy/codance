<?php

declare(strict_types=1);

namespace Codance\Tests\Integration\Ui\Pages;

use Codance\Library\Library;
use Codance\Playback\Favorites;
use Codance\Playback\Queue;
use Codance\Ui\Pages\Search;
use Codance\Ui\SongList;
use Gtk;
use PHPUnit\Framework\TestCase;

final class SearchTest extends TestCase
{
    public function testSearchReplacesResultsAndRestoresAllSongs() : void
    {
        self::assertTrue(\Adw\init());
        $tracks = Library::demo();
        $tracks[0]['album_artist'] = 'Various Artists';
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

        $body = new Gtk\Box();
        $search = new Search($tracks, $songs);
        $search->build($body);
        $entry = $body->getFirstChild();
        $results = $entry->getNextSibling();

        foreach ([' tidal GLASS ' => 1, 'Amber Coast' => 3, 'Sunroom' => 6, 'Various Artists' => 1, '' => 24] as $query => $expected) {
            $entry->setText($query);
            $entry->emit('search-changed');
            $rows = 0;
            for ($row = $results->getFirstChild()->getFirstChild(); $row; $row = $row->getNextSibling()) {
                ++$rows;
            }
            self::assertSame($expected, $rows, $query);
        }

        $entry->setText('Tidal Glass');
        $entry->emit('search-changed');
        $returned = new Gtk\Box();
        $search->build($returned);
        self::assertSame('Tidal Glass', $returned->getFirstChild()->getText());
        self::assertNull($returned->getFirstChild()->getNextSibling()->getFirstChild()->getFirstChild()->getNextSibling());
        $entry->setText('No matching track');
        $entry->emit('search-changed');
        self::assertInstanceOf(\Adw\StatusPage::class, $results->getFirstChild());
    }
}
