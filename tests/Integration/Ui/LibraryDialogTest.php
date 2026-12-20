<?php

declare(strict_types=1);

namespace Codance\Tests\Integration\Ui;

use Adw;
use Codance\Library\Sources;
use Codance\Storage\Database;
use Codance\Ui\LibraryDialog;
use Gtk;
use PHPUnit\Framework\TestCase;

final class LibraryDialogTest extends TestCase
{
    private function find(Gtk\Widget $widget, string $class, string $property, string $value) : ?Gtk\Widget
    {
        if ($widget instanceof $class && $widget->$property === $value) {
            return $widget;
        }
        for ($child = $widget->getFirstChild(); $child; $child = $child->getNextSibling()) {
            if ($found = $this->find($child, $class, $property, $value)) {
                return $found;
            }
        }

        return null;
    }

    public function testFolderActions() : void
    {
        self::assertTrue(Adw\init());
        $dir = sys_get_temp_dir() . '/codance-' . bin2hex(random_bytes(6));
        $window = new Adw\Window();
        $window->present();
        $db = Database::open($dir);
        $sources = new Sources($db);
        $count = 0;
        $refresh = static function () use (&$count) {
            ++$count;
        };
        try {
            $dialog = new LibraryDialog($sources, $refresh);
            $dialog->present($window);
            self::assertSame('Music Library', $dialog->getTitle());
            self::assertNull($this->find($dialog->getVisiblePage(), Gtk\Button::class, 'icon_name', 'view-refresh-symbolic'));
            $entry = $this->find($dialog->getVisiblePage(), Adw\EntryRow::class, 'title', 'Folder path');
            self::assertNotNull($entry);
            $entry->setText(__FILE__);
            $entry->emit('apply');
            self::assertSame(0, $count);
            $entry->setText(__DIR__);
            $entry->emit('apply');
            self::assertSame(__DIR__, $sources->all()[0]['path']);
            $dialog = new LibraryDialog($sources, $refresh);
            $dialog->present($window);
            $row = $this->find($dialog->getVisiblePage(), Adw\ActionRow::class, 'title', basename(__DIR__));
            self::assertSame(__DIR__, $row->subtitle);
            $this->find($dialog->getVisiblePage(), Gtk\Button::class, 'icon_name', 'view-refresh-symbolic')->emit('clicked');
            $db->exec('UPDATE sources SET available = 0');
            $dialog = new LibraryDialog($sources, $refresh);
            $dialog->present($window);
            $row = $this->find($dialog->getVisiblePage(), Adw\ActionRow::class, 'title', basename(__DIR__));
            self::assertSame('Unavailable · ' . __DIR__, $row->subtitle);
            $this->find($dialog->getVisiblePage(), Gtk\Button::class, 'icon_name', 'list-remove-symbolic')->emit('clicked');
            self::assertSame(3, $count);
            self::assertSame([], $sources->all());
        } finally {
            $window->destroy();
            foreach (glob("$dir/*") as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }
}
