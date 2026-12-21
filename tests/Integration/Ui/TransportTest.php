<?php

declare(strict_types=1);

namespace Codance\Tests\Integration\Ui;

use Adw;
use Codance\Audio\Audio;
use Codance\Ui\AlbumCover;
use Codance\Ui\Stylesheet;
use Codance\Ui\Transport;
use Gio;
use Gtk;
use PHPUnit\Framework\TestCase;

final class TransportTest extends TestCase
{
    private static function controls(Gtk\Widget $parent) : array
    {
        $result = [];

        for ($child = $parent->getFirstChild(); $child; $child = $child->getNextSibling()) {
            $result[] = $child;
            array_push($result, ...self::controls($child));
        }

        return $result;
    }

    private static function checkCompactLayout(
        Transport $transport,
        Adw\Breakpoint $compact,
        Gtk\Image $art,
        Gtk\ToggleButton $repeat
    ) : void {
        $metadata = $art->getNextSibling();
        self::assertTrue($metadata instanceof Gtk\Box, 'Missing track metadata');

        $app = new Adw\Application(null, Gio\ApplicationFlags::NON_UNIQUE);
        $wide = new Adw\Breakpoint('min-width: 801px');
        $expected = [$wide, $compact, $wide];
        $failure = null;

        $app->connect('activate', function ($app) use ($transport, $compact, $metadata, $repeat, $wide, &$expected, &$failure) {
            $window = new Adw\ApplicationWindow($app);
            $window->setSizeRequest(960, 200);
            $window->setContent($transport);

            // Observe the first wide allocation before requesting a narrower window.
            $window->addBreakpoint($wide);
            $window->addBreakpoint($compact);

            $window->connect('notify::current-breakpoint', function ($window) use (
                &$expected,
                &$failure,
                $wide,
                $metadata,
                $repeat,
                $app
            ) {
                try {
                    $active = array_shift($expected);
                    self::assertTrue($window->current_breakpoint === $active, 'Unexpected breakpoint transition');

                    $visible = $active === $wide;
                    self::assertTrue($metadata->getVisible() === $visible, 'Incorrect metadata visibility');
                    self::assertTrue($repeat->getVisible() === $visible, 'Incorrect repeat button visibility');

                    if ($expected) {
                        $window->setSizeRequest($visible ? 380 : 960, 200);
                        $window->setDefaultSize($visible ? 600 : 960, 300);
                    }
                } catch (\Throwable $error) {
                    $failure = $error;
                } finally {
                    if (null !== $failure || ! $expected) {
                        $app->quit();
                    }
                }
            });

            $window->setDefaultSize(960, 300);
            $window->present();
        });

        // GLib may be idle in native code with no PHP callbacks to check a deadline.
        // Keep SIGALRM's default action so a missing notification fails the test.
        self::assertTrue(function_exists('pcntl_alarm'), 'The layout test requires PHP CLI with PCNTL');
        pcntl_alarm(10);

        try {
            $app->run();
        } finally {
            pcntl_alarm(0);
        }

        if (null !== $failure) {
            throw $failure;
        }

        self::assertTrue(! $expected, 'Incomplete breakpoint transitions');
    }

