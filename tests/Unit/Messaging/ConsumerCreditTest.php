<?php

declare(strict_types=1);

namespace AMQP10\Tests\Messaging;

use AMQP10\Connection\Session;
use AMQP10\Messaging\Consumer;
use AMQP10\Messaging\Message;
use AMQP10\Messaging\MessageEncoder;
use AMQP10\Protocol\Descriptor;
use AMQP10\Protocol\FrameParser;
use AMQP10\Protocol\PerformativeEncoder;
use AMQP10\Protocol\TypeDecoder;
use AMQP10\Tests\Mocks\ClientMock;
use AMQP10\Tests\Mocks\TransportMock;
use PHPUnit\Framework\TestCase;

class ConsumerCreditTest extends TestCase
{
    /** @return array{TransportMock, ClientMock} */
    private function attachedClient(int $messages): array
    {
        $mock = new TransportMock();
        $mock->connect('amqp://test');
        $mock->queueIncoming(PerformativeEncoder::begin(channel: 0, remoteChannel: 0));
        $session = new Session($mock, channel: 0);
        $session->begin();
        $mock->queueIncoming(PerformativeEncoder::attach(
            channel: 0,
            name: 'recv',
            handle: 0,
            role: PerformativeEncoder::ROLE_SENDER,
            source: '/queues/q',
            target: null,
            initialDeliveryCount: 0,
        ));
        for ($i = 0; $i < $messages; $i++) {
            $mock->queueIncoming(PerformativeEncoder::transfer(
                channel: 0,
                handle: 0,
                deliveryId: $i,
                deliveryTag: pack('N', $i),
                messagePayload: MessageEncoder::encode(new Message("m$i")),
            ));
        }
        $mock->clearSent();

        return [$mock, new ClientMock($session)];
    }

    /** @return array<int, array{deliveryCount: int, linkCredit: int}> */
    private function sentFlows(TransportMock $mock): array
    {
        $parser = new FrameParser();
        $parser->feed($mock->sent());
        $flows = [];
        foreach ($parser->readyFrames() as $frame) {
            $perf = (new TypeDecoder(FrameParser::extractBody($frame)))->decode();
            if (($perf['descriptor'] ?? null) === Descriptor::FLOW) {
                $flows[] = ['deliveryCount' => $perf['value'][5], 'linkCredit' => $perf['value'][6]];
            }
        }

        return $flows;
    }

    public function test_credit_of_one_is_replenished_after_every_message(): void
    {
        [$mock, $client] = $this->attachedClient(3);
        $consumer = new Consumer($client, '/queues/q', credit: 1, idleTimeout: 0.2);

        $bodies = [];
        for ($i = 0; $i < 3; $i++) {
            $bodies[] = $consumer->receive()?->body();
        }

        $this->assertSame(['m0', 'm1', 'm2'], $bodies);
        $flows = $this->sentFlows($mock);
        // initial grant + one top-up after each delivery
        $this->assertSame(
            [
                ['deliveryCount' => 0, 'linkCredit' => 1],
                ['deliveryCount' => 1, 'linkCredit' => 1],
                ['deliveryCount' => 2, 'linkCredit' => 1],
                ['deliveryCount' => 3, 'linkCredit' => 1],
            ],
            $flows,
        );
    }

    public function test_replenishment_restores_the_full_credit_window(): void
    {
        [$mock, $client] = $this->attachedClient(2);
        $consumer = new Consumer($client, '/queues/q', credit: 4, idleTimeout: 0.2);

        $consumer->receive();
        $consumer->receive();

        // link-credit is absolute from delivery-count (spec §2.6.7): after 2 of 4 are used,
        // granting 4 at delivery-count 2 lets the broker send 4 more, not just the 2 remaining.
        $this->assertSame(['deliveryCount' => 2, 'linkCredit' => 4], $this->sentFlows($mock)[1] ?? null);
    }

    public function test_receive_never_blocks_on_transport_longer_than_remaining_idle_time(): void
    {
        [$mock, $client] = $this->attachedClient(0);
        $consumer = new Consumer($client, '/queues/q', credit: 1, idleTimeout: 0.2);
        $mock->readTimeouts = [];

        $this->assertNull($consumer->receive());

        // The first read fetches the ATTACH reply (bounded by the session timeout); every read
        // after that is an idle wait and must fit inside the idle timeout.
        $idleReads = array_slice($mock->readTimeouts, 1);
        $this->assertNotEmpty($idleReads);
        foreach ($idleReads as $timeout) {
            $this->assertNotNull($timeout, 'receive() must bound each transport read');
            $this->assertLessThanOrEqual(0.201, $timeout); // 1ms float tolerance
        }
    }
}
