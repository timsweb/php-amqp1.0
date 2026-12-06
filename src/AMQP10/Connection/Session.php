<?php

declare(strict_types=1);

namespace AMQP10\Connection;

use AMQP10\Exception\ConnectionClosedException;
use AMQP10\Exception\ConnectionFailedException;
use AMQP10\Exception\FrameException;
use AMQP10\Exception\LinkLimitException;
use AMQP10\Exception\LinkRefusedException;
use AMQP10\Exception\MessageTimeoutException;
use AMQP10\Protocol\Descriptor;
use AMQP10\Protocol\FrameParser;
use AMQP10\Protocol\PerformativeEncoder;
use AMQP10\Protocol\TypeDecoder;
use AMQP10\Transport\TransportInterface;
use RuntimeException;
use Throwable;

/**
 * An AMQP 1.0 session: the single reader of incoming frames on its channel.
 *
 * Every frame read from the transport is dispatched here:
 *  - session flow control (spec §2.5.6) is tracked in both directions; a session FLOW is sent
 *    whenever half of our incoming window has been used,
 *  - TRANSFER, FLOW and DETACH are routed by the broker's handle to the registered link,
 *  - DISPOSITION from the broker is routed by delivery id to the sender link that sent it (unowned ids are dropped),
 *  - anything else is kept for readFrameOfType()/nextFrame().
 */
class Session
{
    private const SERIAL_MASK = 0xFFFFFFFF;

    /**
     * Most unclaimed frames kept for readFrameOfType()/nextFrame(). Only the newest matter (the
     * BEGIN or ATTACH reply being awaited); older ones are dropped so they cannot pile up.
     */
    public const MAX_PENDING_FRAMES = 256;

    private bool $open = false;

    /** transfer-id of our next outgoing TRANSFER frame */
    private int $nextOutgoingId = 0;

    private int $nextDeliveryId = 0;

    /** transfer-id we expect on the broker's next TRANSFER frame (null until BEGIN reply) */
    private ?int $nextIncomingId = null;

    /** TRANSFER frames we can still accept before the broker must wait for our next FLOW */
    private int $incomingWindowRemaining;

    /** TRANSFER frames we may send before the broker's incoming window is exhausted */
    private int $remoteIncomingWindow = 0;

    /** @var array<int, true> local handles in use (allocated and not yet released) */
    private array $usedHandles = [];

    /** Highest handle allowed: min(ours, broker's handle-max) */
    private int $handleMax;

    private FrameParser $frameParser;

    /** @var array{raw: string, descriptor: ?int}[] frames no link claimed */
    private array $pendingFrames = [];

    /** @var array<int, Link> broker handle => link */
    private array $remoteHandles = [];

    /** @var array<int, SenderLink> unsettled outgoing delivery id => sender */
    private array $deliveryOwners = [];

    public function __construct(
        private readonly TransportInterface $transport,
        private readonly int $channel,
        private readonly int $incomingWindow = 2048,
        private readonly int $outgoingWindow = 2048,
        private readonly float $timeout = 30.0,
        private readonly int $localHandleMax = 255,
    ) {
        $this->handleMax = $localHandleMax;
        $this->frameParser = new FrameParser();
        $this->incomingWindowRemaining = $incomingWindow;
    }

    public function begin(): void
    {
        $this->transport->send(PerformativeEncoder::begin(
            channel: $this->channel,
            nextOutgoingId: $this->nextOutgoingId,
            incomingWindow: $this->incomingWindow,
            outgoingWindow: $this->outgoingWindow,
            handleMax: $this->localHandleMax,
        ));
        $reply = $this->readFrameOfType(Descriptor::BEGIN);
        $remoteHandleMax = self::performativeField($reply, 4);
        if (is_int($remoteHandleMax)) {
            $this->handleMax = min($this->localHandleMax, $remoteHandleMax);
        }
        $nextOutgoing = self::performativeField($reply, 1);
        $incomingWindow = self::performativeField($reply, 2);
        $this->nextIncomingId = is_int($nextOutgoing) ? $nextOutgoing : 0;
        $this->remoteIncomingWindow = is_int($incomingWindow) ? $incomingWindow : 0;
        $this->open = true;
    }

