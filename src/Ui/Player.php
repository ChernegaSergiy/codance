<?php

declare(strict_types=1);

namespace Codance\Ui;

use Adw;
use Codance\Audio\Audio;
use Codance\Audio\DemoAudio;
use Codance\Desktop\Mpris;
use Codance\Library\Index;
use Codance\Library\Library;
use Codance\Library\ScanProcess;
use Codance\Playback\Favorites;
use Codance\Playback\Queue;
use Codance\Playback\Session;
use Codance\Ui\Pages\Browse;
use Codance\Ui\Pages\Collection;
use Codance\Ui\Pages\Search;
use FFI;
use Gtk;
use Throwable;

class Player
{
    private Adw\ToolbarView $view;
    private Adw\OverlaySplitView $split;

    private SongList $songs;
    private Browse $browse;
    private Collection $collection;
    private Search $search;

    private Adw\WindowTitle $heading;
    private Sidebar $sidebar;
    private Adw\Breakpoint $compact;

    private array $history = [];
    private Gtk\Button $back;
    private Gtk\Button $searchButton;

    private Favorites $favorites;
    private Queue $queue;

    private bool $demo;
    private ?Session $session = null;
    private float $resume = 0;
    private float $initialVolume = 0.65;
    private int $lastSave = 0;
    private bool $resumeAfterScan = false;

    public function __construct(
        private Adw\ApplicationWindow $window,
        private array $tracks,
        private ?Index $index = null
    ) {
        $this->demo = $tracks && null === reset($tracks)['path'];
        $this->session = $this->demo ? null : $index?->session();
        $state = $this->session?->restore($tracks);
        $this->queue = new Queue(array_keys($tracks));
        if ($state) {
            $this->queue->play($state['current'], $state['queue']);
            $this->resume = $state['seconds'];
            $this->initialVolume = $state['volume'];
            $this->repeat = $state['repeat'];
        }
        $this->favorites = $this->demo ? new Favorites([0, 4, 6, 12, 19]) : ($index?->favorites() ?? new Favorites());

        $this->split = new Adw\OverlaySplitView();
        $this->split->setMinSidebarWidth(210);
        $this->split->setMaxSidebarWidth(220);

        $this->view = new Adw\ToolbarView();
        $header = new Adw\HeaderBar();
        $this->heading = new Adw\WindowTitle();

        $this->bindTracks($tracks);

        $header->setTitleWidget($this->heading);
        $header->packStart(new IconButton('sidebar-show', 'Toggle sidebar', fn () =>
            $this->split->setShowSidebar(! $this->split->getShowSidebar())));

        $header->packStart($this->back = new IconButton('go-previous', 'Back', function () {
            if ($this->history) {
                $this->open(...array_pop($this->history), remember: false);
            }
        }));

        $header->packEnd(new IconButton(
            'help-about',
            'About Codance',
            fn () => (new AboutDialog())->present($this->window)
        ));
        $this->searchButton = new IconButton('system-search', 'Search', fn () => $this->open('Search'));
        $header->packEnd($this->searchButton);
        $this->updateNavigation();

        if ($index) {
            $header->packEnd(new IconButton('folder-open', 'Music folders', $this->folders(...)));
        }

        $this->view->addTopBar($header);
        $this->scanBanner = new Adw\Banner();
        $this->scanBanner->setButtonLabel('Cancel');
        $this->scanBanner->connect('button-clicked', function () {
            $this->cancelScan();
            if ($this->index && ! $this->demo) {
                $saved = $this->index->tracks();
                if ($saved !== $this->tracks) {
                    $this->replaceTracks($saved, false);
                }
            }
        });
        $this->view->addTopBar($this->scanBanner);
        $this->split->setContent($this->view);

        $window->setSizeRequest(380, 440);
        $this->compact = new Adw\Breakpoint('max-width: 800px');
        $this->compact->addSetter($this->split, 'collapsed', true);

        $this->setupAudio();
        $window->addBreakpoint($this->compact);
        $this->open(...($state['location'] ?? ['Albums']));
    }

