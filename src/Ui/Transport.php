<?php

declare(strict_types=1);

namespace Codance\Ui;

use Adw;
use Closure;
use Codance\Audio\Audio;
use Codance\Library\Library;
use Gtk;

/** A persistent controller. Updating a track only changes values, never the layout. */
final class Transport extends Gtk\Box
{
    private Gtk\Label $title;
    private Gtk\Label $artist;
    private Gtk\Button $guestLink;
    private array $performerLabels = [];
    private array $avatars = [];
    private array $portraits = [];
    private Adw\ButtonContent|Gtk\Label $album;
    private Gtk\Label $elapsed;
    private Gtk\Label $duration;
    private Gtk\Button $play;
    private Gtk\Scale $position;
    private Gtk\ProgressBar $loading;
    private Gtk\ToggleButton $repeat;
    private Gtk\ToggleButton $favorite;
    private Gtk\MenuButton $volume;
    private AlbumCover $art;
    private bool $syncing = false;

    public function __construct(
        private bool $large,
        private Closure $command,
        Gtk\Adjustment $volume,
        Adw\Breakpoint $compact
    ) {
        parent::__construct(Gtk\Orientation::VERTICAL, $large ? 18 : 0);
        $this->setMarginStart($large ? 0 : 16);
        $this->setMarginEnd($large ? 0 : 16);
        $this->setMarginTop($large ? 12 : 6);
        $this->setMarginBottom($large ? 12 : 4);

        $this->title = new EllipsizedLabel('', $large ? 'title-2' : 'heading');
        $this->art = new AlbumCover(0, $large ? 290 : 46);

        $metadata = new Gtk\Box(Gtk\Orientation::VERTICAL, 3);
        $metadata->setValign(Gtk\Align::CENTER);
        $this->title->setXalign($large ? 0.5 : 0);
        $this->title->max_width_chars = $large ? 32 : 22;
        $this->title->single_line_mode = true;
        $metadata->append($this->title);

        if ($large) {
            if (class_exists(Adw\WrapBox::class)) {
                $artists = new Adw\WrapBox();
                $artists->setAlign(0.5);
                $artists->setChildSpacing(6);
                $artists->setLineSpacing(4);
                $artists->setWrapPolicy(Adw\WrapPolicy::NATURAL);
            } else {
                $artists = new Gtk\Box(Gtk\Orientation::HORIZONTAL, 6);
                $artists->setHalign(Gtk\Align::CENTER);
            }
            $artists->append($this->performerButton(0));
            $this->guestLink = $this->performerButton(1);
            $this->guestLink->setVisible(false);
            $artists->append($this->guestLink);
            $metadata->append($artists);

            $album = new Gtk\Button();
            $album->setHalign(Gtk\Align::CENTER);
            $album->addCssClass('flat');
            $album->addCssClass('dim-label');
            if (class_exists(Adw\ButtonContent::class)) {
                $this->album = new Adw\ButtonContent();
                $this->album->setIconName('media-optical-symbolic');
                $this->album->setCanShrink(true);
            } else {
                $this->album = new EllipsizedLabel('');
            }
            $album->setChild($this->album);
            $album->setTooltipText('Show album');
            $album->connect('clicked', fn () => $command('album'));
            $metadata->append($album);
        } else {
            $this->artist = new EllipsizedLabel('', 'dim-label');
            $this->artist->max_width_chars = 22;
            $this->artist->single_line_mode = true;
            $metadata->append($this->artist);
        }

        $buttons = new Gtk\Box(Gtk\Orientation::HORIZONTAL, $large ? 14 : 6);
        $buttons->setValign(Gtk\Align::CENTER);

        if ($large) {
            $buttons->append($this->control('media-seek-backward', 'Rewind 10 seconds', 'rewind'));
        }

        $buttons->append($this->control('media-skip-backward', 'Previous song', 'previous'));

        $this->play = $this->control('media-playback-start', 'Play or pause', 'toggle');
        $this->play->removeCssClass('flat');
        $this->play->addCssClass('circular');
        $this->play->setSizeRequest($large ? 56 : 42, $large ? 56 : 42);
        $buttons->append($this->play);

        $buttons->append($this->control('media-skip-forward', 'Next song', 'next'));

        if ($large) {
            $buttons->append($this->control('media-seek-forward', 'Forward 10 seconds', 'forward'));
        }

        $this->repeat = new Gtk\ToggleButton();
        $this->repeat->setIconName('media-playlist-repeat-symbolic');
        $this->repeat->setTooltipText('Repeat song');
        $this->repeat->addCssClass('flat');
        $this->repeat->connect('clicked', fn ($button) => $command('repeat', $button->getActive()));

        $this->volume = $this->volumeMenu($volume);
        $extras = new Gtk\Box(Gtk\Orientation::HORIZONTAL, 4);
        $extras->setValign(Gtk\Align::CENTER);
        if ($large) {
            $this->favorite = new Gtk\ToggleButton();
            $this->favorite->addCssClass('flat');
            $this->favorite->connect('clicked', fn ($button) => $command('favorite', $button->getActive()));
            $extras->append($this->favorite);
        }
        $extras->append($this->repeat);
        $extras->append($this->volume);
        $extras->append($this->control('view-list', 'Play queue', 'queue'));

        $timeline = $this->timeline();

        if ($large) {
            $this->setValign(Gtk\Align::CENTER);
            $buttons->setHalign(Gtk\Align::CENTER);
            $extras->setHalign(Gtk\Align::CENTER);

            $this->append($this->art);
            $this->append($metadata);
            $this->append($timeline);
            $this->append($buttons);
            $this->append($extras);
        } else {
            $info = new Gtk\Box(Gtk\Orientation::HORIZONTAL, 12);
            $info->append($this->art);
            $info->append($metadata);

            $details = new Gtk\Button();
            $details->setChild($info);
            $details->addCssClass('flat');
            $details->connect('clicked', fn () => $command('details'));
            $details->setTooltipText('Now playing');

            $center = new Gtk\CenterBox();
            $center->setStartWidget($details);
            $center->setCenterWidget($buttons);
            $center->setEndWidget($extras);
            $this->append($center);
            $this->append($timeline);

            $compact->addSetter($metadata, 'visible', false);
            $compact->addSetter($this->repeat, 'visible', false);
        }
    }

