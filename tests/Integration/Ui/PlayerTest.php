<?php

declare(strict_types=1);

namespace Codance\Tests\Integration\Ui;

use Adw;
use Codance\Audio\Audio;
use Codance\Library\Library;
use Codance\Library\Index;
use Codance\Storage\Database;
use Codance\Ui\IconButton;
use Codance\Ui\Player;
use Gio;
use Gtk;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

final class PlayerTest extends TestCase
{
    private function value(object $object, string $name) : mixed
    {
        return (new ReflectionProperty($object, $name))->getValue($object);
    }

    private function buttons(Gtk\Widget $parent) : array
    {
        $buttons = [];
        for ($child = $parent->getFirstChild(); $child; $child = $child->getNextSibling()) {
            if ($child instanceof IconButton) {
                $buttons[$child->icon_name] = $child;
            }
            $buttons += $this->buttons($child);
        }

        return $buttons;
    }

    private function withWindow(callable $check) : void
    {
        self::assertTrue(Adw\init());
        $app = new Adw\Application(null, Gio\ApplicationFlags::NON_UNIQUE);
        $failure = null;
        $checkRan = false;
        $app->connect('activate', static function ($app) use ($check, &$failure, &$checkRan) {
            $window = new Adw\ApplicationWindow($app);
            try {
                $check($window);
                $checkRan = true;
            } catch (\Throwable $error) {
                $failure = $error;
            } finally {
                $window->destroy();
                $app->quit();
            }
        });
        $app->run();

        if ($failure) {
            throw $failure;
        }

        self::assertTrue($checkRan, 'The application did not run the window check.');
    }

    public function testSavedPositionAppearsWithoutStartingPlayback() : void
    {
        $this->withWindow(function ($window) {
            $root = sys_get_temp_dir() . '/codance-' . bin2hex(random_bytes(6));
            $db = Database::open($root);
            $index = new Index($db);
            try {
                $index->sources->add($root);
                file_put_contents("$root/a.mp3", 'first');
                file_put_contents("$root/b.mp3", 'second');
                $index->refresh();
                $db->exec('UPDATE tracks SET duration = 240');
                $tracks = $index->tracks();
                [$a, $b] = array_keys($tracks);
                $queue = new \Codance\Playback\Queue([$b, $a]);
                $index->session()->save($queue, $tracks[$b], 157.123, 0.4, true, ['Now playing', null, 'isArtist' => false]);
                $player = new Player($window, $tracks, $index);
                $window->present();
                $audio = $this->value($player, 'audio');
                self::assertFalse($audio->loaded());
                self::assertFalse($audio->playing);
                self::assertSame(157.123, $audio->elapsed);
                $star = $this->value($this->value($player, 'full'), 'favorite');
                $star->emit('clicked');
                self::assertTrue($index->favorites()->has($b));
                self::assertSame('starred-symbolic', $star->icon_name);
                $star->emit('clicked');
                self::assertFalse($index->favorites()->has($b));
                self::assertSame(0.4, $this->value($player, 'volume')->getValue());
                self::assertTrue($this->value($player, 'repeat'));
                self::assertSame('Now playing', $this->value($player, 'heading')->getTitle());
                self::assertSame([$b, $a], $this->value($player, 'queue')->ids());
                (new ReflectionMethod($player, 'command'))->invoke($player, 'seek', 0.5);
                self::assertSame(120.0, $index->session()->restore($tracks)['seconds']);
                $window->close();
                self::assertSame(120.0, $index->session()->restore($tracks)['seconds']);
            } finally {
                foreach (glob("$root/*") as $file) {
                    unlink($file);
                }
                rmdir($root);
            }
        });
    }