    /**
     * Note: Does NOT await server END response, unlike begin() which awaits BEGIN.
     * This asymmetry exists because closing a session is best-effort in common patterns.
     */
    public function end(): void
    {
        if ($this->open) {
            $this->open = false;
            $this->transport->send(PerformativeEncoder::end($this->channel));
        }
    }

    public function isOpen(): bool
    {
        return $this->open;
    }

    public function channel(): int
    {
        return $this->channel;
    }

    /**
     * Lowest free link handle. Handles are reused once the broker has confirmed a link's detach.
     *
     * @throws LinkLimitException when every allowed handle is in use
     */
    public function allocateHandle(): int
    {
        for ($handle = 0; $handle <= $this->handleMax; $handle++) {
            if (! isset($this->usedHandles[$handle])) {
                $this->usedHandles[$handle] = true;

                return $handle;
            }
        }
        throw new LinkLimitException(
            'All ' . ($this->handleMax + 1) . ' link handles are in use; close publishers or consumers you no longer need'
        );
    }

    public function releaseHandle(int $handle): void
    {
        unset($this->usedHandles[$handle]);
    }

    public function nextDeliveryId(): int
    {
        $id = $this->nextDeliveryId;
        $this->nextDeliveryId = ($id + 1) & self::SERIAL_MASK;

        return $id;
    }

    /** Consume one outgoing transfer-id and one unit of the broker's incoming window. */
    public function nextTransferId(): int
    {
        $id = $this->nextOutgoingId;
        $this->nextOutgoingId = ($id + 1) & self::SERIAL_MASK;
        $this->remoteIncomingWindow--;

        return $id;
    }

