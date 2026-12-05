<?php

declare(strict_types=1);

namespace AMQP10\Messaging;

use AMQP10\Connection\SenderLink;
use AMQP10\Connection\Session;
use AMQP10\Exception\MessageTimeoutException;
use AMQP10\Exception\ConnectionFailedException;
use AMQP10\Protocol\Descriptor;
use AMQP10\Protocol\FrameParser;
use AMQP10\Protocol\PerformativeEncoder;
use AMQP10\Protocol\TypeDecoder;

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
        $deliveryId = $this->link->transfer($payload);
        if ($this->link->isPreSettled()) {
            return Outcome::accepted();
        }

        return $this->awaitOutcome($deliveryId);
    }

    public function close(): void
    {
        $this->link->detach();
    }

    private function awaitOutcome(int $deliveryId): Outcome
    {
        $deadline = microtime(true) + $this->timeout;
        while (true) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new MessageTimeoutException(
                    "Timeout after {$this->timeout}s awaiting disposition for delivery $deliveryId"
                );
            }
            $frame = $this->session->nextFrame($remaining);
            if ($frame === null) {
                if (! $this->session->transport()->isConnected()) {
                    throw new ConnectionFailedException('Connection closed while awaiting outcome');
                }

                continue;
            }

            $body = FrameParser::extractBody($frame);
            $performative = (new TypeDecoder($body))->decode();

            if (! is_array($performative)) {
                continue;
            }
            if (($performative['descriptor'] ?? null) !== Descriptor::DISPOSITION) {
                continue;
            }

            $fields = $performative['value'];
            $first = $fields[1] ?? null;
            if ($first !== $deliveryId) {
                continue;
            }

            $state = $fields[4] ?? null;

            return $this->decodeOutcome($state);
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
