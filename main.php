<?php

declare(strict_types=1);

if (!class_exists(Gtk\CssProvider::class) ||
    !interface_exists(Gtk\Overflow::class) ||
    !class_exists(Adw\AboutDialog::class) ||
    !class_exists(Adw\Breakpoint::class) ||
    !method_exists(Gtk\ListBox::class, 'selectRow')) {
    fwrite(
        STDERR,
        "Codance requires php-gtk4 with Gtk\\CssProvider and Gtk\\Overflow support built with libadwaita 1.5 or later.\n"
    );
    exit(1);
}

if (!is_file(__DIR__ . '/vendor/autoload.php')) {
    fwrite(STDERR, "Run composer install in the Codance directory before starting the player.\n");
    exit(1);
}

require __DIR__ . '/vendor/autoload.php';

use Codance\Library\Index;
use Codance\Library\Library;
use Codance\Library\MusicDirectory;
use Codance\Storage\Database;
use Codance\Ui\Player;
use Codance\Ui\Stylesheet;

$argument = $argv[1] ?? null;
$index = null;
if ($argc > 2 || in_array($argument, ['-h', '--help'], true)) {
    fwrite(STDERR, "Usage: codance [--demo | MUSIC_FOLDER]\n");
    exit($argc > 2 ? 1 : 0);
}

try {
    if ($argument === '--demo') {
        $tracks = Library::demo();
    } elseif ($argument !== null) {
        if ($argument === '' || !is_dir($argument)) {
            throw new InvalidArgumentException('Choose a music directory.');
        }
        $tracks = Library::scan($argument);
        if (!$tracks) {
            throw new RuntimeException('No audio files found.');
        }
    } else {
        $index = new Index(Database::open());
        $index->sources->initialize(MusicDirectory::resolve());
        $index->refresh();
        $tracks = $index->tracks();
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}

$app = new Adw\Application('io.github.ChernegaSergiy.Codance');
$app->connect('startup', Stylesheet::load(...));
$app->connect('activate', function ($app) use ($tracks, $index) {
    $window = new Adw\ApplicationWindow($app);
    $window->setTitle('Codance');
    $window->setDefaultSize(1120, 780);

    new Player($window, $tracks, $index);
    $window->present();
});

exit($app->run());
