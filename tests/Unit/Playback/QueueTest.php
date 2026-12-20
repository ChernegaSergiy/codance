<?php

declare(strict_types=1);

namespace Codance\Tests\Unit\Playback;

use Codance\Playback\Queue;
use PHPUnit\Framework\TestCase;

final class QueueTest extends TestCase
{
    public function testPlayNowPreservesUpcomingTracks() : void
    {
        $queue = new Queue([3, 8, 15]);
        $queue->playNow(27);
        self::assertSame(27, $queue->current());
        self::assertSame([3, 27, 8, 15], $queue->ids());
        self::assertTrue($queue->append(8));
        self::assertSame([3, 27, 15, 8], $queue->ids());
        self::assertFalse($queue->append(27));
        $queue->clearUpcoming();
        self::assertSame([3, 27], $queue->ids());
    }

    public function testIndexedQueueStartsWithTheFirstAvailableTrack() : void
    {
        $queue = new Queue([25, 4, 53]);
        self::assertSame(25, $queue->current());
        self::assertTrue($queue->step(1));
        self::assertSame(4, $queue->current());
        self::assertFalse((new Queue([]))->step(1));
    }

    public function testSteppingRespectsBothBoundaries() : void
    {
        $queue = new Queue([0, 1, 2, 3]);
        self::assertSame(0, $queue->current());
        self::assertFalse($queue->step(-1, false));
        self::assertSame(0, $queue->current());

        self::assertTrue($queue->step(1));
        self::assertSame(1, $queue->current());
        self::assertTrue($queue->step(-1));
        self::assertTrue($queue->step(-1));
        self::assertSame(3, $queue->current());

        self::assertFalse($queue->step(1, false));
        self::assertSame(3, $queue->current());
        self::assertTrue($queue->step(1));
        self::assertSame(0, $queue->current());
    }

    public function testPlayNextMovesRatherThanDuplicatesATrack() : void
    {
        $queue = new Queue([0, 1, 2, 3]);
        self::assertTrue($queue->playNext(2));
        self::assertFalse($queue->playNext(0));
        self::assertSame([0, 2, 1, 3], $queue->ids());

        $queue->remove(1);
        self::assertSame([0, 2, 3], $queue->ids());
        $queue->play(3, [3, 1]);
        self::assertSame(3, $queue->current());
        self::assertSame([3, 1], $queue->ids());
    }
}
