<?php

declare(strict_types=1);

namespace Codance\Ui;

use Adw;
use Closure;
use Gtk;

/** The navigation list: library, collection and playlists. */
final class Sidebar
{
    private Adw\ToolbarView $view;
    private Gtk\ListBox $list;
    private array $tabs = [];

    public function __construct(private Closure $open, bool $demo = false)
    {
        $side = new Adw\ToolbarView();
        $bar = new Adw\HeaderBar();
        $bar->setTitleWidget(new EllipsizedLabel('Codance', 'heading'));
        $bar->setShowEndTitleButtons(false);
        $side->addTopBar($bar);

        $list = $this->list = new Gtk\ListBox();
        $list->addCssClass('navigation-sidebar');

        $list->connect('row-activated', function ($list, $selected) {
            $name = array_search($selected, $this->tabs, true);

            if (false !== $name) {
                ($this->open)($name);
            }
        });

        $groups = [
            'Library' => [
                'Albums' => 'media-optical',
                'Songs' => 'audio-x-generic',
                'Artists' => 'avatar-default'
            ],
            'Collection' => [
                'Now playing' => 'media-playback-start',
                'Favorites' => 'starred',
                'Play queue' => 'view-list'
            ]
        ];

        if ($demo) {
            $groups['Playlists'] = [
                'Slow mornings' => 'weather-clear',
                'Late nights' => 'weather-clear-night'
            ];
        }

        foreach ($groups as $title => $items) {
            $heading = new EllipsizedLabel($title, 'dim-label');
            $heading->addCssClass('caption-heading');
            $heading->setMarginStart(12);
            $heading->setMarginTop(18);
            $heading->setMarginBottom(5);

            $section = new Gtk\ListBoxRow();
            $section->selectable = false;
            $section->setActivatable(false);
            $section->setChild($heading);
            $list->append($section);

            foreach ($items as $name => $symbol) {
                $row = new Gtk\Box(Gtk\Orientation::HORIZONTAL, 12);
                $row->setMarginStart(5);
                $row->setMarginEnd(5);
                $row->setMarginTop(5);
                $row->setMarginBottom(5);
                $row->append(new Gtk\Image($symbol . '-symbolic'));
                $row->append(new EllipsizedLabel($name));

                $tab = new Gtk\ListBoxRow();
                $tab->setChild($row);
                $list->append($this->tabs[$name] = $tab);
            }
        }

        $scroll = new Gtk\ScrolledWindow();
        $scroll->setChild($list);
        $scroll->setPolicy(Gtk\PolicyType::NEVER, Gtk\PolicyType::AUTOMATIC);
        $scroll->setVexpand(true);
        $side->setContent($scroll);
        $this->view = $side;
    }

    public function view() : Adw\ToolbarView
    {
        return $this->view;
    }

    public function select(string $name) : void
    {
        $this->list->selectRow($this->tabs[$name] ?? null);
    }
}