    private function control(string $symbol, string $hint, string $action) : Gtk\Button
    {
        return new IconButton($symbol, $hint, fn () => ($this->command)($action));
    }

    private function volumeMenu(Gtk\Adjustment $volume) : Gtk\MenuButton
    {
        $scale = new Gtk\Scale(['adjustment' => $volume]);
        $scale->setDrawValue(false);
        $scale->setTooltipText('Volume');
        $scale->setSizeRequest(180, -1);

        $popup = new Gtk\Popover();
        $popup->setChild($scale);

        $button = new Gtk\MenuButton();
        $button->setTooltipText('Volume');
        $button->setPopover($popup);
        $button->addCssClass('flat');
        $button->setIconName('audio-volume-high-symbolic');

        return $button;
    }

    private function timeline() : Gtk\Grid
    {
        $grid = new Gtk\Grid();
        $grid->setColumnSpacing(6);

        $this->elapsed = new EllipsizedLabel('0:00', 'caption');
        $this->duration = new EllipsizedLabel('–:––', 'caption');

        foreach ([$this->elapsed, $this->duration] as $label) {
            $label->width_chars = 8;
            $label->max_width_chars = 8;
            $label->addCssClass('dim-label');
            $label->addCssClass('numeric');
            $label->setXalign(0.5);
        }

        $grid->attach($this->elapsed, 0, 0);

        $this->position = new Gtk\Scale([
            'adjustment' => new Gtk\Adjustment([
                'upper' => 1,
                'step-increment' => 0.01,
                'page-increment' => 0.1,
            ])
        ]);
        $this->position->setDrawValue(false);
        $this->position->setTooltipText('Seek');
        $this->position->setHexpand(true);
        $this->position->setSizeRequest(60, 34);

        $this->position->connect('value-changed', function ($scale) {
            if (! $this->syncing) {
                ($this->command)('seek', $scale->getValue());
            }
        });

        $this->loading = new Gtk\ProgressBar();
        $this->loading->setMarginStart(12);
        $this->loading->setMarginEnd(12);
        $this->loading->setVexpand(false);
        $this->loading->setValign(Gtk\Align::CENTER);
        $this->loading->setVisible(false);
        $this->loading->setHexpand(true);

        $slot = new Gtk\Box(Gtk\Orientation::HORIZONTAL);
        $slot->setSizeRequest(60, 34);
        $slot->setValign(Gtk\Align::CENTER);
        $slot->append($this->position);
        $slot->append($this->loading);

        $grid->attach($slot, 1, 0);
        $grid->attach($this->duration, 2, 0);

        return $grid;
    }

