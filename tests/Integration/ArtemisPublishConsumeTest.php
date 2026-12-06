<?php

declare(strict_types=1);

namespace AMQP10\Tests\Integration;

use AMQP10\Client\Client;
use AMQP10\Exception\AuthenticationException;
use AMQP10\Messaging\InboundMessage;
use AMQP10\Messaging\Message;

/**
 * Core client behaviour against Apache ActiveMQ Artemis. Each test uses its own address
 * (auto-created by Artemis) so tests do not see each other's messages.
 */
class ArtemisPublishConsumeTest extends ArtemisTestCase
{
    private const QUEUE_CAPS = ['queue'];

    /** @return array<int, InboundMessage> messages received until $address stays quiet for $idle seconds */
    private static function drain(Client $client, string $address, ?string $jmsSelector = null, float $idle = 2.0): array
    {
        $builder = $client->consume($address)->credit(20)->withSourceCapabilities(self::QUEUE_CAPS)->withIdleTimeout($idle);
        if ($jmsSelector !== null) {
            $builder = $builder->filterJms($jmsSelector);
        }
        $consumer = $builder->consumer();
        $messages = [];
        while (($delivery = $consumer->receive()) !== null) {
            $delivery->accept();
            $messages[] = $delivery;
        }
        $consumer->close();

        return $messages;
    }

    /** @param array<int, InboundMessage> $messages @return array<int, string> */
    private static function bodies(array $messages): array
    {
        return array_map(static fn(InboundMessage $m): string => $m->body(), $messages);
    }

    public function test_publish_and_consume_message(): void
    {
        $bodies = [];
        $this->runInEventLoop(function () use (&$bodies): void {
            $client = $this->newClient()->connect();
            $outcome = $client->publish('artemis.basic')->withTargetCapabilities(self::QUEUE_CAPS)->send(new Message('hello artemis'));
            $this->assertTrue($outcome->isAccepted());
            $bodies = self::bodies(self::drain($client, 'artemis.basic'));
            $client->close();
        });

        $this->assertSame(['hello artemis'], $bodies);
    }

    public function test_properties_and_application_property_types_round_trip(): void
    {
        $message = null;
        $this->runInEventLoop(function () use (&$message): void {
            $client = $this->newClient()->connect();
            $client->publish('artemis.props')->withTargetCapabilities(self::QUEUE_CAPS)->send(
                (new Message('body'))
                    ->withSubject('subj')
                    ->withDurable(true)
                    ->withTtl(60000)
                    ->withApplicationProperty('n', 42)
                    ->withApplicationProperty('f', 1.5)
                    ->withApplicationProperty('b', true),
            );
            $message = self::drain($client, 'artemis.props')[0] ?? null;
            $client->close();
        });

        $this->assertNotNull($message);
        $this->assertSame('subj', $message->subject());
        $this->assertTrue($message->durable());
        $this->assertSame(60000, $message->ttl());
        $this->assertSame(['n' => 42, 'f' => 1.5, 'b' => true], $message->applicationProperties());
    }

    public function test_jms_selector_filters_messages(): void
    {
        $red = [];
        $rest = [];
        $this->runInEventLoop(function () use (&$red, &$rest): void {
            $client = $this->newClient()->connect();
            $publisher = $client->publish('artemis.jms')->withTargetCapabilities(self::QUEUE_CAPS);
            foreach (['red', 'blue', 'red'] as $i => $colour) {
                $publisher->send((new Message("m$i-$colour"))->withApplicationProperty('color', $colour));
            }
            $red = self::bodies(self::drain($client, 'artemis.jms', "color = 'red'"));
            $rest = self::bodies(self::drain($client, 'artemis.jms'));
            $client->close();
        });

        $this->assertSame(['m0-red', 'm2-red'], $red);
        $this->assertSame(['m1-blue'], $rest, 'non-matching messages stay on the queue');
    }

    public function test_large_message_round_trips(): void
    {
        $big = str_repeat('0123456789', 50000); // 500 KB: multi-frame, and Artemis's large-message path
        $received = [];
        $this->runInEventLoop(function () use (&$received, $big): void {
            $client = $this->newClient()->connect();
            $client->publish('artemis.large')->withTargetCapabilities(self::QUEUE_CAPS)->send(new Message($big));
            $received = self::bodies(self::drain($client, 'artemis.large'));
            $client->close();
        });

        $this->assertCount(1, $received);
        $this->assertSame($big, $received[0]);
    }

    public function test_confirmed_and_fire_and_forget_volume_beyond_credit(): void
    {
        $bodies = [];
        $this->runInEventLoop(function () use (&$bodies): void {
            $client = $this->newClient()->connect();
            $confirmed = $client->publish('artemis.volume')->withTargetCapabilities(self::QUEUE_CAPS);
            for ($i = 0; $i < 1000; $i++) {
                $confirmed->send(new Message("c$i"));
            }
            $fireAndForget = $client->publish('artemis.volume')->withTargetCapabilities(self::QUEUE_CAPS)->fireAndForget();
            for ($i = 0; $i < 3000; $i++) {
                $fireAndForget->send(new Message("f$i"));
            }
            $bodies = self::bodies(self::drain($client, 'artemis.volume', null, 3.0));
            $client->close();
        });

        $this->assertCount(4000, $bodies);
        $this->assertSame('c0', $bodies[0]);
        $this->assertSame('f2999', $bodies[3999]);
    }

    public function test_wrong_password_is_rejected(): void
    {
        $this->expectException(AuthenticationException::class);
        $this->runInEventLoop(function (): void {
            (new Client(str_replace('artemis:artemis@', 'artemis:wrong@', $this->amqpUri())))->connect();
        });
    }
}
