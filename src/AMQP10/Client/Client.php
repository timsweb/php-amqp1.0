<?php

declare(strict_types=1);

namespace AMQP10\Client;

use AMQP10\Connection\Connection;
use AMQP10\Connection\Sasl;
use AMQP10\Connection\Session;
use AMQP10\Management\Management;
use AMQP10\Messaging\ConsumerBuilder;
use AMQP10\Messaging\Publisher;
use AMQP10\Messaging\PublisherBuilder;
use AMQP10\Protocol\FrameBuilder;
use AMQP10\Transport\RevoltTransport;
use AMQP10\Transport\TransportInterface;
use Revolt\EventLoop;
use Closure;
use RuntimeException;
use Throwable;

class Client
{
    private ?Connection $connection = null;

    private ?Session $session = null;

    /** @phpstan-ignore-next-line */
    private ?TransportInterface $activeTransport = null;

    private ?string $heartbeatTimerId = null;

    private ?Management $management = null;

    /** @var array<string, Publisher> open publishers shared by PublisherBuilders, keyed by link settings */
    private array $publishers = [];

    public function __construct(
        private readonly string $uri,
        private Config $config = new Config(),
        private readonly ?TransportInterface $transport = null,
    ) {}

    /**
     * Open the connection. Must be called before publish/consume/management.
     */
    public function connect(): static
    {
        $transport = $this->transport ?? new RevoltTransport(
            readTimeout: $this->config->timeout,
            tlsOptions: $this->config->tlsOptions,
        );
        $this->activeTransport = $transport;

        $connection = new Connection($transport, $this->uri, $this->config->sasl, $this->config->timeout);
        $connection->open();

        $this->connection = $connection;
        $this->session = new Session($transport, channel: 0, timeout: $this->config->timeout);
        $this->session->feed($connection->takeBufferedBytes());
        $this->session->begin();

        // Schedule heartbeat at half the negotiated idle timeout
        $idleMs = $connection->negotiatedIdleTimeout();
        if ($idleMs > 0) {
            $intervalSec = ($idleMs / 2) / 1000;
            $activeTransport = $transport;
            $this->heartbeatTimerId = EventLoop::repeat(
                $intervalSec,
                static function () use ($activeTransport): void {
                    try {
                        $activeTransport->send(FrameBuilder::keepalive());
                    } catch (Throwable) {
                        // Connection lost — let the next read detect it
                    }
                }
            );
            // Unreference so the heartbeat doesn't prevent the event loop from stopping
            // when there's no other work to do (e.g. after a one-shot publish).
            EventLoop::unreference($this->heartbeatTimerId);
        }

        return $this;
    }

    public function reconnect(): static
    {
        $this->management = null;
        $this->close();

        return $this->connect();
    }

    /**
     * Close the connection. Best-effort: a connection that is already dead (broker restart,
     * network failure) is cleaned up without throwing, so close() and reconnect() always work.
     */
    public function close(): void
    {
        $this->cancelHeartbeat();
        $management = $this->management;
        $publishers = $this->publishers;
        $session = $this->session;
        $this->publishers = [];
        $connection = $this->connection;
        $this->management = null;
        $this->session = null;
        $this->connection = null;
        $this->activeTransport = null;

        foreach ($publishers as $publisher) {
            self::quietly(static fn() => $publisher->close());
        }
        self::quietly(static fn() => $management?->close());
        self::quietly(static fn() => $session?->end());
        self::quietly(static fn() => $connection?->close());
    }

    private static function quietly(callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable) {
            // Peer already gone; nothing more to release.
        }
    }

    private function cancelHeartbeat(): void
    {
        if ($this->heartbeatTimerId !== null) {
            EventLoop::cancel($this->heartbeatTimerId);
            $this->heartbeatTimerId = null;
        }
    }

    public function isConnected(): bool
    {
        // The session sees a broker CLOSE/END first; the connection object does not.
        return ($this->connection?->isOpen() ?? false) && ($this->session?->isOpen() ?? true);
    }

    // --- Fluent config — do NOT mutate; return new instance ---

    public function withSasl(Sasl $sasl): static
    {
        $clone = clone $this;
        $clone->config = $this->config->with(sasl: $sasl);

        return $clone;
    }

    public function withTimeout(float $timeout): static
    {
        $clone = clone $this;
        $clone->config = $this->config->with(timeout: $timeout);

        return $clone;
    }

    /** @param array<string, mixed> $options */
    public function withTlsOptions(array $options): static
    {
        $clone = clone $this;
        $clone->config = $this->config->with(tlsOptions: $options);

        return $clone;
    }

    public function config(): Config
    {
        return $this->config;
    }

    // --- API ---

    public function publish(string $address): PublisherBuilder
    {
        return new PublisherBuilder(
            $this,
            $address,
            $this->config->timeout,
            $this->connection?->negotiatedMaxFrameSize() ?? 65536,
        );
    }

    public function consume(string $address): ConsumerBuilder
    {
        return new ConsumerBuilder($this, $address, $this->config->timeout);
    }

    /**
     * The open Publisher for $key, created with $factory if there is none (or it was closed).
     * Lets every `publish($address)` call reuse one link instead of attaching a new one.
     *
     * @param  Closure(): Publisher  $factory
     */
    public function sharedPublisher(string $key, Closure $factory): Publisher
    {
        $publisher = $this->publishers[$key] ?? null;
        if ($publisher === null || ! $publisher->isUsable()) {
            $publisher = $factory();
            $this->publishers[$key] = $publisher;
        }

        return $publisher;
    }

    public function management(): Management
    {
        if ($this->management === null || $this->management->isClosed()) {
            $this->management = new Management($this->session(), $this->config->timeout);
        }

        return $this->management;
    }

    public function session(): Session
    {
        if ($this->session === null) {
            throw new RuntimeException('Call connect() before using the client');
        }

        return $this->session;
    }
}
