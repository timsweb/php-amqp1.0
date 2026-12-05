<?php

declare(strict_types=1);

namespace AMQP10\Tests\Connection;

use AMQP10\Connection\Connection;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class VirtualHostTest extends TestCase
{
    private function extractVhost(string $uri): string
    {
        $method = new ReflectionMethod(Connection::class, 'resolveVhost');

        return $method->invoke(null, $uri);
    }

    public function test_no_path_returns_hostname(): void
    {
        $this->assertSame('broker.internal', $this->extractVhost('amqp://user:pass@broker.internal'));
    }

    public function test_path_slash_only_returns_hostname(): void
    {
        $this->assertSame('broker.internal', $this->extractVhost('amqp://user:pass@broker.internal/'));
    }

    // RabbitMQ only selects a vhost from the OPEN hostname when it is prefixed with "vhost:";
    // a bare name silently falls back to the default vhost "/".
    public function test_explicit_vhost_is_sent_with_rabbitmq_vhost_prefix(): void
    {
        $this->assertSame('vhost:production', $this->extractVhost('amqp://user:pass@broker.internal/production'));
    }

    public function test_url_encoded_default_vhost(): void
    {
        $this->assertSame('vhost:/', $this->extractVhost('amqp://user:pass@broker.internal/%2F'));
    }

    public function test_url_encoded_vhost_name_is_decoded(): void
    {
        $this->assertSame('vhost:my vhost', $this->extractVhost('amqp://u:p@broker.internal/my%20vhost'));
    }
}
