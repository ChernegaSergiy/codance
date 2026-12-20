<?php

declare(strict_types=1);

namespace Codance\Desktop;

use Closure;
use FFI;
use RuntimeException;
use Throwable;

final class Mpris
{
    private const PATH = '/org/mpris/MediaPlayer2';
    private const ROOT = 'org.mpris.MediaPlayer2';
    private const PLAYER = self::ROOT . '.Player';
    private FFI $gio;
    private $bus;
    private $table;
    private array $registrations = [];
    private int $owner = 0;
    private array $properties = [];
    private int $position = 0;
    private string $trackPath = '';

    public function __construct(private Closure $command)
    {
        $this->gio = FFI::cdef(<<<'C'
            typedef struct {
                void (*method)(void*, const char*, const char*, const char*, const char*, void*, void*, void*);
                void *(*get)(void*, const char*, const char*, const char*, const char*, void**, void*);
                int (*set)(void*, const char*, const char*, const char*, const char*, void*, void**, void*);
                void *padding[8];
            } VTable;
            void *g_bus_get_sync(int, void*, void**);
            unsigned g_bus_own_name_on_connection(void*, const char*, int, void*, void*, void*, void*);
            void g_bus_unown_name(unsigned);
            void *g_dbus_node_info_new_for_xml(const char*, void**);
            void *g_dbus_node_info_lookup_interface(void*, const char*);
            void g_dbus_node_info_unref(void*);
            unsigned g_dbus_connection_register_object(void*, const char*, void*, VTable*, void*, void*, void**);
            int g_dbus_connection_unregister_object(void*, unsigned);
            int g_dbus_connection_emit_signal(void*, const char*, const char*, const char*, const char*, void*, void**);
            void g_dbus_method_invocation_return_value(void*, void*);
            void g_dbus_method_invocation_return_dbus_error(void*, const char*, const char*);
            void *g_variant_parse(void*, const char*, const char*, void*, void**);
            void *g_variant_ref_sink(void*);
            void g_variant_unref(void*);
            void *g_variant_get_child_value(void*, size_t);
            int64_t g_variant_get_int64(void*);
            double g_variant_get_double(void*);
            const char *g_variant_get_string(void*, size_t*);
            void g_object_unref(void*);
            C, 'libgio-2.0.so.0');

        $this->bus = $this->gio->g_bus_get_sync(2, null, null);
        if (! $this->bus) {
            throw new RuntimeException('No session bus');
        }
        $this->table = $this->gio->new('VTable');
        $this->table->method = function ($bus, $sender, $path, $interface, $name, $args, $invocation) {
            try {
                $this->invoke($name, $args);
                $this->gio->g_dbus_method_invocation_return_value($invocation, null);
            } catch (Throwable $e) {
                $this->gio->g_dbus_method_invocation_return_dbus_error($invocation, 'org.freedesktop.DBus.Error.Failed', $e->getMessage());
            }
        };
        $this->table->get = function ($bus, $sender, $path, $interface, $name) {
            try {
                $value = 'Position' === $name ? "int64 $this->position" : $this->properties[$name];
                return $this->variant($value);
            } catch (Throwable) {
                return null;
            }
        };
        $this->table->set = function ($bus, $sender, $path, $interface, $name, $value) {
            try {
                if ('Rate' === $name) {
                    return (int) (1.0 === $this->gio->g_variant_get_double($value));
                }
                ($this->command)($name, $this->gio->g_variant_get_double($value));
                return 1;
            } catch (Throwable) {
                return 0;
            }
        };

        $this->properties = [
            'CanQuit' => 'true', 'CanRaise' => 'true', 'HasTrackList' => 'false', 'Identity' => "'Codance'",
            'SupportedUriSchemes' => '@as []', 'SupportedMimeTypes' => '@as []',
            'Rate' => '1.0', 'MinimumRate' => '1.0', 'MaximumRate' => '1.0', 'CanControl' => 'true'
        ];
        $xml = file_get_contents(__DIR__ . '/mpris.xml');
        $node = $this->gio->g_dbus_node_info_new_for_xml($xml, null);
        if (! $node) {
            throw new RuntimeException('Invalid MPRIS interface');
        }
        try {
            foreach ([self::ROOT, self::PLAYER] as $interface) {
                $info = $this->gio->g_dbus_node_info_lookup_interface($node, $interface);
                $id = $this->gio->g_dbus_connection_register_object($this->bus, self::PATH, $info, FFI::addr($this->table), null, null, null);
                if (! $id) {
                    throw new RuntimeException('Cannot register MPRIS interface');
                }
                $this->registrations[] = $id;
            }
            $this->owner = $this->gio->g_bus_own_name_on_connection($this->bus, self::ROOT . '.Codance', 0, null, null, null, null);
        } catch (Throwable $e) {
            $this->close();
            throw $e;
        } finally {
            $this->gio->g_dbus_node_info_unref($node);
        }
    }