    private function saveSession(bool $selected = false) : void
    {
        if (! $this->session || $this->demo || ! $this->tracks) {
            return;
        }
        try {
            if ($this->audio?->loaded()) {
                $this->resume = $this->audio->elapsed;
            }
            $this->session->save(
                $this->queue,
                $this->tracks[$this->queue->current()],
                $this->resume,
                $this->volume->getValue(),
                $this->repeat,
                $this->location,
                $selected
            );
            $this->lastSave = hrtime(true);
        } catch (Throwable $error) {
            $this->notice('Cannot save playback. ' . $error->getMessage());
        }
    }

    private function updateNavigation() : void
    {
        $this->sidebar = new Sidebar($this->open(...), $this->demo);
        $this->split->setSidebar($this->sidebar->view());
        $this->sidebar->view()->content->setSensitive((bool) $this->tracks);
        $this->searchButton->setVisible((bool) $this->tracks);
        $this->back->setVisible((bool) $this->tracks);
    }

    private function bindTracks(array $tracks) : void
    {
        $this->songs = new SongList(
            $tracks,
            $this->favorites,
            $this->queue,
            fn () : bool => (bool) $this->audio?->loaded(),
            fn () => $this->location[0],
            $this->open(...),
            $this->select(...),
            $this->notice(...),
            fn () => $this->saveSession()
        );

        $this->browse = new Browse($tracks, $this->heading, $this->open(...));
        $this->search = new Search($tracks, $this->songs, $this->search->query ?? '');
        $this->collection = new Collection($tracks, $this->heading, $this->songs, $this->select(...));
    }

    private function folders() : void
    {
        (new LibraryDialog($this->index->sources, $this->rescan(...), $this->window))->present($this->window);
    }

    private Adw\Banner $scanBanner;
    private ?ScanProcess $scan = null;
    private ?FFI $glib = null;
    private int $scanTimer = 0;
    private ?\Closure $scanCallback = null;

    public function rescan(?string $folder = null) : void
    {
        $this->cancelScan();
        try {
            $this->glib ??= FFI::cdef(<<<'C'
                unsigned int g_timeout_add(unsigned int, int (*)(void *), void *);
                int g_source_remove(unsigned int);
                C, 'libglib-2.0.so.0');
            $this->scan = new ScanProcess($this->index, $folder);
            if (! $this->tracks) {
                $this->view->setContent(new Adw\StatusPage([
                    'title' => 'Looking for music…',
                    'icon-name' => 'folder-music-symbolic'
                ]));
            }
            $this->scanBanner->setTitle('Scanning music folders…');
            $this->scanBanner->setRevealed(true);
            $this->scanCallback = $this->pollScan(...);
            $this->scanTimer = $this->glib->g_timeout_add(60, $this->scanCallback, null);
        } catch (Throwable $error) {
            $this->cancelScan();
            $this->notice('Cannot start scanning. ' . $error->getMessage());
        }
    }

    private function cancelScan() : void
    {
        if ($this->scanTimer) {
            $this->glib->g_source_remove($this->scanTimer);
            $this->scanTimer = 0;
        }
        $this->resumeAfterScan = false;
        if ($this->scan && ! $this->tracks) {
            $this->emptyLibrary();
        }
        $this->scan?->cancel();
        $this->scan = null;
        $this->scanBanner->setRevealed(false);
    }

