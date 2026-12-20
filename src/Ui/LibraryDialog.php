<?php

declare(strict_types=1);

namespace Codance\Ui;

use Adw;
use Closure;
use Codance\Library\Sources;
use Gtk;
use Throwable;

final class LibraryDialog extends Adw\PreferencesDialog
{
    public function __construct(private Sources $sources, private Closure $refresh)
    {
        parent::__construct();
        $this->setTitle('Music Library');
        $this->setContentWidth(520);
        $this->setSearchEnabled(false);
        $page = new Adw\PreferencesPage();
        $page->setTitle('Music Library');
        $this->add($page);
        $folders = $sources->all();
        $group = new Adw\PreferencesGroup();
        $group->setTitle('Folders');
        if ($folders) {
            $group->setHeaderSuffix(new IconButton('view-refresh', 'Rescan Library', fn () => $this->apply()));
        } else {
            $group->setDescription('Enter a folder path to include its songs and subfolders.');
        }
        $page->add($group);

        foreach ($folders as $source) {
            $path = $source['path'];
            $row = new Adw\ActionRow();
            $row->use_markup = false;
            $row->title_lines = $row->subtitle_lines = 1;
            $row->setTitle(basename($path));
            $row->setSubtitle($source['available'] ? $path : 'Unavailable · ' . $path);
            $row->setTooltipText($path);
            $icon = new Gtk\Image($source['available'] ? 'folder-symbolic' : 'dialog-warning-symbolic');
            if (! $source['available']) {
                $icon->addCssClass('warning');
            }
            $row->addPrefix($icon);
            $remove = new IconButton('list-remove', 'Remove from library', fn () => $this->apply(
                fn () => $this->sources->remove($source['id'])
            ));
            $remove->setValign(Gtk\Align::CENTER);
            $row->addSuffix($remove);
            $group->add($row);
        }

        $entry = new Adw\EntryRow();
        $entry->setTitle('Folder path');
        $entry->setShowApplyButton(true);
        $entry->connect('apply', fn () => $this->apply(fn () => $this->sources->add($entry->getText())));
        $group->add($entry);
    }

    private function apply(?Closure $change = null) : void
    {
        try {
            if ($change) {
                $change();
            }
            ($this->refresh)();
            $this->close();
        } catch (Throwable $e) {
            $this->addToast(new Adw\Toast($e->getMessage()));
        }
    }
}
