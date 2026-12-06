<?php

declare(strict_types=1);

namespace AMQP10\Transport;

use AMQP10\Exception\ConnectionFailedException;

interface TransportInterface
{
    /** @throws ConnectionFailedException */
    public function connect(string $uri): void;

    public function disconnect(): void;

    /** @throws ConnectionFailedException */
    public function send(string $bytes): void;

    /**
     * Read up to $length bytes, waiting at most $timeout seconds (null: the transport's default)
     * for data to arrive. Returns empty string if no data arrived in time.
     * Returns null if connection closed by peer.
     *
     * @throws ConnectionFailedException
     */
    public function read(int $length = 4096, ?float $timeout = null): ?string;

    /** @phpstan-impure the answer changes as the peer closes the connection */
    public function isConnected(): bool;
}
