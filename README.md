<div align="center">

<img src="assets/logo-squircle.svg" alt="Codance" width="160" height="160" />

# Codance Music Player

*Browse, organize and play your local music collection.*

[![Latest Stable Version](https://img.shields.io/packagist/v/chernegasergiy/codance.svg?label=Packagist&logo=packagist)](https://packagist.org/packages/chernegasergiy/codance)
[![Total Downloads](https://img.shields.io/packagist/dt/chernegasergiy/codance.svg?label=Downloads&logo=packagist)](https://packagist.org/packages/chernegasergiy/codance)
[![License](https://img.shields.io/packagist/l/chernegasergiy/codance.svg?label=Licence&logo=open-source-initiative)](https://packagist.org/packages/chernegasergiy/codance)
[![PHP Unit Tests](https://github.com/ChernegaSergiy/codance/actions/workflows/phpunit.yml/badge.svg)](https://github.com/ChernegaSergiy/codance/actions/workflows/phpunit.yml)
[![Test Coverage](https://img.shields.io/codecov/c/github/ChernegaSergiy/codance?label=Test%20Coverage&logo=codecov)](https://app.codecov.io/gh/ChernegaSergiy/codance)
[![Please do not theme this app](docs/badges/stop-flat.svg)](https://stopthemingmy.app)

[Features](#features) · [Run](#run) · [Music Library](#music-library) · [Listening](#listening) · [Local files and scope](#local-files-and-scope) · [Testing](#testing) · [Contributing](#contributing)

---

</div>

A small desktop music player built with PHP, GTK 4 and libadwaita. Browse a local collection or try eight illustrated demo albums with 24 short, synthesized tracks.

![The album library with the player dock](docs/screenshots/albums.png)

## Features

- **Local Library**: Browse albums, artists and songs from multiple folders in a persistent SQLite library.
- **Search**: Find tracks by title, artist or album as you type.
- **Playback**: Shuffle an album, repeat a track or skip ten seconds in either direction.
- **Queue and Favorites**: Pick what plays next, remove upcoming tracks and save favorite songs in your library.
- **Adaptive Layout**: Keep playback controls within reach as the sidebar folds into an overlay on narrow windows.

## Run

Codance requires Linux, PHP CLI 8.1 or later with PDO SQLite, [Composer](https://getcomposer.org/) and [php-gtk4](https://github.com/ChernegaSergiy/php-gtk4) 0.2.0 or later built with GTK 4.10+ and libadwaita 1.5+. Enable PHP FFI for GLib timers and audio playback in the CLI. Background scanning also needs `proc_open`. For audio, install GStreamer with playbin, an audio sink and the codecs for your files. PHP mbstring improves case-insensitive search for non-ASCII names.

On Fedora, install the FFI extension with `sudo dnf install php-ffi`. Run `php --ri ffi` to verify that the CLI used by `./codance` loads it.

Install the extension with [PIE](https://github.com/php/pie) if needed. Verify that the CLI loads it before installing dependencies.

```sh
pie install chernegasergiy/php-gtk4
php --ri gtk4
composer install
composer check-platform-reqs
```

Open your library, try the demo or browse a folder for one session.

```sh
composer start
composer start -- --demo
composer start -- "$HOME/Music"
```

You can also run `./codance` or `php main.php` with the same arguments.

### Local extension builds

Follow the [php-gtk4 build instructions](https://github.com/ChernegaSergiy/php-gtk4#building-from-source) through `make` using the development headers for GTK 4.10+ and libadwaita 1.5+. Skip `sudo make install` and use the absolute path to the resulting `modules/gtk4.so` in the commands below.

To use a local build, add an INI file to a dedicated directory and export its path in the shell where you run Composer, Codance and PHPUnit. The leading colon preserves PHP's default configuration directory.

```sh
mkdir -p .local/php.d
printf 'extension="%s"\n' "/absolute/path/to/gtk4.so" > .local/php.d/gtk4.ini
export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-}:$PWD/.local/php.d"
php --ri gtk4
composer install
```

## Music Library

On first launch, Codance looks for the Music folder configured in your desktop’s XDG user directories. It falls back to `~/Music` if no location is configured. If the folder is missing or points to your home directory, use **Add Music Folder** or **Try Demo** on the empty library screen.

Open **Music folders** in the header bar, enter a folder path and press Enter or click the apply button. Choose separate folders that do not contain one another. Removing a folder removes its entries from the library and leaves the files on disk. The Flatpak can read the Music directory by default. Additional folders must be accessible inside the sandbox.

Codance checks your folders at startup and when you choose **Rescan Library**. It skips hidden files, hidden directories and symbolic links inside each folder. Unavailable folders keep their index entries. Reconnect the drive and rescan to make the songs available again. The window opens with your saved library while a separate PHP process scans for changes. A banner shows progress. Choose **Cancel** to stop the scan and keep the last completed index. Changes to the list of music folders take effect independently of scanning.

The index lives in `$XDG_DATA_HOME/codance/library.sqlite` (normally `~/.local/share/codance/library.sqlite`). Passing a folder on the command line or using `--demo` leaves your saved music folders unchanged.

## Packaging

Clone [php-gtk4-builder](https://github.com/ChernegaSergiy/php-gtk4-builder) into a separate directory. Install its dependencies and put its `bin/` directory on your `PATH`. Build from a clean Codance checkout so the packages include only production dependencies.

```sh
composer install --no-dev
```

Run the command for each format you need. All targets use [gtk4-app.json](gtk4-app.json) and write packages to `dist/`.

| Format | Command | Requirements |
| --- | --- | --- |
| PHAR | `gtk4-build phar` | Run the archive with the same PHP extensions and GStreamer plugins as a source checkout. |
| RPM | `gtk4-build rpm` | Install `rpm-build` to build the package. Fedora users can build the [companion php-gtk4 RPM](https://github.com/ChernegaSergiy/php-gtk4-builder/blob/main/examples/php-gtk4.spec) and install both RPMs together. |
| Flatpak | `gtk4-build flatpak` | Install Flatpak, flatpak-builder and the GNOME 50 SDK and runtime. The sandbox allows audio playback and read-only access to the Music directory. |
| AppImage | `gtk4-build appimage` | Install GCC, pkg-config, GStreamer development files and the plugins listed in the configuration. Enable GTK4, FFI, PDO and PDO SQLite in the build PHP and install their shared modules in its extension directory. |

To prepare the Flatpak environment with Flathub configured, run `flatpak install --user flathub org.gnome.Sdk//50 org.gnome.Platform//50`. Codance leaves runtime installation and updates to you.

## Listening

- Open an album or artist to play all tracks, shuffle the selection or start with a particular song.
- Click the cover in the bottom bar to open **Now playing**. Drag the position slider to seek or use the ten-second skip buttons. Open the speaker menu for volume and toggle repeat to loop the current track.
- Click the artist or album name in **Now playing** to open its page. Use the star to add or remove the current track from **Favorites**.
- Select a search result to play it without losing the rest of your queue. Use the song menu to play a track next, move it to the end or replace the queue with the displayed list. **Clear upcoming** keeps the current track and its history.
- Press **Previous** after three seconds to restart the current song. Press it again near the start to go back one track.
- Control playback from a desktop media panel or through `playerctl -p Codance` on the session bus. For example, run `playerctl -p Codance play-pause` to toggle playback.
- Star songs to add them to **Favorites**. In demo mode, the two sample playlists split the collection into alternating tracks.
- Use the magnifying glass to search titles, albums and artists. The information button opens the native **About Codance** dialog.

| Album | Now Playing |
| :---: | :---: |
| ![Album detail with Play all and Shuffle](docs/screenshots/album.png) | ![Playback progress and controls](docs/screenshots/playing.png) |
| **Play Queue** | **Search** |
| ![Queue with track removal controls](docs/screenshots/queue.png) | ![Artist search results](docs/screenshots/search.png) |

### Compact windows

At 800 pixels wide or less the sidebar becomes an overlay. The transport stays centered, with the cover acting as a shortcut to the full player. A loading indicator occupies the same space as the seek slider until the track duration is known.

<img src="docs/screenshots/compact.png" width="340" alt="Compact album browser with the playback controls centered">

## Local files and scope

Codance scans MP3, FLAC, M4A, Ogg, Opus and WAV files recursively. Codance reads embedded tags and falls back to `Artist/Album/Track.ext` for missing labels. It caches embedded JPEG and PNG covers in `$XDG_CACHE_HOME/codance/covers/` (normally `~/.cache/codance/covers/`). For tracks without embedded artwork, place `cover.jpg`, `folder.jpg` or `front.png` beside the music files.

Now Playing uses embedded performer photos before falling back to `artist.jpg` beside the tracks, then to the most common cover from the artist’s own releases. If none is available, Codance uses artwork from guest appearances before showing initials. Use a folder with a single primary artist for `artist.jpg`. Codance shares the photo across that artist’s tracks after a rescan. For collaborations, set the picture description to the credited performer’s name. Portraits stay local.

Your library saves favorites in the order you star them. Removing a folder from the library also removes its favorites. Temporarily unavailable folders keep their favorites. Demo mode and folders opened directly on the command line keep their own temporary queue and favorites.

### Resume playback

Codance reopens your last library screen with the saved queue, track, volume and repeat setting. Press **Play** to continue from the saved position. Playback stays paused until you request it. If the startup scan is still checking your saved position, playback waits for the scan to finish.

Codance saves changes to playback controls and the queue immediately, records a checkpoint about every five seconds during playback and saves again when you close the window. After an unexpected exit, the latest checkpoint is used.

The scanner checks the saved track’s media fingerprint. Editing tags without changing the encoded audio preserves the position for MP3, FLAC, M4A (AAC), Ogg Vorbis, Opus and PCM WAV. Re-encoding the same recording can change its fingerprint. A different fingerprint or a position beyond the duration resets playback to the beginning. If the duration remains unknown after five seconds, playback starts from the beginning. Deleted songs are skipped. Tracks on temporarily unavailable drives return to the queue after the drive is reconnected and the library is rescanned.

Demo audio is generated on first play and cached in `$XDG_CACHE_HOME/codance/demo/` (normally `~/.cache/codance/demo/`). Music files stay untouched.

The `.album-cover` rule in [style.css](resources/style.css) sets the corner radius to 5.5% of the cover size.

The library remains browsable without the audio backend.

![About Codance](docs/screenshots/about.png)

## Testing

Codance uses PHPUnit 10.5. Tests mirror the source directories under `tests/Unit/` and `tests/Integration/`. For example, `src/Playback/Queue.php` is covered by `tests/Unit/Playback/QueueTest.php`.

Install development dependencies with `composer install`. When using a local extension build, keep `PHP_INI_SCAN_DIR` exported so isolated PHPUnit processes inherit the same configuration.

### Unit Tests

Run the unit tests without GTK, GStreamer or a display:

```sh
composer test:unit
```

### Integration Tests

The integration suite requires PHP CLI with PCNTL and FFI, php-gtk4, GStreamer with playbin and WAV support, FFmpeg for generating media fixtures, `dbus-run-session`, `playerctl` and a display. The tests generate temporary audio files, compare fingerprints after tag edits and audio replacement, and use silent PCM samples for playback.

```sh
composer test:integration
```

### Full Suite and Coverage

Run both suites with `composer test`. With Xdebug installed, `composer test:coverage` enables coverage mode, prints line coverage for `src/` and writes a Clover report to `clover.xml`. On a headless system, run either command under Xvfb:

```sh
xvfb-run -a composer test
xvfb-run -a composer test:coverage
```

## Contributing

Contributions are welcome and appreciated! Here's how you can contribute:

1. Fork the project
2. Create your feature branch (`git checkout -b feature/AmazingFeature`)
3. Commit your changes (`git commit -m 'Add some AmazingFeature'`)
4. Push to the branch (`git push origin feature/AmazingFeature`)
5. Open a Pull Request

Please make sure to update tests as appropriate and adhere to the existing coding style.

## License

This project is licensed under the CSSM Unlimited License v2.0 (CSSM-ULv2). See the [LICENSE](LICENSE) file for details.
