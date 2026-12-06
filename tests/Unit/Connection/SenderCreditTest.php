<?php

declare(strict_types=1);

namespace AMQP10\Tests\Connection;

use AMQP10\Connection\SenderLink;
use AMQP10\Connection\Session;
use AMQP10\Exception\MessageTimeoutException;
use AMQP10\Protocol\Descriptor;
use AMQP10\Tests\Mocks\Frames;
use AMQP10\Tests\Mocks\SentFrames;
use AMQP10\Tests\Mocks\TransportMock;
use PHPUnit\Framework\TestCase;

class SenderCreditTest extends TestCase
{
    /** @return array{TransportMock, Session, SenderLink} */
    private function attachedSender(int $credit, int $maxFrameSize = 65536): array
    {
        $mock = new TransportMock();
        $mock->connect('amqp://test');
        $mock->queueIncoming(Frames::beginReply());
        $session = new Session($mock, channel: 0, timeout: 0.2);
        $session->begin();
        $mock->queueIncoming(Frames::senderAttachReply() . Frames::credit(credit: $credit));
        $sender = new SenderLink($session, name: 's', target: '/queues/q', sndSettleMode: 1, maxFrameSize: $maxFrameSize);
        $sender->attach();
        $mock->clearSent();

        return [$mock, $session, $sender];
    }

    public function test_transfer_waits_for_credit_then_times_out(): void
    {
        [$mock, , $sender] = $this->attachedSender(credit: 1);

        $sender->transfer('first');

        $this->expectException(MessageTimeoutException::class);
        $sender->transfer('second');
    }

    public function test_transfer_proceeds_once_broker_grants_more_credit(): void
    {
        [$mock, , $sender] = $this->attachedSender(credit: 1);
        $sender->transfer('first');

        $mock->queueIncoming(Frames::credit(credit: 1, deliveryCount: 1));
        $sender->transfer('second');

        $this->assertCount(2, SentFrames::performatives($mock, Descriptor::TRANSFER));
    }

    public function test_flow_credit_is_relative_to_delivery_count(): void
    {
        [$mock, $session, $sender] = $this->attachedSender(credit: 3);
        $sender->transfer('a');
        $sender->transfer('b');
        $sender->transfer('c');

        // Broker last saw delivery-count 1 and grants 5 from there: 1 + 5 - 3 = 3 left.
        $mock->queueIncoming(Frames::credit(credit: 5, deliveryCount: 1));
        $session->pump(0.05);

        $this->assertSame(3, $sender->credit());
    }

    public function test_large_message_consumes_one_credit_and_n_window_units(): void
    {
        [$mock, $session, $sender] = $this->attachedSender(credit: 2, maxFrameSize: 150);

        $sender->transfer(str_repeat('x', 250)); // chunk size 100 => 3 frames

        $this->assertSame(1, $sender->credit());
        $this->assertCount(3, SentFrames::performatives($mock, Descriptor::TRANSFER));
        $this->assertSame(3, $session->nextTransferId(), 'each TRANSFER frame consumes one transfer-id');
    }
}