    private function pollScan() : int
    {
        try {
            $result = $this->scan->poll(function ($folder, $folders, $done, $total) {
                $label = $folders > 1 ? "Folder $folder of $folders" : 'Scanning music';
                $this->scanBanner->setTitle($total ? "$label · $done of $total tracks" : "{$label}…");
            });
            if (null === $result) {
                return 1;
            }

            [$tracks, $offline] = $result;
            $tracks = $this->index?->tracks() ?? $tracks;
            if ($tracks !== $this->tracks || $this->demo) {
                $this->replaceTracks($tracks, false);
            }
            if ($this->resumeAfterScan && $this->tracks) {
                $this->resumeAfterScan = false;
                $this->start($this->resume);
            }
            if ($offline) {
                $this->notice("Unavailable music folders: $offline");
            } elseif (! $tracks && ! $this->index) {
                $this->notice('No audio files found.');
            }
        } catch (Throwable $error) {
            $this->notice('Cannot scan music. ' . $error->getMessage());
        }

        $this->scanTimer = 0;
        $this->cancelScan();
        return 0;
    }

    private function replaceTracks(array $tracks, bool $demo) : void
    {
        $this->saveSession();
        $current = $this->queue->current();
        $state = $demo ? null : $this->session?->restore($tracks);
        $queue = new Queue(array_keys($tracks));
        if ($state) {
            $queue->play($state['current'], $state['queue']);
        }
        if ($this->demo !== $demo || ! isset($tracks[$current]) || $current !== $queue->current()
            || ($tracks[$current]['fingerprint'] ?? null) !== ($this->tracks[$current]['fingerprint'] ?? null)) {
            $this->audio?->stop();
        }
        $this->resume = $state['seconds'] ?? 0.0;
        if (! $demo && $this->index) {
            $this->favorites = $this->index->favorites();
        } elseif ($this->demo !== $demo) {
            $this->favorites = new Favorites();
        }
        $this->demo = $demo;
        $this->queue = $queue;
        $this->tracks = $tracks;
        $this->updateNavigation();
        $this->bindTracks($tracks);
        $this->history = [];
        $this->location = [];
        $this->open(...($state['location'] ?? ['Albums']));
        $this->refresh();
    }

    private function emptyLibrary() : void
    {
        $page = new Adw\StatusPage();
        $page->setIconName('folder-music-symbolic');
        $page->setTitle('No Music Yet');
        if (! $this->index) {
            $page->setDescription('Open a folder containing music files.');
            $this->view->setContent($page);
            $this->footer->setVisible(false);
            return;
        }
        $page->setDescription('Add a music folder or try the demo albums.');
        $actions = new Gtk\Box(Gtk\Orientation::VERTICAL, 8);
        $actions->setHalign(Gtk\Align::CENTER);
        $add = new Gtk\Button('Add Music Folder');
        $add->addCssClass('suggested-action');
        $add->addCssClass('pill');
        $add->connect('clicked', $this->folders(...));
        $actions->append($add);
        $demo = new Gtk\Button('Try Demo');
        $demo->addCssClass('pill');
        $demo->connect('clicked', function () {
            $this->cancelScan();
            $this->replaceTracks(Library::demo(), true);
        });
        $actions->append($demo);
        $page->setChild($actions);
        $this->view->setContent($page);
        $this->footer->setVisible(false);
    }

    private array $location = [];

