<?php

declare(strict_types=1);

namespace Codance\Ui;

use Adw;
use Closure;
use Codance\Library\Library;
use Codance\Playback\Favorites;
use Codance\Playback\Queue;
use Gtk;
use WeakReference;

/** Builds the song rows (stars, options menu and playing indicator) shown by every list page. */
final class SongList
{
    private array $indicators = [];

    public function __construct(
        private array $tracks,
        private Favorites $favorites,
        private Queue $queue,
        private Closure $loaded,
        private Closure $page,
        private Closure $open,
        private Closure $select,
        private Closure $notice,
        private ?Closure $queueChanged = null
    ) {}

    public function reset() : void
    {
        $this->indicators = [];
    }

    /** Shows the playing indicator on the current track only. */
    public function refresh() : void
    {
        foreach ($this->indicators as $id => $image) {
            $image->setVisible($this->queue->current() === $id && ($this->loaded)());
        }
    }

    public function append(Gtk\Box $body, array $ids) : void
    {
        $this->indicators = [];

        if (! $ids) {
            $body->append(new Adw\StatusPage([
                'title' => 'No songs here yet',
                'icon-name' => 'audio-x-generic-symbolic'
            ]));
            return;
        }

        $list = new Gtk\ListBox();
        $list->addCssClass('boxed-list');
        $list->setSelectionMode(Gtk\SelectionMode::NONE);
        $list->connect('row-activated', fn ($list, $row) => ($this->select)($ids[$row->getIndex()], $ids));

        foreach ($ids as $id) {
            $track = $this->tracks[$id];

            $row = new Adw\ActionRow();
            $row->use_markup = false;
            $row->setTitle($track['title']);
            $row->setSubtitle($track['artist'] . '  ·  ' . $track['album']);
            $row->title_lines = $row->subtitle_lines = 1;
            $row->setActivatable(true);
            $row->addPrefix(new AlbumCover($track['cover'], 40));

            $indicator = new Gtk\Image('audio-volume-high-symbolic');
            $indicator->addCssClass('accent');
            $indicator->setVisible($id === $this->queue->current() && ($this->loaded)());
            $this->indicators[$id] = $indicator;
            $row->addSuffix($indicator);

            $star = new Gtk\ToggleButton();
            $star->setValign(Gtk\Align::CENTER);
            $star->addCssClass('flat');
            $star->addCssClass('circular');
            $star->setTooltipText('Favorite');
            $star->setActive($this->favorites->has($id));
            $star->setIconName($star->getActive() ? 'starred-symbolic' : 'non-starred-symbolic');

            $star->connect('toggled', function ($star) use ($id) {
                $this->favorites->set($id, $star->getActive());
                $star->setIconName($star->getActive() ? 'starred-symbolic' : 'non-starred-symbolic');

                if (($this->page)() === 'Favorites') {
                    ($this->open)('Favorites', null, false);
                }
            });

            $row->addSuffix($star);
            $row->addSuffix($this->songMenu($id));
            $list->append($row);
        }

        $body->append($list);
    }

    public function showCollection(int $id, bool $artist) : void
    {
        $track = $this->tracks[$id];
        if ($artist) {
            $this->showArtist(Library::artists($track)[0]);
            return;
        }

        $key = Library::albumKey($track);
        $matches = array_filter($this->tracks, fn ($song) => Library::albumKey($song) === $key);
        ($this->open)($track['album'], array_keys($matches), true, false);
    }

    private function showArtist(string $name) : void
    {
        ($this->open)($name, Library::artistTracks($this->tracks, $name), true, true);
    }

    private function songMenu(int $id) : Gtk\MenuButton
    {
        $menu = new Gtk\MenuButton();
        $menu->setValign(Gtk\Align::CENTER);
        $menu->setIconName('view-more-symbolic');
        $menu->setTooltipText('Song options');
        $menu->addCssClass('flat');

        $popup = new Gtk\Popover();
        $options = new Gtk\Box(Gtk\Orientation::VERTICAL, 2);
        $popup->setChild($options);
        $menu->setPopover($popup);

        $actions = [
            'Play next' => function () use ($id) {
                if (! $this->queue->playNext($id)) {
                    ($this->notice)('This song is already selected');
                    return;
                }

                $this->queueChanged?->__invoke();
                ($this->notice)('Playing next: ' . $this->tracks[$id]['title']);

                if (($this->page)() === 'Play queue') {
                    ($this->open)('Play queue', null, false);
                }
            },
            'Show album' => fn () => $this->showCollection($id, false),
        ];
        $artists = Library::artists($this->tracks[$id]);
        foreach ($artists as $artist) {
            $label = count($artists) > 1 ? 'Show ' . $artist : 'Show artist';
            $actions[$label] = fn () => $this->showArtist($artist);
        }

        if (($this->page)() === 'Play queue' && $id !== $this->queue->current()) {
            $actions['Remove from queue'] = function () use ($id) {
                if ($id === $this->queue->current()) {
                    ($this->notice)('This song is already selected');
                    return;
                }

                $this->queue->remove($id);
                $this->queueChanged?->__invoke();
                ($this->open)('Play queue', null, false);
            };
        }

        $actions['Play now'] = function () use ($id) {
            $this->queue->playNow($id);
            ($this->select)($id, $this->queue->ids());
        };
        $actions['Add to queue'] = function () use ($id) {
            if (! $this->queue->append($id)) {
                ($this->notice)('This song is already selected');
                return;
            }
            $this->queueChanged?->__invoke();
            ($this->notice)('Queued: ' . $this->tracks[$id]['title']);
            if (($this->page)() === 'Play queue') {
                ($this->open)('Play queue', null, false);
            }
        };

        $weak = WeakReference::create($popup);

        foreach ($actions as $title => $action) {
            $button = new Gtk\Button();
            $button->setChild(new EllipsizedLabel($title));
            $button->addCssClass('flat');
            $button->connect('clicked', function () use ($weak, $action) {
                $weak->get()?->popdown();
                $action();
            });
            $options->append($button);
        }

        return $menu;
    }
}
