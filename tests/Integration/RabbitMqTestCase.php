<?php

declare(strict_types=1);

namespace AMQP10\Tests\Integration;

use Testcontainers\Container\Container;
use Testcontainers\Wait\WaitForLog;
use Throwable;

/**
 * Base class for integration tests that need a live RabbitMQ broker.
 *
 * Starts a single RabbitMQ container for the entire test class (setUpBeforeClass)
 * and stops it afterwards (tearDownAfterClass). Tests within a class share the
 * same broker instance for speed.
 */
abstract class RabbitMqTestCase extends BrokerTestCase
{
    private static ?Container $container = null;

    private static string $amqpUri = '';

    /** Host port that RabbitMQ's 5672 is mapped to on the test runner. */
    private static int $hostPort = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (self::$container !== null) {
            // Already running (e.g. if PHPUnit reuses the process across test classes).
            return;
        }

        self::$hostPort = self::findFreePort();

        self::$container = Container::make('rabbitmq:4-management')
            ->withPort((string) self::$hostPort, '5672')
            ->withWait(new WaitForLog('Server startup complete'));

        self::$container->run();

        self::$amqpUri = sprintf('amqp://guest:guest@localhost:%d/', self::$hostPort);
    }

    public static function tearDownAfterClass(): void
    {
        parent::tearDownAfterClass();

        if (self::$container !== null) {
            try {
                self::$container->stop();
            } catch (Throwable) {
            }
            try {
                self::$container->remove();
            } catch (Throwable) {
            }
            self::$container = null;
            self::$amqpUri = '';
            self::$hostPort = 0;
        }
    }

    protected function amqpUri(): string
    {
        return self::$amqpUri;
    }
}
