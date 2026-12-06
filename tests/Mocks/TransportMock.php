<?php

declare(strict_types=1);

namespace AMQP10\Tests\Mocks;

use AMQP10\Exception\ConnectionFailedException;
use AMQP10\Protocol\FrameParser;
use AMQP10\Protocol\TypeDecoder;
use AMQP10\Transport\TransportInterface;

class TransportMock implements TransportInterface
{
    private bool $connected = false;

    private string $incoming = '';

    private string $outgoing = '';

    private bool $emptyReadMode = false;

    private bool $failSends = false;

    /** @var array<int, array{descriptor: int, bytes: string}> replies released when a matching frame is sent */
    private array $replies = [];

    /** @var array<int, float|null> Timeouts passed to read(), in call order. */
    public array $readTimeouts = [];

    public function connect(string $uri): void
    {
        $this->connected = true;
    }

    public function disconnect(): void
    {
        $this->connected = false;
    }

    public function send(string $bytes): void
    {
        if ($this->failSends) {
            throw new ConnectionFailedException('Failed to write to socket');
        }
        $this->outgoing .= $bytes;
        $this->releaseReplies($bytes);
    }

    public function setEmptyReadMode(bool $emptyForever = true): void
    {
        $this->emptyReadMode = $emptyForever;
    }

    /**
     * Queue $bytes as incoming once the client sends a frame whose performative has $descriptor,
     * modelling a broker that answers (e.g. DISPOSITION after TRANSFER) rather than speaks first.
     */
    public function queueAfterSending(int $descriptor, string $bytes): void
    {
        $this->replies[] = ['descriptor' => $descriptor, 'bytes' => $bytes];
    }

    private function releaseReplies(string $sent): void
    {
        if ($this->replies === []) {
            return;
        }
        $parser = new FrameParser();
        $parser->feed($sent);
        foreach ($parser->readyFrames() as $frame) {
            $body = FrameParser::extractBody($frame);
            if ($body === '') {
                continue;
            }
            $perf = (new TypeDecoder($body))->decode();
            $descriptor = is_array($perf) ? ($perf['descriptor'] ?? null) : null;
            foreach ($this->replies as $i => $reply) {
                if ($reply['descriptor'] === $descriptor) {
                    $this->incoming .= $reply['bytes'];
                    unset($this->replies[$i]);
                    $this->replies = array_values($this->replies);

                    break;
                }
            }
        }
    }

    /** Make every subsequent send() fail, as on a socket the peer has closed. */
    public function failSends(bool $fail = true): void
    {
        $this->failSends = $fail;
    }

    public function read(int $length = 4096, ?float $timeout = null): ?string
    {
        if (count($this->readTimeouts) < 1000) { // bounded: polling loops call read() very often
            $this->readTimeouts[] = $timeout;
        }
        if ($this->emptyReadMode) {
            return '';
        }
        if (! $this->connected || $this->incoming === '') {
            return '';
        }
        $chunk = substr($this->incoming, 0, $length);
        $this->incoming = substr($this->incoming, $length);

        return $chunk;
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function queueIncoming(string $bytes): void
    {
        $this->incoming .= $bytes;
    }

    public function sent(): string
    {
        return $this->outgoing;
    }

    public function clearSent(): void
    {
        $this->outgoing = '';
    }
}
