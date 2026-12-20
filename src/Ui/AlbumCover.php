<?php

declare(strict_types=1);

namespace Codance\Ui;

use Gtk;

final class AlbumCover extends Gtk\Image
{
    private int|string|null $index = null;

    public function __construct(int|string|null $index, int $size)
    {
        parent::__construct();

        $this->setCover($index);
        $this->setPixelSize($size);
        $this->setHalign(Gtk\Align::CENTER);
        $this->setValign(Gtk\Align::CENTER);
        $this->addCssClass('album-cover');
        $this->overflow = Gtk\Overflow::HIDDEN;
    }

    public function setCover(int|string|null $index) : void
    {
        if (null !== $index && $this->index === $index) {
            return;
        }

        if (null === $index) {
            $this->icon_name = 'audio-x-generic-symbolic';
        } else {
            $this->file = is_int($index) ? __DIR__ . "/../../resources/art/$index.svg" : $index;
        }
        $this->index = $index;
    }
}
