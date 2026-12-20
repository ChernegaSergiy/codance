<?php

declare(strict_types=1);

namespace Codance\Tests\Integration\Ui\Pages;

use Codance\Ui\Pages\Browse;
use Gtk;
use PHPUnit\Framework\TestCase;

final class BrowseTest extends TestCase
{
    public function testAlbumKeysAndArtistNavigation() : void
    {
        self::assertTrue(\Adw\init());
        $tracks = [
            ['artist' => "A\nB", 'album' => 'C', 'cover' => 0],
            ['artist' => 'A', 'album' => "B\nC", 'cover' => 1],
            ['artist' => "A\nB", 'album' => 'D', 'cover' => 2],
            ['artist' => "A\nB, Guest", 'album_artist' => "A\nB", 'album' => 'C', 'cover' => 0],
        ];
        $heading = new \Adw\WindowTitle();
        $selection = [];
        $browse = new Browse($tracks, $heading, static function ($title, $ids, $isArtist) use (&$selection) {
            $selection = [$title, $ids, $isArtist];
        });

        $body = new Gtk\Box();
        $browse->build($body, 'Albums');
        self::assertSame('3 albums · 4 songs', $heading->getSubtitle());
        $cards = $this->cardButtons($body);
        self::assertCount(3, $cards);
        $cards[0]->emit('clicked');
        self::assertSame(['C', [0, 3], false], $selection);

        $body = new Gtk\Box();
        $browse->build($body, 'Artists');
        self::assertSame('3 artists · 4 songs', $heading->getSubtitle());
        $cards = $this->cardButtons($body);
        self::assertCount(3, $cards);
        $cards[0]->emit('clicked');
        self::assertSame(["A\nB", [0, 2, 3], true], $selection);
        $cards[2]->emit('clicked');
        self::assertSame(['Guest', [3], true], $selection);
    }

    private function cardButtons(Gtk\Widget $parent) : array
    {
        $buttons = [];
        for ($child = $parent->getFirstChild(); $child; $child = $child->getNextSibling()) {
            if ($child instanceof Gtk\Button) {
                $buttons[] = $child;
            } else {
                array_push($buttons, ...$this->cardButtons($child));
            }
        }

        return $buttons;
    }
}
