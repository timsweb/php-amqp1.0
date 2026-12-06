# Apache ActiveMQ Artemis

Tested against Artemis 2.44 (`apache/activemq-artemis:2.44.0-alpine`) in CI. Artemis speaks
AMQP 1.0 natively on port 5672.

## Differences from RabbitMQ

| Concern | RabbitMQ | Artemis |
|---------|----------|---------|
| Address format | `/queues/my-queue`, `/exchanges/my-ex/key` | Bare address name: `orders` |
| Queue capability | Not required | `withTargetCapabilities(['queue'])` and `withSourceCapabilities(['queue'])`. Without them Artemis treats the address as a topic (multicast): a message published with no subscriber is accepted and then dropped |
| Queue declaration | Via management API | Addresses and queues are auto-created on first use (default broker settings). The RabbitMQ management API is not available |
| Filters | AMQP SQL and Bloom on streams | JMS selectors via `filterJms()` |

## Usage

```php
$client = (new Client('amqp://artemis:artemis@localhost:5672/'))->connect();

$client->publish('orders')
    ->withTargetCapabilities(['queue'])
    ->send((new Message('...'))->withApplicationProperty('region', 'EMEA'));

$client->consume('orders')
    ->withSourceCapabilities(['queue'])
    ->filterJms("region = 'EMEA'")
    ->handle(function (InboundMessage $m) { $m->accept(); })
    ->run();
```

## Troubleshooting

**Publishing times out with "Timeout awaiting link credit".** Artemis blocks producers once its
disk is more than 90% full (`max-disk-usage`). It does this by never granting link credit, and logs
`AMQ222212: Disk Full! Blocking message production`. Free disk space, or raise the limit. The
integration tests start Artemis with `-Dbrokerconfig.maxDiskUsage=100` for this reason, because a
Docker Desktop VM is often nearly full.

## Running the integration tests

```bash
./vendor/bin/phpunit --testsuite Artemis   # starts Artemis via testcontainers; requires Docker
```
