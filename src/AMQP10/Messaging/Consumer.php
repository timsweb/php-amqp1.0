<?php

declare(strict_types=1);

namespace AMQP10\Messaging;

use AMQP10\Client\Client;
use AMQP10\Connection\ReceiverLink;
use AMQP10\Connection\Session;
use AMQP10\Exception\ConnectionClosedException;
use AMQP10\Exception\ConnectionFailedException;
use AMQP10\Exception\FrameException;
use AMQP10\Protocol\Descriptor;
use AMQP10\Protocol\FrameParser;
use AMQP10\Protocol\TypeDecoder;
use AMQP10\Protocol\TypeEncoder;
use AMQP10\Terminus\ExpiryPolicy;
use AMQP10\Terminus\TerminusDurability;
use Revolt\EventLoop;
use Closure;
use RuntimeException;
use Throwable;

class Consumer
{
    private ?ReceiverLink $link = null;

    private bool $attached = false;

    private bool $stopRequested = false;

    private int $received = 0;

    /** The link's delivery-count (spec §2.6.7), mirrored from the broker: base for link-credit. */
    private int $deliveryCount = 0;

    /** Delivery id of the multi-frame delivery in progress; continuation frames may omit it. */
    private ?int $partialDeliveryId = null;

    /** @var array<int, string> */
    private array $partialDeliveries = [];

    /**
     * @param  ?array<string>  $filterBloomValues
     * @param  array<string>   $sourceCapabilities
     */
    public function __construct(
        private readonly Client $client,
        private readonly string $address,
        private readonly int $credit = 10,
        private readonly ?Offset $offset = null,
        private readonly ?string $filterJms = null,
        private readonly ?string $filterAmqpSql = null,
        private readonly ?array $filterBloomValues = null,
        private readonly bool $matchUnfiltered = false,
        private readonly float $idleTimeout = 30.0,
        private readonly ?string $linkName = null,
        private readonly ?TerminusDurability $durable = null,
        private readonly ?ExpiryPolicy $expiryPolicy = null,
        private readonly int $reconnectRetries = 0,
        private readonly int $reconnectBackoffMs = 1000,
        private readonly array $sourceCapabilities = [],
    ) {}

    private function buildLink(Session $session): ReceiverLink
    {
        $name = $this->linkName ?? ('receiver-' . bin2hex(random_bytes(4)));

        return new ReceiverLink(
            session: $session,
            name: $name,
            source: $this->address,
            initialCredit: $this->credit,
            filterMap: $this->buildFilterMap(),
            durable: $this->durable,
            expiryPolicy: $this->expiryPolicy,
            sourceCapabilities: $this->sourceCapabilities,
        );
    }

    private function ensureAttached(): void
    {
        if (! $this->attached) {
            $this->link = $this->buildLink($this->client->session());
            $this->link->attach();
            $this->attached = true;
            $this->deliveryCount = $this->link->initialDeliveryCount();
        }
    }

    public function stop(): void
    {
        $this->stopRequested = true;
    }

    public function reattach(Session $session): void
    {
        $this->link = $this->buildLink($session);
        $this->link->attach();
        $this->attached = true;
        $this->deliveryCount = $this->link->initialDeliveryCount();
        $this->partialDeliveries = [];
        $this->partialDeliveryId = null;
        $this->received = 0;
        $this->stopRequested = false;
    }

    public function receive(): ?InboundMessage
    {
        $this->ensureAttached();

        $deadline = microtime(true) + $this->idleTimeout;
        // Top up once half the window is used (at least every message, so credit(1) keeps flowing).
        $replenish = max(1, intdiv($this->credit, 2));

        while (true) {
            if ($this->stopRequested) {
                return null;
            }
            $remaining = $deadline - microtime(true);
            $frame = $remaining > 0 ? $this->client->session()->nextFrame($remaining) : null;
            if ($frame === null) {
                if (! $this->client->session()->transport()->isConnected()) {
                    return null;
                }
                if (microtime(true) >= $deadline) {
                    return null;
                }

                continue;
            }

            $descriptor = $this->getFrameDescriptor($frame);
            if ($descriptor !== Descriptor::TRANSFER) {
                continue;
            }

            $delivery = $this->handleTransferFrame($frame);
            if ($delivery === null) {
                continue;
            }

            $this->received++;
            $this->deliveryCount = ($this->deliveryCount + 1) & 0xFFFFFFFF; // serial number arithmetic
            assert($this->link !== null);
            if ($this->received % $replenish === 0) {
                // link-credit counts from delivery-count, so this restores the full window.
                $this->link->grantCredit($this->credit, $this->deliveryCount);
            }

            return $delivery;
        }
    }