    private function open(string $name, ?array $ids = null, bool $remember = true, bool $isArtist = false) : void
    {
        if (! $this->tracks) {
            $this->heading->setTitle('Music Library');
            $this->heading->setSubtitle('');
            $this->back->setSensitive(false);
            $this->emptyLibrary();
            return;
        }

        if ($isArtist && $ids) {
            // Older sessions stored the full credit as a single artist.
            $first = $this->tracks[$ids[0]];
            if ($name === $first['artist']) {
                $name = Library::artists($first)[0];
            }
            $ids = Library::artistTracks($this->tracks, $name);
            if (! $ids) {
                $name = 'Artists';
                $ids = null;
                $isArtist = false;
            }
        } elseif ($ids) {
            $key = Library::albumKey($this->tracks[$ids[0]]);
            $ids = array_keys(array_filter($this->tracks, fn ($song) => Library::albumKey($song) === $key));
            $name = $this->tracks[$ids[0]]['album'];
        }

        $location = [$name, $ids, 'isArtist' => $isArtist];

        if ($remember && $this->location && $this->location !== $location) {
            $this->history[] = $this->location;

            if (count($this->history) > 20) {
                array_shift($this->history);
            }
        }

        $this->location = $location;
        $this->saveSession();
        $this->back->setSensitive((bool)$this->history);
        $this->sidebar->select($name);

        if ($this->split->getCollapsed()) {
            $this->split->setShowSidebar(false);
        }

        $this->heading->setTitle($name);
        $this->heading->setSubtitle('');

        if ($parent = $this->full->getParent()) {
            $parent->remove($this->full);
        }
        $this->songs->reset();

        $body = new Gtk\Box(Gtk\Orientation::VERTICAL, 12);
        $body->setMarginStart(24);
        $body->setMarginEnd(24);
        $body->setMarginBottom(24);
        $body->setMarginTop(12);

        $clamp = new Adw\Clamp();
        $clamp->setMaximumSize(1040);
        $clamp->tightening_threshold = 960;
        $clamp->setChild($body);

        $scroll = new Gtk\ScrolledWindow();
        $scroll->setChild($clamp);
        $scroll->setPolicy(Gtk\PolicyType::NEVER, Gtk\PolicyType::AUTOMATIC);
        $scroll->setVexpand(true);
        $this->view->setContent($scroll);
        $this->footer->setVisible('Now playing' !== $name || null !== $ids);

        if ('Now playing' === $name && null === $ids) {
            $this->full->setFavorite($this->favorites->has($this->queue->current()));
            $clamp->setMaximumSize(510);
            $clamp->tightening_threshold = 460;
            $body->append($this->full);
        } elseif (null !== $ids) {
            $this->collection->build($body, $ids, $isArtist);
        } elseif ('Search' === $name) {
            $this->search->build($body);
        } elseif ('Albums' === $name || 'Artists' === $name) {
            $this->browse->build($body, $name);
        } else {
            $ids = match ($name) {
                'Play queue' => $this->queue->ids(),
                'Favorites' => $this->favorites->among(array_keys($this->tracks)),
                'Slow mornings' => array_keys(array_filter(
                    $this->tracks,
                    fn ($id) => 0 === $id % 2,
                    ARRAY_FILTER_USE_KEY
                )),
                'Late nights' => array_keys(array_filter(
                    $this->tracks,
                    fn ($id) => 1 === $id % 2,
                    ARRAY_FILTER_USE_KEY
                )),
                default => array_keys($this->tracks)
            };

            if ('Play queue' === $name && end($ids) !== $this->queue->current()) {
                $clear = new Gtk\Button('Clear upcoming');
                $clear->setHalign(Gtk\Align::END);
                $clear->connect('clicked', function () {
                    $this->queue->clearUpcoming();
                    $this->open('Play queue', null, false);
                });
                $body->append($clear);
            }
            $this->songs->append($body, $ids);
        }
    }

    private ?Mpris $media = null;

    public function enableMediaControls() : void
    {
        if (! $this->audio || ! getenv('DBUS_SESSION_BUS_ADDRESS')) {
            return;
        }
        try {
            $this->media = new Mpris($this->mediaCommand(...));
            $this->update();
        } catch (Throwable $error) {
            $this->media?->close();
            $this->media = null;
            error_log('MPRIS unavailable: ' . $error->getMessage());
        }
    }

