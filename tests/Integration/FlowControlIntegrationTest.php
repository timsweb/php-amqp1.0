<?php

declare(strict_types=1);

namespace AMQP10\Tests\Integration;

use AMQP10\Address\AddressHelper;
use AMQP10\Client\Client;
use AMQP10\Management\QueueSpecification;
use AMQP10\Management\QueueType;
use AMQP10\Messaging\Message;
use Throwable;

/**
 * Long-running behaviour that depends on session/link flow control. Every scenario here failed
 * against RabbitMQ 4.2 before flow control was implemented (see CHANGELOG).
 */
class FlowControlIntegrationTest extends RabbitMqTestCase
{
    private const QUEUE = 'integ-flow-control';

    protected function setUp(): void
    {
        $this->runInEventLoop(function (): void {
            $client = $this->newClient()->connect();
            try {
                $client->management()->deleteQueue(self::QUEUE);
            } catch (Throwable) {
            }
            $client->management()->declareQueue(new QueueSpecification(self::QUEUE, QueueType::QUORUM));
            $client->close();
        });
    }

    protected function tearDown(): void
    {
        $this->runInEventLoop(function (): void {
            $client = $this->newClient()->connect();
            try {
                $client->management()->deleteQueue(self::QUEUE);
            } catch (Throwable) {
            }
            $client->close();
        });
    }

    /** @return array<int, string> bodies received until the queue stays quiet for $idle seconds */
    private static function drain(Client $client, float $idle = 3.0): array
    {
        $consumer = $client->consume(AddressHelper::queueAddress(self::QUEUE))
            ->credit(20)
            ->withIdleTimeout($idle)
            ->consumer();
        $bodies = [];
        while (($delivery = $consumer->receive()) !== null) {
            $delivery->accept();
            $bodies[] = $delivery->body();
        }
        $consumer->close();

        return $bodies;
    }

    public function test_consumes_more_messages_than_the_session_window(): void
    {
        $count = 0;
        $this->runInEventLoop(function () use (&$count): void {
            $client = $this->newClient()->connect();
            $publisher = $client->publish(AddressHelper::queueAddress(self::QUEUE));
            for ($i = 0; $i < 3000; $i++) {
                $publisher->send(new Message("m$i"));
            }
            $count = count(self::drain($client));
            $client->close();
        });

        $this->assertSame(3000, $count);
    }

    public function test_fire_and_forget_burst_beyond_link_credit_is_delivered(): void
    {
        $bodies = [];
        $this->runInEventLoop(function () use (&$bodies): void {
            $client = $this->newClient()->connect();
            $publisher = $client->publish(AddressHelper::queueAddress(self::QUEUE))->fireAndForget();
            for ($i = 0; $i < 1000; $i++) {
                $publisher->send(new Message("ff$i"));
            }
            // The session must still be healthy for confirmed publishing afterwards.
            $client->publish(AddressHelper::queueAddress(self::QUEUE))->send(new Message('confirmed'));
            $bodies = self::drain($client);
            $client->close();
        });

        $this->assertCount(1001, $bodies);
        $this->assertSame('confirmed', end($bodies));
    }

    public function test_repeated_publish_calls_do_not_exhaust_link_handles(): void
    {
        $this->runInEventLoop(function (): void {
            $client = $this->newClient()->connect();
            for ($i = 0; $i < 400; $i++) {
                $client->publish(AddressHelper::queueAddress(self::QUEUE))->send(new Message("p$i"));
            }
            $client->close();
        });

        $this->addToAssertionCount(1); // reaching here without LinkLimitException/timeout is the assertion
    }

    public function test_publisher_and_consumer_share_one_client(): void
    {
        $received = [];
        $this->runInEventLoop(function () use (&$received): void {
            $client = $this->newClient()->connect();
            $address = AddressHelper::queueAddress(self::QUEUE);
            $consumer = $client->consume($address)->credit(5)->withIdleTimeout(3.0)->consumer();
            $publisher = $client->publish($address);

            // Deliveries for the consumer arrive while the publisher awaits its dispositions.
            for ($i = 0; $i < 20; $i++) {
                $publisher->send(new Message("s$i"));
            }
            while (($delivery = $consumer->receive()) !== null) {
                $delivery->accept();
                $received[] = $delivery->body();
            }
            $consumer->close();
            $client->close();
        });

        $this->assertSame(array_map(static fn(int $i) => "s$i", range(0, 19)), $received);
    }

    public function test_one_management_instance_serves_more_than_ten_requests(): void
    {
        $this->runInEventLoop(function (): void {
            $client = $this->newClient()->connect();
            $management = $client->management();
            for ($i = 0; $i < 12; $i++) {
                $management->declareQueue(new QueueSpecification(self::QUEUE, QueueType::QUORUM));
            }
            $client->close();
        });

        $this->addToAssertionCount(1); // the 11th request used to hang until timeout
    }
}