    public function testNowPlayingLinksEachPerformerAndHidesTheGuestOnSoloTracks() : void
    {
        self::assertTrue(Adw\init());
        $actions = [];
        $transport = new Transport(true, static function (...$args) use (&$actions) {
            $actions[] = $args;
        }, new Gtk\Adjustment(['upper' => 1]), new Adw\Breakpoint('max-width: 800px'));
        $track = ['title' => 'Song', 'artist' => 'Band, Guest', 'album_artist' => 'Band', 'album' => 'Record', 'cover' => 0];
        $transport->track($track);
        $links = [];
        $avatars = [];
        foreach (self::controls($transport) as $widget) {
            if ($widget instanceof Adw\Avatar) {
                $avatars[] = $widget;
            }
            if ($widget instanceof Gtk\Button) {
                foreach (self::controls($widget) as $child) {
                    if ($child instanceof Gtk\Label) {
                        $links[$child->getText()] = $widget;
                    }
                }
            }
        }
        if (class_exists(Adw\Avatar::class)) {
            self::assertSame(['Band', 'Guest'], array_map(static fn ($avatar) => $avatar->getText(), $avatars));
            self::assertSame([24, 24], array_map(static fn ($avatar) => $avatar->getSize(), $avatars));
            $path = tempnam(sys_get_temp_dir(), 'codance-portrait-');
            try {
                file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
                $transport->track(['photos' => [1 => $path]] + $track);
                self::assertNull($avatars[0]->getCustomImage());
                self::assertNotNull($avatars[1]->getCustomImage());
                $transport->track(['photos' => [$path]] + $track);
                self::assertNotNull($avatars[0]->getCustomImage());
                self::assertNull($avatars[1]->getCustomImage());
            } finally {
                unlink($path);
            }
        }
        foreach (['Band', 'Guest', 'Record'] as $name) {
            $links[$name]->emit('clicked');
        }
        self::assertSame([['artist', 'Band'], ['artist', 'Guest'], ['album']], $actions);
        self::assertTrue($links['Guest']->getVisible());
        $transport->track(['artist' => 'Solo'] + $track);
        self::assertFalse($links['Guest']->getVisible());
        if ($avatars) {
            self::assertNull($avatars[0]->getCustomImage());
            self::assertSame('Solo', $avatars[0]->getText());
            self::assertSame('', $avatars[1]->getText());
        }
        $links['Band']->emit('clicked');
        self::assertSame(['artist', 'Solo'], end($actions));
    }

    public function testLoadingSeekingAndCompactLayout() : void
    {
        self::assertTrue(Adw\init());
        Stylesheet::load();

        foreach ([false, true] as $large) {
            $actions = [];
            // Model a loaded track without starting a GStreamer pipeline.
            $audio = (new \ReflectionClass(Audio::class))->newInstanceWithoutConstructor();
            (new \ReflectionProperty(Audio::class, 'pipeline'))->setValue($audio, true);
            $audio->playing = true;
            $volume = new Gtk\Adjustment(['upper' => 1]);
            $bp = new Adw\Breakpoint('max-width: 800px');

            $transport = new Transport($large, function (...$args) use (&$actions) {
                $actions[] = $args;
            }, $volume, $bp);

            $transport->track(['title' => 'Short', 'artist' => 'Trio', 'album' => 'Test', 'cover' => 0]);
            $transport->sync($audio, false, 0.5);

            $children = self::controls($transport);
            $find = fn ($type) => current(array_filter($children, fn ($widget) => $widget instanceof $type));

            $art = $find(AlbumCover::class);
            $size = $large ? 290 : 46;
            self::assertTrue($art instanceof Gtk\Image && $art->pixel_size === $size, 'Unexpected cover size');
            self::assertTrue(
                $art->hasCssClass('album-cover') && Gtk\Overflow::HIDDEN === $art->overflow,
                'Cover must clip to its CSS corners'
            );

            $loader = $find(Gtk\ProgressBar::class);
            $slider = current(array_filter(
                $children,
                fn ($w) => $w instanceof Gtk\Scale && $w->getAdjustment() !== $volume
            ));
            self::assertTrue($loader->getVisible() && ! $slider->getVisible(), 'Expected loading state');

            $play = current(array_filter(
                $children,
                fn ($w) => $w instanceof Gtk\Button && 'media-playback-pause-symbolic' === $w->icon_name
            ));
            self::assertTrue($play instanceof Gtk\Button, 'Missing pause button');

            $transport->track([
                'title' => str_repeat('Long title ', 12),
                'artist' => 'Trio',
                'album' => 'Test',
                'cover' => 1
            ]);
            self::assertTrue($art->pixel_size === $size, 'Changing tracks resized the cover');

            $audio->length = 7200;
            $audio->elapsed = 1800;
            $transport->sync($audio, false, 0.5);

            self::assertTrue(! $loader->getVisible() && $slider->getVisible(), 'Expected seek control');
            self::assertTrue(0.25 === $slider->getValue() && ! $actions, 'Timer must not seek');
            self::assertTrue(in_array($play, self::controls($transport), true), 'Play button was rebuilt');

            $slider->setValue(0.5);
            self::assertTrue($actions === [['seek', 0.5]], 'Expected one user seek');

            if (! $large) {
                self::checkCompactLayout($transport, $bp, $art, $find(Gtk\ToggleButton::class));
            }
        }
    }
}