    public function testEmptyLibraryAndRescanWithSparseIds() : void
    {
        $this->withWindow(function ($window) {
            $root = sys_get_temp_dir() . '/codance-' . bin2hex(random_bytes(6));
            $index = new Index(Database::open($root));
            try {
                $index->sources->add($root);
                $player = new Player($window, [], $index);
                $window->present();
                self::assertSame('Music Library', $this->value($player, 'heading')->getTitle());
                self::assertFalse($this->value($player, 'footer')->getVisible());
                self::assertFalse($this->value($player, 'searchButton')->getVisible());
                self::assertArrayNotHasKey('Slow mornings', $this->value($this->value($player, 'sidebar'), 'tabs'));
                $this->buttons($window)['folder-open-symbolic']->emit('clicked');
                $glib = \FFI::cdef('int g_main_context_iteration(void *, int);', 'libglib-2.0.so.0');
                $rescan = function () use ($player, $glib) {
                    $player->rescan();
                    $banner = $this->value($player, 'scanBanner');
                    self::assertTrue($banner->getRevealed());
                    $deadline = microtime(true) + 5;
                    while ($banner->getRevealed() && microtime(true) < $deadline) {
                        $glib->g_main_context_iteration(null, 0);
                        usleep(1000);
                    }
                    self::assertFalse($banner->getRevealed());
                };
                $player->rescan();
                self::assertSame('Looking for music…', $this->value($player, 'view')->content->title);
                $this->value($player, 'scanBanner')->emit('button-clicked');
                self::assertSame('No Music Yet', $this->value($player, 'view')->content->title);
                self::assertNull($this->value($player, 'scan'));
                touch("$root/song.mp3");
                $rescan();
                self::assertSame('Albums', $this->value($player, 'heading')->getTitle());
                self::assertTrue($this->value($player, 'footer')->getVisible());
                $id = $this->value($player, 'queue')->current();
                self::assertGreaterThan(0, $id);
                touch("$root/another.flac");
                $rescan();
                self::assertSame($id, $this->value($player, 'queue')->current());
                self::assertCount(2, $this->value($player, 'queue')->ids());
                mkdir("$root-offline");
                $offline = $index->sources->add("$root-offline");
                rmdir("$root-offline");
                $rescan();
                self::assertSame(0, $index->sources->all()[1]['available']);
                self::assertCount(2, $this->value($player, 'tracks'));
                $index->sources->remove($offline);
                $index->sources->remove($index->sources->all()[0]['id']);
                $rescan();
                self::assertFalse($this->value($player, 'footer')->getVisible());
                (new ReflectionMethod($player, 'replaceTracks'))->invoke($player, Library::demo(), true);
                self::assertCount(24, $this->value($player, 'tracks'));
                self::assertTrue($this->value($player, 'searchButton')->getVisible());
                self::assertArrayHasKey('Slow mornings', $this->value($this->value($player, 'sidebar'), 'tabs'));
                $window->close();
            } finally {
                foreach (glob("$root/*") as $file) {
                    unlink($file);
                }
                rmdir($root);
            }
        });
    }

