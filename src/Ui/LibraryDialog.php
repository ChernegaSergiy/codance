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
    public function __construct(private Sources $sources, private Closure $refresh, ?Gtk\Window $parent = null)
    {
        parent::__construct();
        $this->setSearchEnabled(false);
        $page = new Adw\PreferencesPage();
        $page->setTitle('Music Library');
        $this->add($page);
        $group = new Adw\PreferencesGroup();
        $group->setTitle('Music Folders');
        $group->setDescription('Removing a folder from the library keeps its files on disk.');
        $page->add($group);

        foreach ($sources->all() as $source) {
            $row = new Adw\ActionRow();
            $row->use_markup = false;
            $row->setTitle($source['path']);
            $row->title_lines = 1;
            $row->setTooltipText($source['path']);
            $row->setSubtitle($source['available'] ? 'Available' : 'Unavailable');
            $remove = new IconButton('list-remove', 'Remove folder', fn () => $this->apply(
                fn () => $this->sources->remove($source['id'])
            ));
            $remove->setValign(Gtk\Align::CENTER);
            $row->addSuffix($remove);
            $group->add($row);
        }

        if (class_exists(Gtk\FileDialog::class)) {
            $choose = new Adw\ActionRow();
            $choose->setTitle('Choose a music folder…');
            $choose->addPrefix(new Gtk\Image('folder-open-symbolic'));
            $choose->setActivatable(true);
            $choose->connect('activated', function () use ($parent) {
                $picker = new Gtk\FileDialog(['title' => 'Choose a music folder', 'modal' => true]);
                $picker->setAcceptLabel('Add');
                $picker->selectFolder($parent, function ($dialog, $result) {
                    try {
                        $path = $dialog->selectFolderFinish($result);
                        if (null !== $path) {
                            $this->apply(fn () => $this->sources->add($path));
                        }
                    } catch (Throwable $error) {
                        $this->addToast(new Adw\Toast($error->getMessage()));
                    }
                });
            });
            $group->add($choose);
        }

        $entry = new Adw\EntryRow();
        $entry->setTitle('Folder path');
        $entry->setShowApplyButton(true);
        $entry->connect('apply', fn () => $this->apply(fn () => $this->sources->add($entry->getText())));
        $group->add($entry);

        $scan = new Gtk\Button('Rescan Library');
        $scan->setMarginTop(12);
        $scan->setHalign(Gtk\Align::CENTER);
        $scan->addCssClass('pill');
        $scan->connect('clicked', fn () => $this->apply());
        $group->add($scan);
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