    public function setFavorite(bool $active) : void
    {
        $this->favorite->setActive($active);
        $this->favorite->setIconName($active ? 'starred-symbolic' : 'non-starred-symbolic');
        $this->favorite->setTooltipText($active ? 'Remove from Favorites' : 'Add to Favorites');
    }

    private function performerButton(int $index) : Gtk\Button
    {
        $label = new EllipsizedLabel('');
        $label->max_width_chars = 22;
        $this->performerLabels[$index] = $label;

        $button = new Gtk\Button();
        $button->addCssClass('flat');
        if (class_exists(Adw\Avatar::class)) {
            $avatar = new Adw\Avatar(['size' => 24]);
            $avatar->setShowInitials(true);
            $this->avatars[$index] = $avatar;
            $content = new Gtk\Box(Gtk\Orientation::HORIZONTAL, 6);
            $content->append($avatar);
            $content->append($label);
            $button->setChild($content);
        } else {
            $button->setChild($label);
        }
        $button->setTooltipText('Show artist');
        $command = $this->command;
        $button->connect('clicked', fn () => $command('artist', $label->getText()));

        return $button;
    }

    public function track(array $track) : void
    {
        $this->title->setText($track['title']);
        if ($this->large) {
            $artists = Library::artists($track);
            foreach ($this->performerLabels as $index => $label) {
                $label->setText($artists[$index] ?? '');
                if (isset($this->avatars[$index])) {
                    $avatar = $this->avatars[$index];
                    $avatar->setText($artists[$index] ?? null);
                    $path = $track['photos'][$index] ?? null;
                    if (($this->portraits[$index] ?? null) !== $path) {
                        $image = null;
                        if (null !== $path && is_readable($path)) {
                            $picture = new Gtk\Picture();
                            $picture->setFilename($path);
                            $image = $picture->paintable;
                        }
                        $avatar->setCustomImage($image);
                        $this->portraits[$index] = null === $image ? null : $path;
                    }
                }
            }
            $this->guestLink->setVisible(isset($artists[1]));
            if ($this->album instanceof Adw\ButtonContent) {
                $this->album->setLabel($track['album']);
            } else {
                $this->album->setText($track['album']);
            }
        } else {
            $this->artist->setText($track['artist']);
        }

        $this->art->setCover($track['cover']);
    }

    private static function clock(float $seconds) : string
    {
        $s = max(0, (int) $seconds);

        return $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s, 60) % 60, $s % 60)
            : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
    }

    public function sync(?Audio $audio, bool $repeat, float $volume) : void
    {
        $length = $audio?->length ?? 0;
        $elapsed = $audio?->elapsed ?? 0;
        $waiting = $audio?->loaded() && $length <= 0;

        $current = self::clock($elapsed);
        $total = $length > 0 ? self::clock($length) : '–:––';

        if ($this->elapsed->getText() !== $current) {
            $this->elapsed->setText($current);
        }

        if ($this->duration->getText() !== $total) {
            $this->duration->setText($total);
        }

        $this->position->setVisible(! $waiting);
        $this->position->setSensitive($length > 0);
        $this->loading->setVisible($waiting);

        if ($waiting) {
            $this->loading->pulse();
        }

        $this->syncing = true;
        $this->position->setValue($length > 0 ? min(1, $elapsed / $length) : 0);
        $this->syncing = false;

        $this->repeat->setActive($repeat);
        $symbol = $audio?->playing ? 'media-playback-pause-symbolic' : 'media-playback-start-symbolic';

        if ($this->play->icon_name !== $symbol) {
            $this->play->setIconName($symbol);
        }

        $level = $volume <= 0 ? 'muted' : ($volume < 0.4 ? 'low' : ($volume < 0.7 ? 'medium' : 'high'));
        $icon = 'audio-volume-' . $level . '-symbolic';

        if ($this->volume->icon_name !== $icon) {
            $this->volume->setIconName($icon);
        }
    }
}