    /**
     * Block (pumping frames) until the broker's session incoming window allows another TRANSFER.
     *
     * @throws MessageTimeoutException
     */
    public function awaitOutgoingWindow(float $deadline): void
    {
        while ($this->remoteIncomingWindow <= 0) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new MessageTimeoutException('Timeout awaiting session window from broker');
            }
            $this->pump($remaining);
        }
    }

    /**
     * Session fields for a link FLOW. Sending them re-advertises our full incoming window.
     *
     * @return array{nextIncomingId: int, incomingWindow: int, nextOutgoingId: int, outgoingWindow: int}
     */
    public function flowFields(): array
    {
        $this->incomingWindowRemaining = $this->incomingWindow;

        return [
            'nextIncomingId' => $this->nextIncomingId ?? 0,
            'incomingWindow' => $this->incomingWindow,
            'nextOutgoingId' => $this->nextOutgoingId,
            'outgoingWindow' => $this->outgoingWindow,
        ];
    }

    public function transport(): TransportInterface
    {
        return $this->transport;
    }

    public function incomingWindow(): int
    {
        return $this->incomingWindow;
    }

    public function outgoingWindow(): int
    {
        return $this->outgoingWindow;
    }

    public function timeout(): float
    {
        return $this->timeout;
    }

    /** Record that $sender awaits a disposition for $deliveryId. */
    public function trackDelivery(int $deliveryId, SenderLink $sender): void
    {
        $this->deliveryOwners[$deliveryId] = $sender;
    }

    public function untrackDelivery(int $deliveryId): void
    {
        unset($this->deliveryOwners[$deliveryId]);
    }

    /**
     * Feed bytes that were read from the transport by someone else (e.g. bytes the Connection
     * read past the end of the broker's OPEN frame).
     */
    public function feed(string $bytes): void
    {
        if ($bytes !== '') {
            $this->ingest($bytes);
        }
    }

    /**
     * Read from the transport once, waiting at most $timeout seconds (default: session timeout),
     * and dispatch every complete frame. Returns whether any bytes arrived.
     *
     * @throws ConnectionFailedException when the transport is closed
     * @throws ConnectionClosedException when the broker closes the connection or ends the session
     */
    public function pump(?float $timeout = null): bool
    {
        if (! $this->transport->isConnected()) {
            throw new ConnectionFailedException('Transport closed');
        }
        $data = $this->transport->read(4096, $timeout ?? $this->timeout);
        if ($data === null || ($data === '' && ! $this->transport->isConnected())) {
            throw new ConnectionFailedException('Transport closed by peer');
        }
        if ($data === '') {
            return false;
        }
        $this->ingest($data);

        return true;
    }

    /**
     * @param  int  $descriptor  The performative descriptor to wait for.
     * @param  int|null  $rejectOnDetachHandle  If set, throw immediately if an unrouted DETACH for this
     *                                          handle arrives (link rejected before the broker attached).
     *
     * @throws LinkRefusedException when a DETACH for $rejectOnDetachHandle arrives first
     * @throws ConnectionClosedException when the broker closes the connection or ends the session
     * @throws ConnectionFailedException when the transport is closed
     * @throws RuntimeException on timeout
     */
    public function readFrameOfType(int $descriptor, ?int $rejectOnDetachHandle = null): string
    {
        $deadline = microtime(true) + $this->timeout;
        while (true) {
            foreach ($this->pendingFrames as $i => $frame) {
                if ($frame['descriptor'] === $descriptor) {
                    unset($this->pendingFrames[$i]);
                    $this->pendingFrames = array_values($this->pendingFrames);

                    return $frame['raw'];
                }
                if ($rejectOnDetachHandle !== null
                    && $frame['descriptor'] === Descriptor::DETACH
                    && self::performativeField($frame['raw'], 0) === $rejectOnDetachHandle
                ) {
                    unset($this->pendingFrames[$i]);
                    $this->pendingFrames = array_values($this->pendingFrames);
                    throw new LinkRefusedException(
                        'AMQP link rejected by server (handle ' . $rejectOnDetachHandle . ')'
                        . self::describeError(self::performativeField($frame['raw'], 2)),
                    );
                }
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new RuntimeException(
                    'Timeout awaiting frame with descriptor 0x' . dechex($descriptor)
                );
            }
            try {
                $this->pump($remaining);
            } catch (ConnectionFailedException) {
                throw new ConnectionFailedException(
                    'Transport closed while awaiting frame with descriptor 0x' . dechex($descriptor)
                );
            }
        }
    }

    /**
     * Returns the next frame that no link claimed, or null when none arrived within $timeout
     * seconds (default: the session timeout) OR when the transport is closed. Callers must check
     * transport()->isConnected() to distinguish between "momentarily quiet" and "genuinely closed".
     * Heartbeats and frames routed to links are never returned.
     *
     * @throws ConnectionClosedException when the broker closes the connection or ends the session
     */
    public function nextFrame(?float $timeout = null): ?string
    {
        if ($this->pendingFrames === []) {
            try {
                $this->pump($timeout);
            } catch (ConnectionFailedException) {
                return null;
            }
        }
        if ($this->pendingFrames === []) {
            return null;
        }
        $frame = array_shift($this->pendingFrames);

        return $frame['raw'];
    }

    /**
     * Await the broker's ATTACH reply for $link and start routing the broker's handle to it.
     * A broker that refuses a link replies with a null terminus (source for receivers, target for
     * senders) and then DETACHes with an error (spec §2.6.3); in that case this throws
     * LinkRefusedException carrying the broker's error.
     *
     * @param  int  $terminusField  ATTACH field holding the remote terminus to check (5=source, 6=target)
     * @return array<int, mixed> the decoded ATTACH fields
     *
     * @throws LinkRefusedException
     */
    public function awaitAttach(Link $link, int $terminusField): array
    {
        $raw = $this->readFrameOfType(Descriptor::ATTACH, $link->handle());
        $performative = (new TypeDecoder(FrameParser::extractBody($raw)))->decode();
        $fields = is_array($performative) && is_array($performative['value'] ?? null) ? $performative['value'] : [];
        $remoteHandle = is_int($fields[1] ?? null) ? $fields[1] : $link->handle();

        if (($fields[$terminusField] ?? null) !== null) {
            $this->remoteHandles[$remoteHandle] = $link;
            $this->replayPendingFor($remoteHandle);

            return $fields;
        }

        // Refused: the broker's DETACH for its handle follows and carries the reason.
        try {
            $this->readFrameOfType(-1, $remoteHandle); // never matches; returns only by throwing
        } catch (RuntimeException) {
        } catch (LinkRefusedException $e) {
            $this->releaseHandle($link->handle());
            throw $e;
        }
        $this->releaseHandle($link->handle());
        throw new LinkRefusedException("AMQP link rejected by server (handle {$link->handle()})");
    }

    /** Route frames that arrived for $remoteHandle before its link was registered, in arrival order. */
    private function replayPendingFor(int $remoteHandle): void
    {
        $keep = [];
        foreach ($this->pendingFrames as $frame) {
            $descriptor = $frame['descriptor'];
            $isLinkFrame = in_array($descriptor, [Descriptor::TRANSFER, Descriptor::FLOW, Descriptor::DETACH], true);
            $handleField = $descriptor === Descriptor::FLOW ? 4 : 0;
            if ($isLinkFrame && self::performativeField($frame['raw'], $handleField) === $remoteHandle) {
                $fields = self::performativeFields($frame['raw']);
                if ($this->route($descriptor, $fields, $frame['raw'])) {
                    continue;
                }
            }
            $keep[] = $frame;
        }
        $this->pendingFrames = $keep;
    }

    /** Stop routing frames to $link (after it is detached). */
    public function unregister(Link $link): void
    {
        foreach ($this->remoteHandles as $remote => $registered) {
            if ($registered === $link) {
                unset($this->remoteHandles[$remote]);
            }
        }
        foreach ($this->deliveryOwners as $id => $owner) {
            if ($owner === $link) {
                unset($this->deliveryOwners[$id]);
            }
        }
    }

    /**
     * Parse raw transport bytes into frames, dropping heartbeats, failing fast on
     * connection/session teardown from the broker and dispatching the rest.
     */
    private function ingest(string $bytes): void
    {
        $this->frameParser->feed($bytes);
        foreach ($this->frameParser->readyFrames() as $frame) {
            $body = FrameParser::extractBody($frame);
            if ($body === '') {
                continue; // heartbeat (spec §2.4.5): only resets the idle timer
            }
            try {
                $performative = (new TypeDecoder($body))->decode();
            } catch (FrameException) {
                $performative = null;
            }
            $descriptor = is_array($performative) && is_int($performative['descriptor'] ?? null)
                ? $performative['descriptor']
                : null;
            $fields = is_array($performative) && is_array($performative['value'] ?? null) ? $performative['value'] : [];

            $this->account($descriptor, $fields, $frame);
            if (! $this->route($descriptor, $fields, $frame)) {
                $this->pendingFrames[] = ['raw' => $frame, 'descriptor' => $descriptor];
                if (count($this->pendingFrames) > self::MAX_PENDING_FRAMES) {
                    array_shift($this->pendingFrames);
                }
            }
        }
    }

    /**
     * Session-level bookkeeping, done exactly once per frame as it is read.
     *
     * @param  array<int, mixed>  $fields
     */
    private function account(?int $descriptor, array $fields, string $frame): void
    {
        switch ($descriptor) {
            case Descriptor::CLOSE:
                $this->open = false;
                throw new ConnectionClosedException('Connection closed by broker' . self::describeError($fields[0] ?? null));
            case Descriptor::END:
                if (FrameParser::extractChannel($frame) === $this->channel) {
                    $this->open = false;
                    throw new ConnectionClosedException('Session ended by broker' . self::describeError($fields[0] ?? null));
                }
                break;
            case Descriptor::TRANSFER:
                $this->onIncomingTransfer();
                break;
            case Descriptor::FLOW:
                // remote-incoming-window = next-incoming-id(flow) + incoming-window(flow) - next-outgoing-id (§2.5.6)
                $flowNextIncoming = is_int($fields[0] ?? null) ? $fields[0] : 0;
                $flowIncomingWindow = is_int($fields[1] ?? null) ? $fields[1] : 0;
                $this->remoteIncomingWindow = $flowIncomingWindow + self::serialDiff($flowNextIncoming, $this->nextOutgoingId);
                break;
        }
    }

    /**
     * Hand a frame to the link it belongs to. Frames for a broker handle we have not mapped yet
     * (they can arrive in the same read as the ATTACH reply) stay pending and are replayed by
     * awaitAttach() once the link is registered.
     *
     * @param  array<int, mixed>  $fields
     * @return bool whether the frame was consumed
     */
    private function route(?int $descriptor, array $fields, string $frame): bool
    {
        switch ($descriptor) {
            case Descriptor::TRANSFER:
                $link = $this->remoteHandles[$fields[0] ?? -1] ?? null;
                if ($link instanceof ReceiverLink) {
                    $link->deliverTransfer($frame);

                    return true;
                }

                return false;
            case Descriptor::FLOW:
                if (! is_int($fields[4] ?? null)) {
                    return true; // session-level FLOW: fully handled by account()
                }
                $link = $this->remoteHandles[$fields[4]] ?? null;
                if ($link === null) {
                    return false;
                }
                if ($link instanceof SenderLink && is_int($fields[6] ?? null)) {
                    $link->onFlow(is_int($fields[5] ?? null) ? $fields[5] : null, $fields[6]);
                }

                return true;
            case Descriptor::DISPOSITION:
                return $this->onDisposition($fields);
            case Descriptor::DETACH:
                $link = $this->remoteHandles[$fields[0] ?? -1] ?? null;
                if ($link === null) {
                    return false;
                }
                $this->unregister($link);
                if ($link->isAttached()) {
                    // Broker-initiated: answer it (spec §2.6.5) before the handle can be reused.
                    $this->transport->send(PerformativeEncoder::detach($this->channel, $link->handle()));
                }
                $link->onRemoteDetach($fields[2] ?? null);
                $this->releaseHandle($link->handle());

                return true;
            default:
                return false;
        }
    }

    private function onIncomingTransfer(): void
    {
        $this->nextIncomingId = (($this->nextIncomingId ?? 0) + 1) & self::SERIAL_MASK;
        $this->incomingWindowRemaining--;
        if ($this->incomingWindowRemaining <= intdiv($this->incomingWindow, 2)) {
            $flow = $this->flowFields();
            $this->transport->send(PerformativeEncoder::flow(
                channel: $this->channel,
                nextIncomingId: $flow['nextIncomingId'],
                incomingWindow: $flow['incomingWindow'],
                nextOutgoingId: $flow['nextOutgoingId'],
                outgoingWindow: $flow['outgoingWindow'],
            ));
        }
    }

    /** @param array<int, mixed> $fields */
    private function onDisposition(array $fields): bool
    {
        $role = $fields[0] ?? null;
        $first = $fields[1] ?? null;
        if ($role !== PerformativeEncoder::ROLE_RECEIVER || ! is_int($first)) {
            return true; // broker settling deliveries it sent us: nothing to do
        }
        $last = is_int($fields[2] ?? null) ? $fields[2] : $first;
        $state = $fields[4] ?? null;
        for ($id = $first, $n = 0; $n <= self::serialDiff($last, $first); $id = ($id + 1) & self::SERIAL_MASK, $n++) {
            $owner = $this->deliveryOwners[$id] ?? null;
            if ($owner !== null) {
                unset($this->deliveryOwners[$id]);
                $owner->onDisposition($id, $state);
            }
        }

        // Always consumed: an id nobody owns (its publish timed out) has no one left to tell.
        return true;
    }

    /** $a - $b in uint32 serial-number arithmetic (RFC 1982), as a signed int. */
    private static function serialDiff(int $a, int $b): int
    {
        $diff = ($a - $b) & self::SERIAL_MASK;

        return $diff >= 0x80000000 ? $diff - 0x100000000 : $diff;
    }

    /** Format a decoded AMQP error (described type 0x1d) as ": condition: description", or '' if absent. */
    public static function describeError(mixed $error): string
    {
        if (! is_array($error) || ($error['descriptor'] ?? null) !== Descriptor::ERROR) {
            return '';
        }
        $fields = is_array($error['value'] ?? null) ? $error['value'] : [];
        $parts = array_filter(
            [$fields[0] ?? null, $fields[1] ?? null],
            static fn(mixed $v): bool => is_string($v) && $v !== '',
        );

        return $parts === [] ? '' : ': ' . implode(': ', $parts);
    }

    /** @return array<int, mixed> decoded performative fields of $frame ([] if undecodable) */
    private static function performativeFields(string $frame): array
    {
        try {
            $performative = (new TypeDecoder(FrameParser::extractBody($frame)))->decode();
        } catch (Throwable) {
            return [];
        }

        return is_array($performative) && is_array($performative['value'] ?? null) ? $performative['value'] : [];
    }

    /** Decode field $index of the performative in $frame, or null if absent or undecodable. */
    public static function performativeField(string $frame, int $index): mixed
    {
        try {
            $performative = (new TypeDecoder(FrameParser::extractBody($frame)))->decode();

            return is_array($performative) && is_array($performative['value'] ?? null)
                ? ($performative['value'][$index] ?? null)
                : null;
        } catch (Throwable) {
            return null;
        }
    }
}
