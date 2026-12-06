<?php

declare(strict_types=1);

namespace AMQP10\Tests\Exception;

use AMQP10\Exception\LinkDetachedException;
use AMQP10\Exception\LinkRefusedException;
use PHPUnit\Framework\TestCase;

class LinkExceptionHierarchyTest extends TestCase
{
    /**
     * RabbitMQ refuses a link to an unknown queue at ATTACH; IBM MQ accepts the ATTACH and detaches
     * immediately. Catching LinkDetachedException must handle both.
     */
    public function test_a_refused_link_is_a_detached_link(): void
    {
        $this->assertInstanceOf(LinkDetachedException::class, new LinkRefusedException('refused'));
    }
}
