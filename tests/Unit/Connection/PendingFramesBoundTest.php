<?php

declare(strict_types=1);

namespace AMQP10\Tests\Connection;

use AMQP10\Connection\Session;
use AMQP10\Protocol\FrameParser;
use AMQP10\Protocol\TypeDecoder;
use AMQP10\Tests\Mocks\Frames;
use AMQP10\Tests\Mocks\TransportMock;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/** Frames no link claims must not accumulate for the life of a long-running process. */
class PendingFramesBoundTest extends TestCase
{
    /** @return array{TransportMock, Session} */
    private function session(): array
    {
        $mock = new TransportMock();
        $mock->connect('amqp://test');
        $mock->queueIncoming(Frames::beginReply());
        $session = new Session($mock, channel: 0, timeout: 0.2);
        $session->begin();

        return [$mock, $session];
    }

    private static function drain(Session $session): void
    {
        while ($session->pump(0.01)) {
        }
    }

    private static function pendingCount(Session $session): int
    {
        $pending = (new ReflectionProperty(Session::class, 'pendingFrames'))->getValue($session);

        return is_array($pending) ? count($pending) : -1;
    }

    public function test_disposition_for_a_delivery_nobody_awaits_is_not_retained(): void
    {
        [$mock, $session] = $this->session();
        // e.g. the outcome of a publish that already timed out
        $mock->queueIncoming(Frames::accepted(5));
        self::drain($session);

        $this->assertSame(0, self::pendingCount($session));
    }

    public function test_unclaimed_frames_are_capped_keeping_the_newest(): void
    {
        [$mock, $session] = $this->session();
        // link FLOWs for handles nobody registered: the kind of frame that stays pending
        for ($handle = 1000; $handle < 3000; $handle++) {
            $mock->queueIncoming(Frames::credit(handle: $handle));
        }
        self::drain($session);

        $this->assertLessThanOrEqual(Session::MAX_PENDING_FRAMES, self::pendingCount($session));
        $last = null;
        while (($frame = $session->nextFrame(0.01)) !== null) {
            $last = $frame;
        }
        $this->assertNotNull($last);
        $performative = (new TypeDecoder(FrameParser::extractBody($last)))->decode();
        $this->assertSame(2999, $performative['value'][4], 'the newest frame must survive the cap');
    }
}
