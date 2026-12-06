<?php

declare(strict_types=1);

namespace AMQP10\Tests\Connection;

use AMQP10\Connection\ReceiverLink;
use AMQP10\Connection\SenderLink;
use AMQP10\Connection\Session;
use AMQP10\Messaging\Message;
use AMQP10\Messaging\Publisher;
use AMQP10\Tests\Mocks\Frames;
use AMQP10\Tests\Mocks\TransportMock;
use PHPUnit\Framework\TestCase;

class FrameRoutingTest extends TestCase
{
    /** @return array{TransportMock, Session} */
    private function session(): array
    {
        $mock = new TransportMock();
        $mock->connect('amqp://test');
        $mock->queueIncoming(Frames::beginReply());
        $session = new Session($mock, channel: 0, timeout: 0.5);
        $session->begin();

        return [$mock, $session];
    }

    public function test_transfer_for_consumer_is_kept_while_publisher_awaits_disposition(): void
    {
        [$mock, $session] = $this->session();
        $mock->queueIncoming(Frames::receiverAttachReply(handle: 0));
        $receiver = new ReceiverLink($session, name: 'r', source: '/queues/in');
        $receiver->attach();

        $mock->queueIncoming(Frames::senderAttachReply(handle: 1) . Frames::credit(handle: 1));
        $publisher = new Publisher($session, '/queues/out');

        // The consumer's message arrives while the publisher is waiting for its outcome.
        $mock->queueIncoming(Frames::transfer(handle: 0, deliveryId: 0, body: 'for-consumer'));
        $mock->queueIncoming(Frames::accepted(0));

        $this->assertTrue($publisher->send(new Message('x'))->isAccepted());
        $this->assertNotNull($receiver->takeTransfer(), 'the consumer\'s TRANSFER must not be discarded');
    }

    public function test_frames_routed_by_remote_handle(): void
    {
        [$mock, $session] = $this->session();
        // Our handle is 0; the broker picks handle 5 for its end of the link.
        $mock->queueIncoming(Frames::receiverAttachReply(handle: 5));
        $receiver = new ReceiverLink($session, name: 'r', source: '/queues/q');
        $receiver->attach();
        $this->assertSame(0, $receiver->handle());

        $mock->queueIncoming(Frames::transfer(handle: 5, deliveryId: 0));
        $session->pump(0.05);

        $this->assertNotNull($receiver->takeTransfer());
    }

    public function test_disposition_range_settles_every_delivery_in_range(): void
    {
        [$mock, $session] = $this->session();
        $mock->queueIncoming(Frames::senderAttachReply() . Frames::credit(credit: 10));
        $sender = new SenderLink($session, name: 's', target: '/queues/q');
        $sender->attach();
        $ids = [$sender->transfer('a'), $sender->transfer('b'), $sender->transfer('c')];

        $mock->queueIncoming(Frames::accepted(first: $ids[0], last: $ids[2]));
        $session->pump(0.05);

        foreach ($ids as $id) {
            $this->assertNotFalse($sender->takeDisposition($id), "delivery $id must be settled by the range");
        }
    }
}