    private function handleTransferFrame(string $frame): ?InboundMessage
    {
        $body = FrameParser::extractBody($frame);
        $decoder = new TypeDecoder($body);
        $performative = $decoder->decode();

        $deliveryId = $performative['value'][1] ?? $this->partialDeliveryId ?? 0;
        $more = $performative['value'][5] ?? false;
        $this->partialDeliveryId = $more ? $deliveryId : null;
        $msgPayload = substr($body, $decoder->offset());

        if ($more) {
            $this->partialDeliveries[$deliveryId] = ($this->partialDeliveries[$deliveryId] ?? '') . $msgPayload;

            return null;
        }

        if (isset($this->partialDeliveries[$deliveryId])) {
            $msgPayload = $this->partialDeliveries[$deliveryId] . $msgPayload;
            unset($this->partialDeliveries[$deliveryId]);
        }

        $message = MessageDecoder::decode($msgPayload);
        assert($this->link !== null);
        $ctx = new DeliveryContext($deliveryId, $this->link);

        return new InboundMessage($message, $ctx);
    }

    public function run(?Closure $handler, ?Closure $errorHandler = null): void
    {
        $attempts = 0;
        while (true) {
            try {
                while ($delivery = $this->receive()) {
                    $attempts = 0; // healthy again: give the next outage the full retry budget
                    if ($handler !== null) {
                        try {
                            $handler($delivery);
                        } catch (Throwable $e) {
                            if ($errorHandler !== null) {
                                $errorHandler($e);
                            }
                        }
                    }
                }
                if ($this->lostConnectionWithReconnectEnabled()) {
                    throw new ConnectionFailedException('Connection lost while consuming');
                }
                break;
            } catch (ConnectionFailedException|ConnectionClosedException|RuntimeException $e) {
                if ($this->reconnectRetries === 0 || $attempts >= $this->reconnectRetries) {
                    throw $e;
                }
                $attempts++;
                $backoff = $this->reconnectBackoffMs * $attempts;
                $suspension = EventLoop::getSuspension();
                EventLoop::delay($backoff / 1000, static function () use ($suspension): void {
                    $suspension->resume();
                });
                $suspension->suspend();
                $this->attached = false;
                $this->client->reconnect();
                $this->reattach($this->client->session());
            }
        }
        $this->close();
    }

    /** receive() returns null on connection loss; with reconnect enabled that is a failure, not the end. */
    private function lostConnectionWithReconnectEnabled(): bool
    {
        return ! $this->stopRequested
            && $this->reconnectRetries > 0
            && ! $this->client->session()->transport()->isConnected();
    }

    public function close(): void
    {
        try {
            $this->link?->detach();
        } catch (Throwable) {
        }
        $this->attached = false;
    }

    private function getFrameDescriptor(string $frame): ?int
    {
        if (strlen($frame) < 8) {
            return null;
        }
        try {
            $body = FrameParser::extractBody($frame);
            $performative = (new TypeDecoder($body))->decode();

            return is_array($performative) ? ($performative['descriptor'] ?? null) : null;
        } catch (FrameException) {
            return null;
        }
    }

    private function buildFilterMap(): ?string
    {
        if ($this->offset === null
            && $this->filterJms === null
            && $this->filterAmqpSql === null
            && $this->filterBloomValues === null
            && ! $this->matchUnfiltered) {
            return null;
        }

        $pairs = [];

        if ($this->offset !== null) {
            $offsetValue = match ($this->offset->type) {
                'first', 'last', 'next' => TypeEncoder::encodeSymbol($this->offset->type),
                'offset' => TypeEncoder::encodeUlong((int) $this->offset->value),
                'timestamp' => TypeEncoder::encodeTimestamp((int) $this->offset->value),
                default => TypeEncoder::encodeSymbol('first'),
            };
            // Filter-set values must be described types per AMQP 1.0 spec §3.5.
            // Descriptor is the same symbol as the map key (rabbitmq:stream-offset-spec).
            $descriptor = TypeEncoder::encodeSymbol('rabbitmq:stream-offset-spec');
            $pairs[$descriptor] = TypeEncoder::encodeDescribed($descriptor, $offsetValue);
        }

        if ($this->filterJms !== null) {
            $pairs[TypeEncoder::encodeSymbol('apache.org:selector-filter:string')]
                = TypeEncoder::encodeString($this->filterJms);
        }

        if ($this->filterAmqpSql !== null) {
            $mapKey = TypeEncoder::encodeSymbol('sql-filter');
            $descriptor = TypeEncoder::encodeSymbol('amqp:sql-filter');
            $sqlString = TypeEncoder::encodeString($this->filterAmqpSql);
            $pairs[$mapKey] = TypeEncoder::encodeDescribed($descriptor, $sqlString);
        }

        if ($this->filterBloomValues !== null) {
            $descriptor = TypeEncoder::encodeSymbol('rabbitmq:stream-filter');
            if (count($this->filterBloomValues) === 1) {
                $inner = TypeEncoder::encodeString($this->filterBloomValues[0]);
            } else {
                $inner = TypeEncoder::encodeList(array_map(
                    fn(string $v) => TypeEncoder::encodeString($v),
                    $this->filterBloomValues
                ));
            }
            $pairs[$descriptor] = TypeEncoder::encodeDescribed($descriptor, $inner);
        }

        if ($this->matchUnfiltered) {
            $descriptor = TypeEncoder::encodeSymbol('rabbitmq:stream-match-unfiltered');
            $pairs[$descriptor] = TypeEncoder::encodeDescribed($descriptor, TypeEncoder::encodeBool(true));
        }

        return TypeEncoder::encodeMap($pairs);
    }
}
