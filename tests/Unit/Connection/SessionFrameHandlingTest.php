<?php

declare(strict_types=1);

namespace AMQP10\Tests\Connection;

use AMQP10\Connection\ReceiverLink;
use AMQP10\Connection\SenderLink;
use AMQP10\Connection\Session;
use AMQP10\Exception\ConnectionClosedException;
use AMQP10\Exception\LinkRefusedException;
use AMQP10\Messaging\Message;
use AMQP10\Messaging\Publisher;
use AMQP10\Protocol\Descriptor;
use AMQP10\Protocol\FrameBuilder;
use AMQP10\Protocol\FrameParser;
use AMQP10\Protocol\PerformativeEncoder;
use AMQP10\Protocol\TypeDecoder;
use AMQP10\Tests\Mocks\Frames;
use AMQP10\Tests\Mocks\TransportMock;
use PHPUnit\Framework\TestCase;

class SessionFrameHandlingTest extends TestCase
{
    /** @return array{TransportMock, Session} */
    private function makeSession(float $timeout = 1.0): array
    {
        $mock = new TransportMock();
        $mock->connect('amqp://test');
        $mock->queueIncoming(PerformativeEncoder::begin(channel: 0, remoteChannel: 0));
        $session = new Session($mock, channel: 0, timeout: $timeout);
        $session->begin();
        $mock->clearSent();

        return [$mock, $session];
    }

    private function senderAttachReply(int $handle = 0, ?string $target = '/queues/q'): string
    {
        return PerformativeEncoder::attach(
            channel: 0,
            name: 'l',
            handle: $handle,
            role: PerformativeEncoder::ROLE_RECEIVER,
            source: '',
            target: $target,
        );
    }

    public function test_next_frame_never_returns_heartbeat_frames(): void
    {
        [$mock, $session] = $this->makeSession();
        $mock->queueIncoming(FrameBuilder::heartbeat());
        $mock->queueIncoming(PerformativeEncoder::flow(0, 0, 10, 0, 10, 0, 0, 5));

        $frames = [];
        for ($i = 0; $i < 5; $i++) {
            $frame = $session->nextFrame();
            if ($frame !== null) {
                $frames[] = $frame;
            }
        }

        $this->assertCount(1, $frames);
        $perf = (new TypeDecoder(FrameParser::extractBody($frames[0])))->decode();
        $this->assertSame(Descriptor::FLOW, $perf['descriptor']);
    }

    public function test_publisher_ignores_heartbeat_received_while_awaiting_outcome(): void
    {
        [$mock, $session] = $this->makeSession();
        $mock->queueIncoming($this->senderAttachReply());
        $mock->queueIncoming(Frames::credit());
        // The heartbeat arrives while the publisher is awaiting its outcome.
        $mock->queueAfterSending(Descriptor::TRANSFER, FrameBuilder::heartbeat() . PerformativeEncoder::disposition(
            channel: 0,
            role: PerformativeEncoder::ROLE_RECEIVER,
            first: 0,
            state: PerformativeEncoder::accepted(),
        ));

        $outcome = (new Publisher($session, '/queues/q'))->send(new Message('x'));

        $this->assertTrue($outcome->isAccepted());
    }

    public function test_broker_close_frame_throws_connection_closed_with_error_description(): void
    {
        [$mock, $session] = $this->makeSession();
        $mock->queueIncoming(PerformativeEncoder::close(0, 'amqp:connection:forced', 'shutting down'));

        try {
            for ($i = 0; $i < 5; $i++) {
                $session->nextFrame();
            }
            $this->fail('Expected ConnectionClosedException');
        } catch (ConnectionClosedException $e) {
            $this->assertStringContainsString('amqp:connection:forced', $e->getMessage());
            $this->assertStringContainsString('shutting down', $e->getMessage());
        }
    }

    public function test_broker_close_while_awaiting_attach_throws_connection_closed(): void
    {
        [$mock, $session] = $this->makeSession();
        $mock->queueIncoming(PerformativeEncoder::close(0, 'amqp:internal-error', 'boom'));

        $this->expectException(ConnectionClosedException::class);
        (new SenderLink($session, name: 'l', target: '/queues/q'))->attach();
    }

    public function test_refused_sender_link_throws_link_refused_with_broker_error(): void
    {
        [$mock, $session] = $this->makeSession();
        // A refusing broker answers ATTACH with a null target, then DETACHes with an error (spec §2.6.3).
        $mock->queueIncoming($this->senderAttachReply(target: null));
        $mock->queueIncoming(PerformativeEncoder::detach(0, 0, true, 'amqp:not-found', "no queue 'x'"));

        try {
            (new SenderLink($session, name: 'l', target: '/queues/x'))->attach();
            $this->fail('Expected LinkRefusedException');
        } catch (LinkRefusedException $e) {
            $this->assertStringContainsString('amqp:not-found', $e->getMessage());
            $this->assertStringContainsString("no queue 'x'", $e->getMessage());
        }
    }

    public function test_refused_receiver_link_throws_link_refused(): void
    {
        [$mock, $session] = $this->makeSession();
        $mock->queueIncoming(PerformativeEncoder::attach(
            channel: 0,
            name: 'l',
            handle: 0,
            role: PerformativeEncoder::ROLE_SENDER,
            source: null,
            target: null,
        ));
        $mock->queueIncoming(PerformativeEncoder::detach(0, 0, true, 'amqp:not-found', 'nope'));

        $this->expectException(LinkRefusedException::class);
        (new ReceiverLink($session, name: 'l', source: '/queues/x'))->attach();
    }

    public function test_stale_detach_for_other_handle_does_not_fail_attach(): void
    {
        [$mock, $session] = $this->makeSession();
        $session->allocateHandle(); // handle 0 belonged to an earlier, closed link
        $mock->queueIncoming(PerformativeEncoder::detach(0, 0));
        $mock->queueIncoming($this->senderAttachReply(handle: 1));

        $link = new SenderLink($session, name: 'l', target: '/queues/q');
        $link->attach();

        $this->assertTrue($link->isAttached());
    }
}