    private function mediaCommand(string $action, float $value) : void
    {
        if ('Raise' === $action) {
            $this->window->present();
        } elseif ('Quit' === $action) {
            $this->window->close();
        } elseif ('Volume' === $action) {
            $this->volume->setValue(max(0, min(1, $value)));
        } elseif ($this->tracks && $this->audio) {
            switch ($action) {
                case 'Play':
                case 'Pause':
                case 'PlayPause':
                    if ('PlayPause' === $action || ('Play' === $action) !== $this->audio->playing) {
                        $this->command('toggle');
                    }
                    break;
                case 'Stop':
                    $this->audio->stop();
                    $this->resume = 0;
                    $this->resumeAfterScan = false;
                    $this->saveSession();
                    $this->refresh();
                    break;
                case 'Previous':
                case 'Next':
                    $this->command(strtolower($action));
                    break;
                case 'Seek':
                case 'SetPosition':
                    if ('Seek' === $action) {
                        $value = max(0, $this->audio->elapsed + $value);
                    }
                    if ($this->audio->length > 0 && $value >= 0 && $value <= $this->audio->length) {
                        $this->command('seek', $value / $this->audio->length);
                    } elseif ('Seek' === $action && $value > $this->audio->length) {
                        $this->command('next');
                    }
                    break;
            }
        }
    }

    private ?Audio $audio = null;
    private Transport $dock;
    private Transport $full;
    private Gtk\Box $footer;
    private Gtk\Adjustment $volume;
    private Adw\ToastOverlay $notices;
    private bool $repeat = false;

    private function setupAudio() : void
    {
        $this->notices = new Adw\ToastOverlay();
        $root = new Adw\ToolbarView();
        $root->setContent($this->split);
        $this->notices->setChild($root);
        $this->window->setContent($this->notices);

        $this->volume = new Gtk\Adjustment([
            'upper' => 1,
            'value' => $this->initialVolume,
            'step-increment' => 0.05,
            'page-increment' => 0.1
        ]);

        $this->volume->connect('value-changed', function ($range) {
            $this->audio?->volume($range->getValue());
            $this->saveSession();
            $this->update();
        });

        $this->dock = new Transport(false, $this->command(...), $this->volume, $this->compact);
        $this->full = new Transport(true, $this->command(...), $this->volume, $this->compact);

        $this->footer = new Gtk\Box(Gtk\Orientation::VERTICAL);
        $this->footer->append(new Gtk\Separator());
        $this->footer->append($this->dock);
        $root->addBottomBar($this->footer);

        try {
            $this->audio = new Audio();
            $this->audio->volume($this->initialVolume);

            $this->audio->watch(function ($ended, $error) {
                if ($error) {
                    $this->notice($error);
                    $this->refresh();
                    return;
                }

                if ($this->audio->playing && hrtime(true) - $this->lastSave >= 5000000000) {
                    $this->saveSession();
                }
                if ($ended) {
                    $this->resume = 0;
                    $this->saveSession();
                    if ($this->repeat) {
                        $this->start();
                    } else {
                        $this->move(1, false);
                    }
                }

                $this->update();
            });
        } catch (Throwable $error) {
            $this->audio = null;
            $this->playbackError = extension_loaded('ffi')
                ? 'Cannot initialize playback. ' . $error->getMessage()
                : 'Enable the PHP FFI extension for the CLI to play music.';
            $this->notice($this->playbackError);
        }

        $this->window->connect('close-request', function () {
            $this->cancelScan();
            $this->saveSession();
            $this->media?->close();
            $this->media = null;
            $this->audio?->shutdown();
            return false;
        });

        $this->refresh();
    }

    private function notice(string $message) : void
    {
        $this->notices->addToast(new Adw\Toast($message));
    }

    private string $playbackError = 'Playback requires PHP FFI and GStreamer.';

    private function start(float $resume = 0.0) : void
    {
        $this->resumeAfterScan = false;
        if (! $this->audio) {
            $this->notice($this->playbackError);
            $this->refresh();
            return;
        }

        try {
            $this->resume = $resume;
            $this->audio->start(
                $this->tracks[$this->queue->current()]['path'] ?? DemoAudio::path($this->queue->current()),
                $resume
            );
            $this->saveSession(true);
        } catch (Throwable $e) {
            $this->notice($e->getMessage());
        }

        $this->refresh();
    }

