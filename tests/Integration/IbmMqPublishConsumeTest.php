<?php

declare(strict_types=1);

namespace AMQP10\Tests\Integration;

use AMQP10\Messaging\Message;
use Throwable;

/**
 * Basic publish/consume integration tests against IBM MQ.
 *
 * IBM MQ's developer Docker image pre-creates DEV.QUEUE.1/2/3 so no
 * queue declaration is needed. Addresses are bare queue names — IBM MQ
 * does not use RabbitMQ's /queues/{name} address scheme.
 */
class IbmMqPublishConsumeTest extends IbmMqTestCase
{
    /** Pre-created by IBM MQ developer image defaults. */
    private string $queue = 'DEV.QUEUE.1';

    public function test_connect_to_ibm_mq(): void
    {
        $this->requireIbmMq();
        $this->runInEventLoop(function (): void {
            $client = $this->newClient()->connect();
            $this->assertTrue($client->isConnected());
            $client->close();
        });
    }

    public function test_publish_message_returns_accepted(): void
    {
        $this->requireIbmMq();
        $accepted = false;
        $this->runInEventLoop(function () use (&$accepted): void {
            $client = $this->newClient()->connect();
            $outcome = $client->publish($this->queue)->withTargetCapabilities(['queue'])->withMessageToAddress()->send(new Message('hello ibm mq'));
            $accepted = $outcome->isAccepted();
            $client->close();
        });
        $this->assertTrue($accepted);
    }

    public function test_publish_and_consume_message(): void
    {
        $this->requireIbmMq();
        $this->purgeQueue($this->queue);
        $received = null;
        $this->runInEventLoop(function () use (&$received): void {
            $client = $this->newClient()->connect();

            $client->publish($this->queue)->withTargetCapabilities(['queue'])->withMessageToAddress()->send(new Message('hello ibm mq integration'));

            $consumer = $client->consume($this->queue)->credit(1)->withSourceCapabilities(['queue'])->consumer();
            $delivery = $consumer->receive();
            if ($delivery !== null) {
                $received = $delivery->body();
                $delivery->accept();
            }
            $consumer->close();
            $client->close();
        });

        $this->assertSame('hello ibm mq integration', $received);
    }

    public function test_consuming_an_unknown_queue_fails_promptly_with_the_broker_error(): void
    {
        $this->requireIbmMq();
        $caught = null;
        $elapsed = 0.0;
        $this->runInEventLoop(function () use (&$caught, &$elapsed): void {
            $client = $this->newClient()->connect();
            $start = microtime(true);
            try {
                $client->consume('NO.SUCH.QUEUE')->withSourceCapabilities(['queue'])->consumer()->receive();
            } catch (Throwable $e) {
                $caught = $e;
            }
            $elapsed = microtime(true) - $start;
            $client->close();
        });

        // IBM MQ accepts the ATTACH and detaches immediately, so this is the parent class.
        $this->assertInstanceOf(\AMQP10\Exception\LinkDetachedException::class, $caught, (string) $caught);
        $this->assertStringContainsString('amqp:not-found', $caught->getMessage());
        $this->assertLessThan(5.0, $elapsed, 'refusal must not wait for the 30s timeout');
    }

    public function test_publishing_to_an_unknown_queue_fails_promptly(): void
    {
        $this->requireIbmMq();
        $caught = null;
        $outcome = null;
        $elapsed = 0.0;
        $this->runInEventLoop(function () use (&$caught, &$outcome, &$elapsed): void {
            $client = $this->newClient()->connect();
            $start = microtime(true);
            try {
                $outcome = $client->publish('NO.SUCH.QUEUE')->withTargetCapabilities(['queue'])->withMessageToAddress()->send(new Message('x'));
            } catch (Throwable $e) {
                $caught = $e;
            }
            $elapsed = microtime(true) - $start;
            $client->close();
        });

        $this->assertTrue(
            $caught instanceof \AMQP10\Exception\LinkRefusedException || ($outcome !== null && ! $outcome->isAccepted()),
            'expected a refused link or a non-accepted outcome, got ' . ($caught !== null ? $caught::class . ': ' . $caught->getMessage() : var_export($outcome?->isAccepted(), true)),
        );
        $this->assertLessThan(5.0, $elapsed, 'failure must not wait for the 30s timeout');
    }

    public function test_publish_and_consume_more_messages_than_one_credit_window(): void
    {
        $this->requireIbmMq();
        $queue = 'DEV.QUEUE.2';
        $this->purgeQueue($queue);
        $bodies = [];
        $this->runInEventLoop(function () use (&$bodies, $queue): void {
            $client = $this->newClient()->connect();
            $publisher = $client->publish($queue)->withTargetCapabilities(['queue'])->withMessageToAddress();
            for ($i = 0; $i < 300; $i++) {
                $publisher->send(new Message("c$i"));
            }
            $fireAndForget = $client->publish($queue)->withTargetCapabilities(['queue'])->withMessageToAddress()->fireAndForget();
            for ($i = 0; $i < 300; $i++) {
                $fireAndForget->send(new Message("f$i"));
            }

            $consumer = $client->consume($queue)->credit(20)->withSourceCapabilities(['queue'])->withIdleTimeout(5.0)->consumer();
            while (($delivery = $consumer->receive()) !== null) {
                $delivery->accept();
                $bodies[] = $delivery->body();
            }
            $consumer->close();
            $client->close();
        });

        $this->assertCount(600, $bodies);
        $this->assertSame('c0', $bodies[0]);
        $this->assertSame('f299', $bodies[599]);
    }
}
