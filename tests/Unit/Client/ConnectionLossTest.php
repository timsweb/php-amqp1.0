<?php

declare(strict_types=1);

namespace AMQP10\Tests\Client;

use AMQP10\Client\Client;
use AMQP10\Connection\Session;
use AMQP10\Exception\ConnectionFailedException;
use AMQP10\Messaging\Consumer;
use AMQP10\Messaging\InboundMessage;
use AMQP10\Messaging\Message;
use AMQP10\Messaging\MessageEncoder;
use AMQP10\Messaging\Publisher;
use AMQP10\Protocol\FrameBuilder;
use AMQP10\Protocol\PerformativeEncoder;
use AMQP10\Tests\Mocks\ClientMock;
use AMQP10\Tests\Mocks\TransportMock;
use PHPUnit\Framework\TestCase;

class ConnectionLossTest extends TestCase
{
    private static function queueHandshake(TransportMock $mock): void
    {
        $mock->queueIncoming(FrameBuilder::saslProtocolHeader());
        $mock->queueIncoming(PerformativeEncoder::saslMechanisms(['PLAIN']));
        $mock->queueIncoming(PerformativeEncoder::saslOutcome(0));
        $mock->queueIncoming(FrameBuilder::amqpProtocolHeader());
        $mock->queueIncoming(PerformativeEncoder::open(containerId: 'server'));
        $mock->queueIncoming(PerformativeEncoder::begin(channel: 0, remoteChannel: 0));
    }

    private static function receiverAttachReply(): string
    {
        return PerformativeEncoder::attach(
            channel: 0,
            name: 'recv',
            handle: 0,
            role: PerformativeEncoder::ROLE_SENDER,
            source: '/queues/q',
            target: null,
            initialDeliveryCount: 0,
        );
    }

    private static function transfer(string $body, int $id): string
    {
        return PerformativeEncoder::transfer(
            channel: 0,
            handle: 0,
            deliveryId: $id,
            deliveryTag: pack('N', $id),
            messagePayload: MessageEncoder::encode(new Message($body)),
        );
    }

    public function test_close_on_a_dead_connection_does_not_throw(): void
    {
        $mock = new TransportMock();
        self::queueHandshake($mock);
        $client = (new Client('amqp://guest:guest@localhost/', transport: $mock))->connect();
        $mock->failSends();

        $client->close();

        $this->assertFalse($client->isConnected());
    }

    public function test_publisher_reports_connection_loss_as_connection_failure(): void
    {
        $mock = new TransportMock();
        $mock->connect('amqp://test');
        $mock->queueIncoming(PerformativeEncoder::begin(channel: 0, remoteChannel: 0));
        $session = new Session($mock, channel: 0);
        $session->begin();
        $mock->queueIncoming(PerformativeEncoder::attach(
            channel: 0,
            name: 'l',
            handle: 0,
            role: PerformativeEncoder::ROLE_RECEIVER,
            source: '',
            target: '/queues/q',
        ));
        $publisher = new Publisher($session, '/queues/q', timeout: 1.0);
        $mock->disconnect();

        // ConnectionFailedException is what PublisherBuilder::withReconnect() retries on.
        $this->expectException(ConnectionFailedException::class);
        $publisher->send(new Message('x'));
    }

    public function test_consumer_with_reconnect_recovers_from_connection_loss(): void
    {
        $mock = new TransportMock();
        $mock->connect('amqp://test');
        $mock->queueIncoming(PerformativeEncoder::begin(channel: 0, remoteChannel: 0));
        $session = new Session($mock, channel: 0);
        $session->begin();
        $mock->queueIncoming(self::receiverAttachReply());
        $mock->queueIncoming(self::transfer('before', 0));

        $client = new class ($session, $mock) extends ClientMock {
            public int $reconnects = 0;

            public function __construct(Session $session, private readonly TransportMock $mock)
            {
                parent::__construct($session);
            }

            public function reconnect(): static
            {
                $this->reconnects++;
                $this->mock->connect('amqp://test');
                $this->mock->queueIncoming(ConnectionLossTestFrames::attach());
                $this->mock->queueIncoming(ConnectionLossTestFrames::transfer('after'));

                return $this;
            }
        };

        $consumer = new Consumer($client, '/queues/q', idleTimeout: 1.0, reconnectRetries: 2, reconnectBackoffMs: 1);
        $seen = [];
        $consumer->run(function (InboundMessage $m) use (&$seen, $mock, $consumer): void {
            $seen[] = $m->body();
            if ($m->body() === 'before') {
                $mock->disconnect(); // broker goes away
            } else {
                $consumer->stop();
            }
        });

        $this->assertSame(['before', 'after'], $seen);
        $this->assertSame(1, $client->reconnects);
    }

    /** Final-review regression: broker CLOSE must be visible through Client::isConnected(). */
    public function test_client_reports_disconnected_after_broker_closes_connection(): void
    {
        $mock = new TransportMock();
        $mock->queueIncoming(FrameBuilder::saslProtocolHeader());
        $mock->queueIncoming(PerformativeEncoder::saslMechanisms(['PLAIN']));
        $mock->queueIncoming(PerformativeEncoder::saslOutcome(0));
        $mock->queueIncoming(FrameBuilder::amqpProtocolHeader());
        $mock->queueIncoming(PerformativeEncoder::open(containerId: 'server'));
        $mock->queueIncoming(PerformativeEncoder::begin(channel: 0, remoteChannel: 0));
        $client = (new Client('amqp://guest:guest@localhost/', transport: $mock))->withTimeout(0.5)->connect();
        $mock->queueIncoming(PerformativeEncoder::close(0, 'amqp:connection:forced', 'admin closed'));

        try {
            $client->session()->pump(0.05);
            $this->fail('Expected the broker CLOSE to surface');
        } catch (\AMQP10\Exception\ConnectionClosedException) {
        }

        $this->assertFalse($client->isConnected());
    }
}

/** Frame factories usable from the anonymous client class above. */
final class ConnectionLossTestFrames
{
    public static function attach(): string
    {
        return PerformativeEncoder::attach(
            channel: 0,
            name: 'recv',
            handle: 1,
            role: PerformativeEncoder::ROLE_SENDER,
            source: '/queues/q',
            target: null,
            initialDeliveryCount: 0,
        );
    }

    public static function transfer(string $body): string
    {
        return PerformativeEncoder::transfer(
            channel: 0,
            handle: 1,
            deliveryId: 0,
            deliveryTag: "\x00",
            messagePayload: MessageEncoder::encode(new Message($body)),
        );
    }
}
