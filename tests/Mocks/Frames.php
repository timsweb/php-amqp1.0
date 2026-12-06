<?php

declare(strict_types=1);

namespace AMQP10\Tests\Mocks;

use AMQP10\Messaging\Message;
use AMQP10\Messaging\MessageEncoder;
use AMQP10\Protocol\PerformativeEncoder;

/**
 * Broker-side frame factories for unit tests.
 */
final class Frames
{
    public static function beginReply(int $nextOutgoingId = 0, int $incomingWindow = 2048, int $handleMax = 255): string
    {
        return PerformativeEncoder::begin(
            channel: 0,
            nextOutgoingId: $nextOutgoingId,
            incomingWindow: $incomingWindow,
            handleMax: $handleMax,
            remoteChannel: 0,
        );
    }

    /** Broker's reply to our sender ATTACH (broker is the receiver). */
    public static function senderAttachReply(int $handle = 0, string $target = '/queues/q'): string
    {
        return PerformativeEncoder::attach(
            channel: 0,
            name: 'snd',
            handle: $handle,
            role: PerformativeEncoder::ROLE_RECEIVER,
            source: '',
            target: $target,
        );
    }

    /** Broker's reply to our receiver ATTACH (broker is the sender). */
    public static function receiverAttachReply(int $handle = 0, string $source = '/queues/q', int $initialDeliveryCount = 0): string
    {
        return PerformativeEncoder::attach(
            channel: 0,
            name: 'rcv',
            handle: $handle,
            role: PerformativeEncoder::ROLE_SENDER,
            source: $source,
            target: null,
            initialDeliveryCount: $initialDeliveryCount,
        );
    }

    /** Link credit granted by the broker to one of our sender links. */
    public static function credit(int $handle = 0, int $credit = 100, int $deliveryCount = 0, int $nextIncomingId = 0, int $incomingWindow = 2048): string
    {
        return PerformativeEncoder::flow(
            channel: 0,
            nextIncomingId: $nextIncomingId,
            incomingWindow: $incomingWindow,
            nextOutgoingId: 0,
            outgoingWindow: 2048,
            handle: $handle,
            deliveryCount: $deliveryCount,
            linkCredit: $credit,
        );
    }

    /** Session-level FLOW (no handle) from the broker. */
    public static function sessionFlow(int $nextIncomingId, int $incomingWindow): string
    {
        return PerformativeEncoder::flow(
            channel: 0,
            nextIncomingId: $nextIncomingId,
            incomingWindow: $incomingWindow,
            nextOutgoingId: 0,
            outgoingWindow: 2048,
        );
    }

    public static function transfer(int $handle, int $deliveryId, string $body = 'm', bool $more = false, ?string $payload = null): string
    {
        return PerformativeEncoder::transfer(
            channel: 0,
            handle: $handle,
            deliveryId: $deliveryId,
            deliveryTag: pack('N', $deliveryId),
            messagePayload: $payload ?? MessageEncoder::encode(new Message($body)),
            more: $more,
        );
    }

    public static function accepted(int $first, ?int $last = null): string
    {
        return PerformativeEncoder::disposition(
            channel: 0,
            role: PerformativeEncoder::ROLE_RECEIVER,
            first: $first,
            last: $last,
            state: PerformativeEncoder::accepted(),
        );
    }
}
