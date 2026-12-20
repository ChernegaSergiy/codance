<?php

declare(strict_types=1);

namespace Codance\Audio;

use FFI;
use RuntimeException;
use Throwable;

final class Audio
{
    private FFI $gst;
    private $pipeline = null;
    private $bus;
    private $callback;
    private int $timer = 0;

    public bool $playing = false;
    public float $elapsed = 0;
    public float $length = 0;
    private int $seekDeadline = 0;
    private ?float $pendingSeek = null;
    private float $volume = 0.65;

    public function __construct()
    {
        $this->gst = FFI::cdef(<<<'C'
            void gst_init(int *, char ***);
            void *gst_element_factory_make(const char *, const char *);
            void g_object_set(void *, const char *, ...);
            int gst_element_set_state(void *, int);
            int gst_element_query_position(void *, int, int64_t *);
            int gst_element_query_duration(void *, int, int64_t *);
            int gst_element_seek_simple(void *, int, int, int64_t);
            void *gst_element_get_bus(void *);
            void *gst_bus_pop_filtered(void *, unsigned int);
            void *gst_message_get_structure(void *);
            void gst_message_unref(void *);
            void gst_object_unref(void *);
            unsigned int g_timeout_add(unsigned int, int (*)(void *), void *);
            int g_source_remove(unsigned int);
        C, 'libgstreamer-1.0.so.0');

        $this->gst->gst_init(null, null);
    }

    public function watch(callable $tick) : void
    {
        $this->callback = function () use ($tick) {
            try {
                $ended = false;

                if ($this->pipeline && ($this->playing || ! $this->length)) {
                    $out = $this->gst->new('int64_t');

                    // GST_FORMAT_TIME uses nanoseconds. Poll on the GTK main thread.
                    if (null === $this->pendingSeek && $this->gst->gst_element_query_position($this->pipeline, 3, FFI::addr($out))) {
                        $this->elapsed = $out->cdata / 1e9;
                    }

                    if (
                        $this->gst->gst_element_query_duration($this->pipeline, 3, FFI::addr($out))
                        && $out->cdata > 0
                    ) {
                        $this->length = $out->cdata / 1e9;
                    }

                    if (null !== $this->pendingSeek && ($this->length > 0 || hrtime(true) >= $this->seekDeadline)) {
                        $target = $this->pendingSeek;
                        $this->pendingSeek = null;
                        $this->elapsed = 0;
                        if ($target < $this->length) {
                            $this->seek($target);
                        }
                        if ($this->playing && ! $this->gst->gst_element_set_state($this->pipeline, 4)) {
                            throw new RuntimeException('Could not resume audio output');
                        }
                    }

                    $msg = $this->gst->gst_bus_pop_filtered($this->bus, 3); // EOS | ERROR

                    if ($msg) {
                        $error = null !== $this->gst->gst_message_get_structure($msg);
                        $this->gst->gst_message_unref($msg);
                        $this->stop();

                        if ($error) {
                            throw new RuntimeException(
                                'Cannot play this file. Check the GStreamer codecs and audio output.'
                            );
                        }

                        $ended = true;
                    }
                }

                $tick($ended, null);
            } catch (Throwable $e) {
                $this->stop();
                $tick(false, $e->getMessage());
            }

            return 1;
        };

        $this->timer = $this->gst->g_timeout_add(350, $this->callback, null);
    }

    public function start(string $file, float $resume = 0.0) : void
    {
        $this->stop();

        $this->pipeline = $this->gst->gst_element_factory_make('playbin', null);

        if (! $this->pipeline) {
            throw new RuntimeException('GStreamer playbin is missing');
        }

        $this->bus = $this->gst->gst_element_get_bus($this->pipeline);
        $uri = 'file://' . str_replace('%2F', '/', rawurlencode(realpath($file)));
        $this->gst->g_object_set($this->pipeline, 'uri', $uri, null);

        $this->volume($this->volume);
        if ($resume > 0) {
            // Preroll in PAUSED so the beginning is never audible before the seek.
            $this->seekDeadline = hrtime(true) + 5000000000;
            $this->pendingSeek = $this->elapsed = $resume;
            $this->playing = true;
            if (! $this->gst->gst_element_set_state($this->pipeline, 3)) {
                $this->stop();
                throw new RuntimeException('Could not prepare audio output');
            }
        } else {
            $this->toggle();
        }
    }

    public function toggle() : void
    {
        if (! $this->pipeline) {
            return;
        }

        if (null !== $this->pendingSeek) {
            $this->playing = ! $this->playing;
            return;
        }

        if (! $this->gst->gst_element_set_state($this->pipeline, $this->playing ? 3 : 4)) {
            $this->stop();
            throw new RuntimeException('Could not open audio output');
        }

        $this->playing = ! $this->playing;
    }

    public function loaded() : bool
    {
        return null !== $this->pipeline;
    }

    public function seek(float $seconds) : void
    {
        if (! $this->loaded() || ! $this->length) {
            return;
        }

        $target = max(0, min($this->length, $this->elapsed + $seconds));

        if ($this->gst->gst_element_seek_simple($this->pipeline, 3, 1, (int) ($target * 1e9))) {
            $this->elapsed = $target;
        }
    }

    public function volume(float $level) : void
    {
        $this->volume = max(0, min(1, $level));

        if ($this->pipeline) {
            $this->gst->g_object_set($this->pipeline, 'volume', $this->volume, null);
        }
    }

    public function stop() : void
    {
        if ($this->pipeline) {
            $this->gst->gst_element_set_state($this->pipeline, 1);
            $this->gst->gst_object_unref($this->bus);
            $this->gst->gst_object_unref($this->pipeline);
            $this->pipeline = null;
        }

        $this->pendingSeek = null;
        $this->playing = false;
        $this->elapsed = $this->length = 0;
    }

    public function shutdown() : void
    {
        if ($this->timer) {
            $this->gst->g_source_remove($this->timer);
        }

        $this->timer = 0;
        $this->stop();
    }
}
