<?php

declare(strict_types=1);

namespace AMQP10\Connection;

use AMQP10\Protocol\PerformativeEncoder;
use AMQP10\Protocol\TypeEncoder;
use AMQP10\Terminus\ExpiryPolicy;
use AMQP10\Terminus\TerminusDurability;

/**
 * An AMQP 1.0 receiver link (role=receiver, used for consuming).
 * Lifecycle: attach() → grantCredit() → [receive messages] → detach()
 */
class ReceiverLink
{
    private bool $attached = false;

    private int $handle;

    private int $deliveryCount = 0;

    /**
     * @param  array<string>  $sourceCapabilities
     */
    public function __construct(
        private readonly Session $session,
        private readonly string $name,
        private readonly string $source,
        private readonly ?string $target = null,
        private readonly int $initialCredit = 10,
        private readonly bool $managementLink = false,
        // Pre-encoded AMQP binary filter map for source terminus (TypeEncoder::encodeMap output), or null.
        private readonly ?string $filterMap = null,
        private readonly ?TerminusDurability $durable = null,
        private readonly ?ExpiryPolicy $expiryPolicy = null,
        private readonly array $sourceCapabilities = [],
    ) {
        $this->handle = $session->allocateHandle();
    }

    public function attach(): void
    {
        $properties = $this->managementLink
            ? [TypeEncoder::encodeSymbol('paired') => TypeEncoder::encodeBool(true)]
            : null;

        $this->session->transport()->send(PerformativeEncoder::attach(
            channel: $this->session->channel(),
            name: $this->name,
            handle: $this->handle,
            role: PerformativeEncoder::ROLE_RECEIVER,
            source: $this->source,
            target: $this->target,
            properties: $properties,
            filterMap: $this->filterMap,
            durable: $this->durable,
            expiryPolicy: $this->expiryPolicy,
            sourceCapabilities: $this->sourceCapabilities !== [] ? $this->sourceCapabilities : null,
        ));
        $fields = $this->session->awaitAttach($this->handle, terminusField: 5);
        // The sender's initial delivery-count is the base for this link's credit arithmetic (spec §2.6.7).
        $this->deliveryCount = is_int($fields[9] ?? null) ? $fields[9] : 0;
        $this->attached = true;
        $this->grantCredit($this->initialCredit, $this->deliveryCount);
    }

    public function grantCredit(int $credit, int $deliveryCount = 0): void
    {
        $this->session->transport()->send(PerformativeEncoder::flow(
            channel: $this->session->channel(),
            nextIncomingId: 0,
            incomingWindow: $this->session->incomingWindow(),
            nextOutgoingId: 0,
            outgoingWindow: $this->session->outgoingWindow(),
            handle: $this->handle,
            deliveryCount: $deliveryCount,
            linkCredit: $credit,
        ));
    }

    public function settle(int $deliveryId, string $outcome): void
    {
        $this->session->transport()->send(PerformativeEncoder::disposition(
            channel: $this->session->channel(),
            role: true,
            first: $deliveryId,
            settled: true,
            state: $outcome,
        ));
    }

    public function detach(): void
    {
        if ($this->attached) {
            $this->session->transport()->send(PerformativeEncoder::detach(
                channel: $this->session->channel(),
                handle: $this->handle,
            ));
            $this->attached = false;
        }
    }

    /** The sender's delivery-count as of attach (initial-delivery-count from the broker's ATTACH). */
    public function initialDeliveryCount(): int
    {
        return $this->deliveryCount;
    }

    public function handle(): int
    {
        return $this->handle;
    }

    public function isAttached(): bool
    {
        return $this->attached;
    }
}