    private function toggle() : void
    {
        if (! $this->audio?->loaded()) {
            if ($this->resume > 0 && $this->scan) {
                $this->resumeAfterScan = ! $this->resumeAfterScan;
                $this->notice($this->resumeAfterScan ? 'Playback will resume after scanning.' : 'Resume cancelled.');
                return;
            }
            $this->start($this->resume);
            return;
        }

        try {
            $this->audio->toggle();
            $this->saveSession();
        } catch (Throwable $e) {
            $this->notice($e->getMessage());
        }

        $this->update();
    }

    private function move(int $delta, bool $wrap = true) : void
    {
        if (! $this->queue->step($delta, $wrap)) {
            $this->refresh();
            return;
        }

        $this->start();
    }

    private function select(int $id, array $ids) : void
    {
        $this->queue->play($id, $ids);
        $this->start();
    }

    private function command(string $action, float|bool|string $value = false) : void
    {
        if ($this->session && ! $this->audio?->loaded() && in_array($action, ['seek', 'forward', 'rewind'], true)) {
            $length = $this->tracks[$this->queue->current()]['duration'] ?? 0;
            if ($length > 0) {
                $target = 'seek' === $action ? $length * $value : $this->resume + ('forward' === $action ? 10 : -10);
                $this->resume = max(0, min($length, $target));
                $this->saveSession();
                $this->update();
                $this->media?->seeked();
            }
            return;
        }

        match ($action) {
            'previous' => ($this->audio?->elapsed ?? $this->resume) >= 3
                ? $this->command('seek', 0.0)
                : $this->move(-1),
            'next' => $this->move(1),
            'toggle' => $this->toggle(),
            'rewind' => $this->audio?->seek(-10),
            'forward' => $this->audio?->seek(10),
            'seek' => $this->audio?->seek($this->audio->length * $value - $this->audio->elapsed),
            'favorite' => $this->favorites->set($this->queue->current(), (bool) $value),
            'repeat' => $this->repeat = $value,
            'queue' => $this->open('Play queue'),
            'artist' => $this->songs->showArtist($value),
            'album' => $this->songs->showAlbum($this->queue->current()),
            'details' => $this->open('Now playing'),
        };
        if ('favorite' === $action) {
            $this->full->setFavorite((bool) $value);
        }
        $this->saveSession();

        $this->update();
        if (in_array($action, ['seek', 'rewind', 'forward'], true)) {
            $this->media?->seeked();
        }
    }

    private function refresh() : void
    {
        if (! $this->tracks) {
            $this->update();
            return;
        }
        $this->dock->track($this->tracks[$this->queue->current()]);
        $this->full->setFavorite($this->favorites->has($this->queue->current()));
        $this->full->track($this->tracks[$this->queue->current()]);
        $this->songs->refresh();

        if (($this->location[0] ?? '') === 'Play queue') {
            $this->open('Play queue', null, false);
        }

        $this->update();
    }

    private function update() : void
    {
        if ($this->session && $this->audio && ! $this->audio->loaded()) {
            $this->audio->elapsed = $this->resume;
            $this->audio->length = $this->tracks[$this->queue->current()]['duration'] ?? 0;
        }
        if ($this->media && $this->audio) {
            $id = $this->queue->current();
            $status = $this->audio->playing ? 'Playing' : ($this->audio->loaded() || $this->resume > 0 ? 'Paused' : 'Stopped');
            $this->media->update(
                $this->tracks[$id] ?? null, $id, $status, $this->volume->getValue(),
                $this->audio->elapsed, $this->audio->length, count($this->queue->ids()) > 1
            );
        }
        $this->dock->sync($this->audio, $this->repeat, $this->volume->getValue());
        $this->full->sync($this->audio, $this->repeat, $this->volume->getValue());
    }
}
