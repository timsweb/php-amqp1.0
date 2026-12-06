<?php

declare(strict_types=1);

namespace AMQP10\Connection;

use AMQP10\Exception\LinkDetachedException;
use AMQP10\Exception\MessageTimeoutException;
use AMQP10\Protocol\PerformativeEncoder;
use AMQP10\Protocol\TypeEncoder;

/**
 * An AMQP 1.0 sender link (role=sender, used for publishing).
 * Lifecycle: attach() → transfer() ... → detach()
 *
 * Obeys link credit (spec §2.6.7): transfer() waits until the broker has granted credit, and
 * each delivery (however many frames it spans) consumes one credit.
 */
class SenderLink implements Link
{
    private const SERIAL_MASK = 0xFFFFFFFF;

    private bool $attached = false;

    private int $handle;

    /** Deliveries sent so far, as the link's delivery-count (serial number). */
    private int $deliveryCount = 0;

    /** Deliveries the broker currently allows us to send. */
    private int $credit = 0;

    /** @var array<int, mixed> delivery id => delivery state from the broker's DISPOSITION */
    private array $dispositions = [];

    private bool $remotelyDetached = false;

    private mixed $remoteDetachError = null;

    /**
     * @param  array<string>  $targetCapabilities
     */
    public function __construct(
        private readonly Session $session,
        private readonly string $name,
        private readonly string $target,
        private readonly ?string $source = null,
        private readonly int $sndSettleMode = PerformativeEncoder::SND_UNSETTLED,
        private readonly bool $managementLink = false,
        private readonly int $maxFrameSize = 65536,
        private readonly array $targetCapabilities = [],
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
            role: PerformativeEncoder::ROLE_SENDER,
            source: $this->source,
            target: $this->target,
            sndSettleMode: $this->sndSettleMode,
            properties: $properties,
            // initial_delivery_count is required for all sender links (AMQP spec §2.7.3)
            initialDeliveryCount: $this->deliveryCount,
            targetCapabilities: $this->targetCapabilities !== [] ? $this->targetCapabilities : null,
        ));
        $this->session->awaitAttach($this, terminusField: 6);
        $this->attached = true;
    }

    public function detach(): void
    {
        if ($this->attached) {
            $this->attached = false;
            $this->session->transport()->send(PerformativeEncoder::detach(
                channel: $this->session->channel(),
                handle: $this->handle,
            ));
        }
    }

    /**
     * Send one delivery, waiting (up to $timeout seconds, default: session timeout) for link credit
     * and session window. Returns the delivery id.
     *
     * @throws MessageTimeoutException when the broker grants no credit/window in time
     * @throws LinkDetachedException when the broker has detached the link
     */
    public function transfer(string $messagePayload, ?float $timeout = null): int
    {
        $deadline = microtime(true) + ($timeout ?? $this->session->timeout());
        while ($this->credit <= 0) {
            $this->assertUsable();
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new MessageTimeoutException("Timeout awaiting link credit from broker for '{$this->target}'");
            }
            $this->session->pump($remaining);
        }
        $this->assertUsable();

        $deliveryId = $this->session->nextDeliveryId();
        $deliveryTag = pack('N', $deliveryId);
        $settled = $this->isPreSettled();
        if (! $settled) {
            $this->session->trackDelivery($deliveryId, $this);
        }

        $overhead = 50; // frame header + TRANSFER performative
        $chunkSize = max(1, $this->maxFrameSize - $overhead);
        $chunks = $messagePayload === '' ? [''] : str_split($messagePayload, $chunkSize);
        $lastIndex = count($chunks) - 1;
        foreach ($chunks as $i => $chunk) {
            $this->session->awaitOutgoingWindow($deadline);
            $this->session->nextTransferId();
            $isFirst = $i === 0;
            $this->session->transport()->send(PerformativeEncoder::transfer(
                channel: $this->session->channel(),
                handle: $this->handle,
                deliveryId: $isFirst ? $deliveryId : null,
                deliveryTag: $isFirst ? $deliveryTag : null,
                messagePayload: $chunk,
                settled: $settled,
                more: $i !== $lastIndex,
            ));
        }

        $this->credit--;
        $this->deliveryCount = ($this->deliveryCount + 1) & self::SERIAL_MASK;

        return $deliveryId;
    }

    /**
     * Called by Session for a FLOW on this link.
     * link-credit(snd) = delivery-count(rcv) + link-credit(rcv) - delivery-count(snd) (spec §2.6.7).
     */
    public function onFlow(?int $deliveryCount, int $linkCredit): void
    {
        $base = $deliveryCount ?? 0; // absent: broker has not seen our attach's initial-delivery-count yet
        $diff = ($base - $this->deliveryCount) & self::SERIAL_MASK;
        $diff = $diff >= 0x80000000 ? $diff - 0x100000000 : $diff;
        $this->credit = max(0, $linkCredit + $diff);
    }

    /** Called by Session when the broker settles $deliveryId. */
    public function onDisposition(int $deliveryId, mixed $state): void
    {
        $this->dispositions[$deliveryId] = $state;
    }

    /**
     * The broker's delivery state for $deliveryId (consumed on read), or false if no disposition
     * has arrived yet. A null state means settled without an outcome.
     */
    public function takeDisposition(int $deliveryId): mixed
    {
        if (! array_key_exists($deliveryId, $this->dispositions)) {
            return false;
        }
        $state = $this->dispositions[$deliveryId];
        unset($this->dispositions[$deliveryId]);

        return $state;
    }

    public function onRemoteDetach(mixed $error): void
    {
        $this->remotelyDetached = true;
        $this->remoteDetachError = $error;
        $this->attached = false;
    }

    /** @throws LinkDetachedException */
    public function assertUsable(): void
    {
        if ($this->remotelyDetached) {
            throw new LinkDetachedException(
                "Broker detached the link to '{$this->target}'" . Session::describeError($this->remoteDetachError),
            );
        }
    }

    public function credit(): int
    {
        return $this->credit;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function handle(): int
    {
        return $this->handle;
    }

    public function isAttached(): bool
    {
        return $this->attached;
    }

    public function isPreSettled(): bool
    {
        return $this->sndSettleMode === PerformativeEncoder::SND_SETTLED;
    }
}
