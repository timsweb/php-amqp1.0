<?php

declare(strict_types=1);

namespace AMQP10\Tests\Connection;

use AMQP10\Connection\ReceiverLink;
use AMQP10\Connection\Session;
use AMQP10\Exception\MessageTimeoutException;
use AMQP10\Protocol\Descriptor;
use AMQP10\Tests\Mocks\Frames;
use AMQP10\Tests\Mocks\SentFrames;
use AMQP10\Tests\Mocks\TransportMock;
use PHPUnit\Framework\TestCase;

class SessionFlowControlTest extends TestCase
{
    /** @return array{TransportMock, Session} */
    private function begin(string $beginReply, int $incomingWindow = 2048): array
    {
        $mock = new TransportMock();
        $mock->connect('amqp://test');
        $mock->queueIncoming($beginReply);
        $session = new Session($mock, channel: 0, incomingWindow: $incomingWindow, timeout: 0.3);
        $session->begin();
        $mock->clearSent();

        return [$mock, $session];
    }

    public function test_begin_reply_initialises_next_incoming_id(): void
    {
        [$mock, $session] = $this->begin(Frames::beginReply(nextOutgoingId: 7));
        $mock->queueIncoming(Frames::receiverAttachReply());

        (new ReceiverLink($session, name: 'r', source: '/queues/q'))->attach();

        $flow = SentFrames::performatives($mock, Descriptor::FLOW)[0];
        $this->assertSame(7, $flow['value'][0], 'next-incoming-id must start at the broker\'s next-outgoing-id');
    }

    public function test_session_flow_sent_when_half_the_incoming_window_is_used(): void
    {
        [$mock, $session] = $this->begin(Frames::beginReply(), incomingWindow: 4);
        $mock->queueIncoming(Frames::receiverAttachReply());
        $link = new ReceiverLink($session, name: 'r', source: '/queues/q', initialCredit: 10);
        $link->attach();
        $mock->clearSent();

        $mock->queueIncoming(Frames::transfer(0, 0) . Frames::transfer(0, 1));
        $session->pump(0.05);

        $flows = SentFrames::performatives($mock, Descriptor::FLOW);
        $this->assertCount(1, $flows);
        $this->assertCount(4, $flows[0]['value'], 'session FLOW carries no handle');
        $this->assertSame(2, $flows[0]['value'][0]); // next-incoming-id
        $this->assertSame(4, $flows[0]['value'][1]); // incoming-window restored
        $this->assertNotNull($link->takeTransfer());
        $this->assertNotNull($link->takeTransfer());
    }

    public function test_outgoing_transfer_blocks_when_remote_window_exhausted(): void
    {
        [$mock, $session] = $this->begin(Frames::beginReply(incomingWindow: 1));

        $session->awaitOutgoingWindow(microtime(true) + 0.1);
        $this->assertSame(0, $session->nextTransferId());

        try {
            $session->awaitOutgoingWindow(microtime(true) + 0.1);
            $this->fail('Expected MessageTimeoutException while the broker\'s incoming window is exhausted');
        } catch (MessageTimeoutException) {
        }

        $mock->queueIncoming(Frames::sessionFlow(nextIncomingId: 1, incomingWindow: 5));
        $session->awaitOutgoingWindow(microtime(true) + 0.1);
        $this->assertSame(1, $session->nextTransferId());
    }
}
