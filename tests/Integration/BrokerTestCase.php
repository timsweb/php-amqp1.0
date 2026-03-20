<?php

declare(strict_types=1);

namespace AMQP10\Tests\Integration;

use AMQP10\Client\Client;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Closure;
use Throwable;

/**
 * Shared base class for broker integration tests.
 * Provides utilities used by both RabbitMqTestCase and IbmMqTestCase.
 */
abstract class BrokerTestCase extends TestCase
{
    abstract protected function amqpUri(): string;

    protected function newClient(): Client
    {
        return new Client($this->amqpUri());
    }

    /**
     * Run a test body inside the Revolt event loop.
     * All RevoltTransport operations (connect, read, send) require an event loop context.
     */
    protected function runInEventLoop(Closure $fn): void
    {
        $exception = null;
        EventLoop::queue(function () use ($fn, &$exception): void {
            try {
                $fn();
            } catch (Throwable $e) {
                $exception = $e;
            }
        });
        EventLoop::run();
        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Find an available TCP port on the loopback interface.
     */
    protected static function findFreePort(): int
    {
        $socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        if ($socket === false) {
            return 15672;
        }
        socket_bind($socket, '127.0.0.1', 0);
        socket_getsockname($socket, $addr, $port);
        socket_close($socket);

        return (int) $port;
    }
}