    public function testNavigationAndHistory() : void
    {
        $this->withWindow(function ($window) {
            $tracks = Library::demo();
            $tracks[2]['album_artist'] = 'Sunroom';
            $tracks[2]['artist'] = 'Sunroom, Guest';
            $player = new Player($window, $tracks);
            $window->present();
            $heading = $this->value($player, 'heading');
            $split = $this->value($player, 'split');
            $open = new ReflectionMethod($player, 'open');
            $buttons = $this->buttons($window);
            self::assertSame('Albums', $heading->getTitle());

            $sidebar = $split->getShowSidebar();
            $buttons['sidebar-show-symbolic']->emit('clicked');
            self::assertNotSame($sidebar, $split->getShowSidebar());
            $buttons['system-search-symbolic']->emit('clicked');
            self::assertSame('Search', $heading->getTitle());
            $buttons['go-previous-symbolic']->emit('clicked');
            self::assertSame('Albums', $heading->getTitle());

            $open->invoke($player, 'Sunroom, Guest', [2], false, true);
            self::assertSame('Sunroom', $heading->getTitle());
            self::assertSame('Artist collection · 6 songs', $heading->getSubtitle());
            $split->setCollapsed(true);
            $open->invoke($player, 'Amber Coast', [2]);
            self::assertFalse($split->getShowSidebar());
            self::assertSame('Sunroom · 3 songs', $heading->getSubtitle());
            foreach (['Artists', 'Favorites', 'Songs', 'Slow mornings', 'Late nights'] as $page) {
                $open->invoke($player, $page);
                self::assertSame($page, $heading->getTitle());
            }
            for ($i = 0; $i < 22; ++$i) {
                $open->invoke($player, $i % 2 ? 'Search' : 'Albums');
            }
            self::assertCount(20, $this->value($player, 'history'));
            $buttons['help-about-symbolic']->emit('clicked');
            $window->emit('close-request');
        });
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPlaybackEventsAndUnavailableBackend() : void
    {
        // Keep the double local to this process. AudioTest exercises the real native pipeline.
        $backend = new class () {
            public static bool $available = true;
            public bool $playing = false;
            public float $elapsed = 0;
            public float $length = 120;
            public array $starts = [];
            public float $level = 0;
            public bool $closed = false;
            public $tick;

            public function __construct()
            {
                if (! self::$available) {
                    throw new RuntimeException('Audio unavailable');
                }
            }

            public function watch(callable $tick) : void
            {
                $this->tick = $tick;
            }

            public function loaded() : bool
            {
                return $this->playing;
            }

            public function start(string $file) : void
            {
                if ('missing' === $file) {
                    throw new RuntimeException('Missing track');
                }
                $this->elapsed = 0;
                $this->starts[] = $file;
                $this->playing = true;
            }

            public function toggle() : void
            {
                throw new RuntimeException('Audio output disconnected');
            }

            public function seek(float $seconds) : void
            {
                $this->elapsed += $seconds;
            }

            public function volume(float $level) : void
            {
                $this->level = $level;
            }

            public function shutdown() : void
            {
                $this->closed = true;
            }
        };
        class_alias($backend::class, Audio::class);

        $this->withWindow(function ($window) {
            $tracks = array_slice(Library::demo(), 0, 3);
            foreach (['first', 'second', 'missing'] as $id => $path) {
                $tracks[$id]['path'] = $path;
            }

            $player = new Player($window, $tracks);
            $notices = new class () extends Adw\ToastOverlay {
                public array $titles = [];

                public function addToast(Adw\Toast $toast) : void
                {
                    $this->titles[] = $toast->getTitle();
                }
            };
            (new ReflectionProperty($player, 'notices'))->setValue($player, $notices);

            $audio = $this->value($player, 'audio');
            $command = new ReflectionMethod($player, 'command');
            $select = new ReflectionMethod($player, 'select');
            $this->value($player, 'volume')->setValue(0.4);
            self::assertSame(0.4, $audio->level);

            $command->invoke($player, 'toggle');
            self::assertSame(['first'], $audio->starts);
            $command->invoke($player, 'toggle');
            self::assertSame('Audio output disconnected', array_shift($notices->titles));
            $command->invoke($player, 'forward');
            self::assertSame(10.0, $audio->elapsed);
            $command->invoke($player, 'rewind');
            self::assertSame(0.0, $audio->elapsed);
            $command->invoke($player, 'seek', 0.5);
            self::assertSame(60.0, $audio->elapsed);
            $command->invoke($player, 'previous');
            self::assertSame(0.0, $audio->elapsed);
            self::assertSame(['first'], $audio->starts);

            $command->invoke($player, 'details');
            self::assertFalse($this->value($player, 'footer')->getVisible());
            $command->invoke($player, 'queue');
            self::assertTrue($this->value($player, 'footer')->getVisible());
            $command->invoke($player, 'next');
            $command->invoke($player, 'previous');
            self::assertSame(['first', 'second', 'first'], $audio->starts);

            $select->invoke($player, 0, [0, 1]);
            $command->invoke($player, 'repeat', true);
            ($audio->tick)(true, null);
            self::assertSame('first', end($audio->starts));
            $command->invoke($player, 'repeat', false);
            ($audio->tick)(true, null);
            self::assertSame('second', end($audio->starts));
            ($audio->tick)(true, null);
            ($audio->tick)(false, 'Decode failure');
            self::assertSame('Decode failure', array_shift($notices->titles));
            $select->invoke($player, 2, [0, 1, 2]);
            self::assertSame('Missing track', array_shift($notices->titles));
            self::assertCount(6, $audio->starts);

            (new ReflectionMethod($player, 'open'))->invoke($player, 'Songs');
            $queue = $this->value($player, 'queue');
            $songs = $this->value($player, 'songs');
            $body = new Gtk\Box();
            $songs->append($body, [1, 0]);
            $list = $body->getFirstChild();
            $list->emit('row-activated', $list->getFirstChild()->getNextSibling());
            self::assertSame([1, 0], $queue->ids());
            self::assertSame(0, $queue->current());
            self::assertSame('first', end($audio->starts));

            $songs->append($body, [1]);
            $single = $list->getNextSibling();
            $single->emit('row-activated', $single->getFirstChild());
            self::assertSame([1], $queue->ids());
            self::assertSame('second', end($audio->starts));
            $starts = $audio->starts;
            ($audio->tick)(true, null);
            self::assertSame($starts, $audio->starts);
            $window->emit('close-request');
            self::assertTrue($audio->closed);
        });

        $backend::$available = false;
        $this->withWindow(function ($window) {
            $player = new Player($window, Library::demo());
            self::assertNull($this->value($player, 'audio'));
            (new ReflectionMethod($player, 'select'))->invoke($player, 1, [0, 1]);
            foreach (['dock', 'full'] as $panel) {
                $title = $this->value($this->value($player, $panel), 'title');
                self::assertSame('Tidal Glass', $title->getText());
            }
        });
    }
}