    private function variant(string $text)
    {
        $value = $this->gio->g_variant_parse(null, $text, null, null, null);
        if (! $value) {
            throw new RuntimeException('Invalid MPRIS value');
        }
        return $value;
    }

    private function invoke(string $name, $args) : void
    {
        if ('OpenUri' === $name) {
            throw new RuntimeException('Opening external URIs is not supported.');
        }
        if ('SetPosition' === $name) {
            $id = $this->gio->g_variant_get_child_value($args, 0);
            $matches = $this->gio->g_variant_get_string($id, null) === $this->trackPath;
            $this->gio->g_variant_unref($id);
            if (! $matches) {
                return;
            }
        }
        $seconds = 0;
        if ('Seek' === $name || 'SetPosition' === $name) {
            $value = $this->gio->g_variant_get_child_value($args, 'Seek' === $name ? 0 : 1);
            $seconds = $this->gio->g_variant_get_int64($value) / 1000000;
            $this->gio->g_variant_unref($value);
        }
        ($this->command)($name, $seconds);
    }

    private function emit(string $interface, string $signal, string $text) : void
    {
        $value = $this->gio->g_variant_ref_sink($this->variant($text));
        $this->gio->g_dbus_connection_emit_signal($this->bus, null, self::PATH, $interface, $signal, $value, null);
        $this->gio->g_variant_unref($value);
    }

    public function update(?array $track, int $id, string $status, float $volume, float $elapsed, float $length, bool $canSkip) : void
    {
        $this->position = (int) ($elapsed * 1000000);
        $this->trackPath = self::PATH . '/Track/' . $id;
        $metadata = [];
        if ($track) {
            $metadata[] = "'mpris:trackid': <objectpath '$this->trackPath'>";
            $metadata[] = "'mpris:length': <int64 " . (int) ($length * 1000000) . '>';
            foreach (['title', 'artist', 'album'] as $key) {
                $text = json_encode($track[$key], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                $metadata[] = "'xesam:$key': <" . ('artist' === $key ? "[$text]" : $text) . '>';
            }
            if (is_string($track['cover'])) {
                $uri = 'file://' . str_replace('%2F', '/', rawurlencode($track['cover']));
                $metadata[] = "'mpris:artUrl': <'$uri'>";
            }
        }
        $changes = [];
        $values = [
            'PlaybackStatus' => "'$status'", 'Volume' => json_encode($volume, JSON_PRESERVE_ZERO_FRACTION),
            'Metadata' => '@a{sv} {' . implode(',', $metadata) . '}',
            'CanPlay' => $track ? 'true' : 'false', 'CanPause' => $track ? 'true' : 'false',
            'CanGoNext' => $canSkip ? 'true' : 'false', 'CanGoPrevious' => $canSkip ? 'true' : 'false',
            'CanSeek' => $length > 0 ? 'true' : 'false'
        ];
        foreach ($values as $name => $value) {
            if (($this->properties[$name] ?? null) !== $value) {
                $changes[] = "'$name': <$value>";
            }
        }
        if ($changes) {
            $this->properties = $values + $this->properties;
            $this->emit('org.freedesktop.DBus.Properties', 'PropertiesChanged', "('" . self::PLAYER . "', {" . implode(',', $changes) . '}, @as [])');
        }
    }

    public function seeked() : void
    {
        $this->emit(self::PLAYER, 'Seeked', "(int64 $this->position,)");
    }

    public function close() : void
    {
        if ($this->owner) {
            $this->gio->g_bus_unown_name($this->owner);
            $this->owner = 0;
        }
        foreach ($this->registrations as $id) {
            $this->gio->g_dbus_connection_unregister_object($this->bus, $id);
        }
        $this->registrations = [];
        if ($this->bus) {
            $this->gio->g_object_unref($this->bus);
            $this->bus = null;
        }
    }
}
