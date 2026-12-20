<?php

declare(strict_types=1);

namespace Codance\Ui\Pages;

use Codance\Ui\SongList;
use Gtk;

/** Live search over titles, artists and albums. */
final class Search
{
    public function __construct(private array $tracks, private SongList $songs, public string $query = '') {}

    public function build(Gtk\Box $body) : void
    {
        $entry = new Gtk\SearchEntry();
        $entry->placeholder_text = 'Songs, artists or albums';
        $body->append($entry);

        $results = new Gtk\Box(Gtk\Orientation::VERTICAL);
        $body->append($results);

        $entry->setText($this->query);
        $render = function ($entry) use ($results) {
            while ($child = $results->getFirstChild()) {
                $results->remove($child);
            }

            $this->query = $entry->getText();
            $q = trim($this->query);
            $find = function_exists('mb_stripos') ? 'mb_stripos' : 'stripos';
            $matches = array_filter($this->tracks, fn ($t) =>
                false !== $find($t['title'] . ' ' . $t['artist'] . ' ' . $t['album'], $q)
                || false !== $find($t['album_artist'] ?? '', $q));

            if (! $matches && '' !== $q) {
                $results->append(new \Adw\StatusPage(['title' => 'No Results Found', 'icon-name' => 'system-search-symbolic']));
                return;
            }
            $this->songs->append($results, array_keys($matches));
        };
        $entry->connect('search-changed', $render);
        $render($entry);
        $entry->grabFocus();
    }
}
