<?php

declare(strict_types=1);

namespace AMQP10\Tests\Messaging;

use AMQP10\Client\Client;
use AMQP10\Messaging\Message;
use AMQP10\Protocol\Descriptor;
use AMQP10\Protocol\FrameBuilder;
use AMQP10\Protocol\PerformativeEncoder;
use AMQP10\Tests\Mocks\Frames;
use AMQP10\Tests\Mocks\SentFrames;
use AMQP10\Tests\Mocks\TransportMock;
use PHPUnit\Framework\TestCase;

class PublisherReuseTest extends TestCase
{
    /** @return array{TransportMock, Client} */
    private function connectedClient(): array
    {
        $mock = new TransportMock();
        $mock->queueIncoming(FrameBuilder::saslProtocolHeader());
        $mock->queueIncoming(PerformativeEncoder::saslMechanisms(['PLAIN']));
        $mock->queueIncoming(PerformativeEncoder::saslOutcome(0));
        $mock->queueIncoming(FrameBuilder::amqpProtocolHeader());
        $mock->queueIncoming(PerformativeEncoder::open(containerId: 'server'));
        $mock->queueIncoming(Frames::beginReply());
        $client = (new Client('amqp://guest:guest@localhost/', transport: $mock))->withTimeout(0.5)->connect();
        $mock->clearSent();

        return [$mock, $client];
    }

    private function senderAttaches(TransportMock $mock): int
    {
        return count(array_filter(
            SentFrames::performatives($mock, Descriptor::ATTACH),
            static fn(array $attach): bool => $attach['value'][2] === PerformativeEncoder::ROLE_SENDER,
        ));
    }

    public function test_publish_builders_share_one_link_per_address(): void
    {
        [$mock, $client] = $this->connectedClient();
        $mock->queueAfterSending(Descriptor::ATTACH, Frames::senderAttachReply() . Frames::credit());
        $mock->queueAfterSending(Descriptor::TRANSFER, Frames::accepted(0));
        $mock->queueAfterSending(Descriptor::TRANSFER, Frames::accepted(1));

        $client->publish('/queues/q')->send(new Message('a'));
        $client->publish('/queues/q')->send(new Message('b'));

        $this->assertSame(1, $this->senderAttaches($mock), 'publish() must not open a link per call');
    }

    public function test_different_settle_modes_use_different_links(): void
    {
        [$mock, $client] = $this->connectedClient();
        $mock->queueAfterSending(Descriptor::ATTACH, Frames::senderAttachReply(handle: 0) . Frames::credit(handle: 0));
        $mock->queueAfterSending(Descriptor::TRANSFER, Frames::accepted(0));
        $mock->queueAfterSending(Descriptor::ATTACH, Frames::senderAttachReply(handle: 1) . Frames::credit(handle: 1));

        $client->publish('/queues/q')->send(new Message('confirmed'));
        $client->publish('/queues/q')->fireAndForget()->send(new Message('pre-settled'));

        $this->assertSame(2, $this->senderAttaches($mock));
    }

    public function test_closing_one_builder_does_not_break_another_on_the_same_address(): void
    {
        [$mock, $client] = $this->connectedClient();
        $mock->queueAfterSending(Descriptor::ATTACH, Frames::senderAttachReply(handle: 0) . Frames::credit(handle: 0));
        $mock->queueAfterSending(Descriptor::TRANSFER, Frames::accepted(0));
        $first = $client->publish('/queues/q');
        $second = $client->publish('/queues/q');
        $first->send(new Message('a'));

        $first->close();
        $mock->queueAfterSending(Descriptor::ATTACH, Frames::senderAttachReply(handle: 1) . Frames::credit(handle: 1));
        $mock->queueAfterSending(Descriptor::TRANSFER, Frames::accepted(1));

        $this->assertTrue($second->send(new Message('b'))->isAccepted());
    }
}
