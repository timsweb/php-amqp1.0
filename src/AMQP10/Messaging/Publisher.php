<?php

declare(strict_types=1);

namespace AMQP10\Messaging;

use AMQP10\Connection\SenderLink;
use AMQP10\Connection\Session;
use AMQP10\Exception\MessageTimeoutException;
use AMQP10\Exception\ConnectionFailedException;
use AMQP10\Protocol\Descriptor;
use AMQP10\Protocol\PerformativeEncoder;

class Publisher
{
    private readonly SenderLink $link;

    /**
     * @param  array<string>  $targetCapabilities
     */
    public function __construct(
        private readonly Session $session,
        private readonly string $address,
        private readonly float $timeout = 30.0,
        bool $preSettled = false,
        int $maxFrameSize = 65536,
        array $targetCapabilities = [],
        private readonly bool $messageToAddress = false,
    ) {
        $linkName = 'sender-' . bin2hex(random_bytes(4));
        $this->link = new SenderLink(
            $session,
            name: $linkName,
            source: '',
            target: $address,
            sndSettleMode: $preSettled
                ? PerformativeEncoder::SND_SETTLED
                : PerformativeEncoder::SND_UNSETTLED,
            maxFrameSize: $maxFrameSize,
            targetCapabilities: $targetCapabilities,
        );
        $this->link->attach();
    }

    public function send(Message $message): Outcome
    {
        $toAddress = $this->messageToAddress ? $this->address : null;
        $payload = MessageEncoder::encode($message, $toAddress);
        $deliveryId = $this->link->transfer($payload, $this->timeout);
        if ($this->link->isPreSettled()) {
            return Outcome::accepted();
        }

        return $this->awaitOutcome($deliveryId);
    }

    public function close(): void
    {
        $this->link->detach();
    }

    /** Whether this publisher can still send: not closed, and not detached by the broker. */
    public function isUsable(): bool
    {
        return $this->link->isAttached();
    }

    private function awaitOutcome(int $deliveryId): Outcome
    {
        $deadline = microtime(true) + $this->timeout;
        while (true) {
            $state = $this->link->takeDisposition($deliveryId);
            if ($state !== false) {
                return $this->decodeOutcome($state);
            }
            $this->link->assertUsable();
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new MessageTimeoutException(
                    "Timeout after {$this->timeout}s awaiting disposition for delivery $deliveryId"
                );
            }
            try {
                $this->session->pump($remaining);
            } catch (ConnectionFailedException) {
                throw new ConnectionFailedException('Connection closed while awaiting outcome');
            }
        }
    }

    private function decodeOutcome(mixed $state): Outcome
    {
        if (! is_array($state)) {
            return Outcome::accepted();
        }

        return match ($state['descriptor'] ?? null) {
            Descriptor::ACCEPTED => Outcome::accepted(),
            Descriptor::REJECTED => Outcome::rejected(),
            Descriptor::RELEASED => Outcome::released(),
            Descriptor::MODIFIED => Outcome::modified(),
            default => Outcome::released(),
        };
    }
}
