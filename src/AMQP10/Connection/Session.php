<?php

declare(strict_types=1);

namespace AMQP10\Connection;

use AMQP10\Exception\ConnectionClosedException;
use AMQP10\Exception\ConnectionFailedException;
use AMQP10\Exception\FrameException;
use AMQP10\Exception\LinkRefusedException;
use AMQP10\Protocol\Descriptor;
use AMQP10\Protocol\FrameParser;
use AMQP10\Protocol\PerformativeEncoder;
use AMQP10\Protocol\TypeDecoder;
use AMQP10\Transport\TransportInterface;
use RuntimeException;
use Throwable;

class Session
{
    private bool $open = false;

    private int $nextOutgoingId = 0;

    private int $nextLinkHandle = 0;

    private FrameParser $frameParser;

    /** @var array{raw: string, descriptor: ?int}[] */
    private array $pendingFrames = [];

    public function __construct(
        private readonly TransportInterface $transport,
        private readonly int $channel,
        private readonly int $incomingWindow = 2048,
        private readonly int $outgoingWindow = 2048,
        private readonly float $timeout = 30.0,
    ) {
        $this->frameParser = new FrameParser();
    }

    public function begin(): void
    {
        $this->transport->send(PerformativeEncoder::begin(
            channel: $this->channel,
            nextOutgoingId: $this->nextOutgoingId,
            incomingWindow: $this->incomingWindow,
            outgoingWindow: $this->outgoingWindow,
        ));
        $this->readFrameOfType(Descriptor::BEGIN);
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

    public function allocateHandle(): int
    {
        return $this->nextLinkHandle++;
    }

    public function nextDeliveryId(): int
    {
        return $this->nextOutgoingId++;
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
     * @param  int  $descriptor  The performative descriptor to wait for.
     * @param  int|null  $rejectOnDetachHandle  If set, throw immediately if a DETACH arrives for this link handle.
     *                                          Used by SenderLink/ReceiverLink to detect link rejection without
     *                                          confusing it with stale DETACH responses from previously closed links.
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
                    && self::detachHandle($frame['raw']) === $rejectOnDetachHandle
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

            $data = $this->transport->read(4096, $remaining);
            if ($data === null || (! $this->transport->isConnected() && $data === '')) {
                throw new ConnectionFailedException(
                    'Transport closed while awaiting frame with descriptor 0x' . dechex($descriptor)
                );
            }
            if ($data !== '') {
                $this->ingest($data);
            }
        }
    }

    /**
     * Returns the next available frame, or null when no frame arrived within $timeout seconds
     * (default: the session timeout) OR when the transport is closed. Callers must check
     * transport()->isConnected() to distinguish between "momentarily quiet" and "genuinely closed".
     * Heartbeat (empty) frames are consumed silently and never returned.
     *
     * @throws ConnectionClosedException when the broker closes the connection or ends the session
     */
    public function nextFrame(?float $timeout = null): ?string
    {
        if ($this->pendingFrames === [] && $this->transport->isConnected()) {
            $data = $this->transport->read(4096, $timeout);
            if ($data !== null && $data !== '') {
                $this->ingest($data);
            }
        }

        if ($this->pendingFrames === []) {
            return null;
        }
        $frame = array_shift($this->pendingFrames);

        return $frame['raw'];
    }

    /**
     * Parse raw transport bytes into frames, dropping heartbeats and failing fast on
     * connection/session teardown from the broker.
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
                $descriptor = is_array($performative) ? ($performative['descriptor'] ?? null) : null;
            } catch (FrameException) {
                $descriptor = null;
                $performative = null;
            }

            if ($descriptor === Descriptor::CLOSE) {
                $this->open = false;
                throw new ConnectionClosedException(
                    'Connection closed by broker' . self::describeError($performative['value'][0] ?? null),
                );
            }
            if ($descriptor === Descriptor::END && FrameParser::extractChannel($frame) === $this->channel) {
                $this->open = false;
                throw new ConnectionClosedException(
                    'Session ended by broker' . self::describeError($performative['value'][0] ?? null),
                );
            }

            $this->pendingFrames[] = ['raw' => $frame, 'descriptor' => is_int($descriptor) ? $descriptor : null];
        }
    }

    /**
     * Await the broker's ATTACH reply for $handle. A broker that refuses a link replies with a null
     * terminus (source for receivers, target for senders) and then DETACHes with an error
     * (spec §2.6.3); in that case this throws LinkRefusedException carrying the broker's error.
     *
     * @param  int  $terminusField  ATTACH field holding the remote terminus to check (5=source, 6=target)
     * @return array<int, mixed> the decoded ATTACH fields
     *
     * @throws LinkRefusedException
     */
    public function awaitAttach(int $handle, int $terminusField): array
    {
        $raw = $this->readFrameOfType(Descriptor::ATTACH, $handle);
        $performative = (new TypeDecoder(FrameParser::extractBody($raw)))->decode();
        $fields = is_array($performative) && is_array($performative['value'] ?? null) ? $performative['value'] : [];
        if (($fields[$terminusField] ?? null) !== null) {
            return $fields;
        }

        try {
            // Never-matching descriptor: returns only by throwing on our DETACH (or timing out).
            $this->readFrameOfType(-1, $handle);
        } catch (RuntimeException) {
        }
        throw new LinkRefusedException("AMQP link rejected by server (handle $handle)");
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

    private static function detachHandle(string $frame): ?int
    {
        $handle = self::performativeField($frame, 0);

        return is_int($handle) ? $handle : null;
    }
}
