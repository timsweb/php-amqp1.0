<?php

declare(strict_types=1);

namespace AMQP10\Tests\Integration;

use Testcontainers\Container\Container;
use Testcontainers\Wait\WaitForLog;
use Throwable;

/**
 * Base class for integration tests against Apache ActiveMQ Artemis.
 *
 * Starts one Artemis container per test class. Artemis auto-creates addresses on first use, and
 * needs the "queue" capability on links: without it an address is treated as a topic, and messages
 * published with no subscriber are dropped.
 */
abstract class ArtemisTestCase extends BrokerTestCase
{
    private const IMAGE = 'apache/activemq-artemis:2.44.0-alpine';

    private static ?Container $container = null;

    private static string $amqpUri = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (self::$container !== null) {
            return;
        }

        $hostPort = self::findFreePort();
        self::$container = Container::make(self::IMAGE)
            ->withEnvironment('ARTEMIS_USER', 'artemis')
            ->withEnvironment('ARTEMIS_PASSWORD', 'artemis')
            // Artemis blocks producers (by withholding link credit) once the disk is over 90% full,
            // which a busy Docker Desktop VM often is. Tests are not about disk limits.
            ->withEnvironment('JAVA_ARGS_APPEND', '-Dbrokerconfig.maxDiskUsage=100')
            ->withPort((string) $hostPort, '5672')
            ->withWait(new WaitForLog('AMQ221007'));
        self::$container->run();
        self::$amqpUri = sprintf('amqp://artemis:artemis@localhost:%d/', $hostPort);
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
        }
    }

    protected function amqpUri(): string
    {
        return self::$amqpUri;
    }
}
