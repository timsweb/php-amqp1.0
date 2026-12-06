# Agent Guide — php-amqp1.0

This file is for AI agents working on this codebase. It covers architecture, conventions, and hard-won lessons from building and debugging this library.

---

## Project Overview

A modern PHP 8.1+ AMQP 1.0 client for RabbitMQ 4.0+ and IBM MQ 9.4.2+. The library is hand-rolled — no AMQP framework dependency. Every byte on the wire is encoded by code in this repo.

**GitHub:** https://github.com/timsweb/php-amqp1.0
**Packagist:** `php-amqp10/client`
**Namespace:** `AMQP10\` → `src/AMQP10/`
**Tests:** `AMQP10\Tests\` → `tests/`

---

## Architecture

Strict layered architecture. Each layer only depends on the layer below it.

```
Client API          src/AMQP10/Client/
  └─ Messaging      src/AMQP10/Messaging/       (Consumer, Publisher, Message, etc.)
  └─ Management     src/AMQP10/Management/      (queue/exchange/binding operations)
       └─ Connection  src/AMQP10/Connection/    (Session, SenderLink, ReceiverLink, etc.)
            └─ Transport  src/AMQP10/Transport/ (BlockingAdapter, TransportInterface)
                 └─ Protocol  src/AMQP10/Protocol/ (TypeEncoder/Decoder, FrameParser, PerformativeEncoder, Descriptor)
```

**Single session model:** The `Client` opens one TCP connection and one AMQP session (channel 0), shared by management, publish, and consume operations. There is no connection pooling.

---

## Key Files

| File | Role |
|------|------|
| `src/AMQP10/Protocol/TypeEncoder.php` | Encodes PHP values → AMQP 1.0 wire bytes |
| `src/AMQP10/Protocol/TypeDecoder.php` | Decodes AMQP 1.0 wire bytes → PHP values |
| `src/AMQP10/Protocol/PerformativeEncoder.php` | Builds complete AMQP frames (ATTACH, FLOW, TRANSFER, etc.) |
| `src/AMQP10/Protocol/Descriptor.php` | Numeric constants for all AMQP performative/section descriptors |
| `src/AMQP10/Connection/Session.php` | Manages the frame buffer and `readFrameOfType()` |
| `src/AMQP10/Messaging/Consumer.php` | Builds the filter-set map and drives the receive loop |
| `src/AMQP10/Messaging/ConsumerBuilder.php` | Fluent API for setting up consumers |
| `tests/Integration/RabbitMqTestCase.php` | Base class for RabbitMQ integration tests — spins up a container automatically |
| `tests/Integration/IbmMqTestCase.php` | Base class for IBM MQ integration tests — requires a locally-built Docker image or `IBMMQ_AMQP_URI` env var |

---

## Running Tests

```bash
# Unit tests only (no broker needed)
./vendor/bin/phpunit --testsuite Unit

# Unit + RabbitMQ integration tests — what CI runs (RabbitMQ starts automatically via testcontainers)
./vendor/bin/phpunit --testsuite Unit,Integration

# Apache ActiveMQ Artemis integration tests (Artemis starts automatically via testcontainers)
./vendor/bin/phpunit --testsuite Artemis

# IBM MQ integration tests — against a locally-built Docker image (see docs/brokers/ibm-mq.md)
./vendor/bin/phpunit --testsuite IbmMq

# IBM MQ integration tests — against an external IBM MQ instance
IBMMQ_AMQP_URI="amqp://app:passw0rd@your-host:5672/" ./vendor/bin/phpunit --testsuite IbmMq
```

The `Integration` suite covers RabbitMQ only; `Artemis` covers Apache ActiveMQ Artemis and runs in CI too. The `IbmMq` suite is kept separate because it requires a locally-built Docker image (`ibm-mqadvanced-server-dev:9.4.2.1-amd64`) that cannot be pulled from a registry — see `docs/brokers/ibm-mq.md` for the build procedure. Running `vendor/bin/phpunit` with no arguments runs every suite including `IbmMq`, so always use explicit suite names.

---

## Style Checking

This project uses **Laravel Pint** with the **PER 3.0** preset for automated style checking and fixes.

```bash
# Pint is installed globally, not via require-dev (see below)
composer global require laravel/pint:^1.31

# Check code style
pint --test

# Auto-fix style issues
pint
```

**PER 3.0** (PHP-ECMA-Reference) is a modern, opinionated coding standard based on PSR-12 but with stricter rules. See the [PER specification](https://github.com/php-fig/per) for details.

Style checking runs automatically in CI via `pint --test` on the PHP 8.6 job. New code should pass Pint before committing.

Pint is deliberately **not** in `require-dev`. Pint 1.31+ requires PHP 8.3, and `composer.lock` is shared by every PHP version in the CI matrix: a locked dev dependency that excludes PHP 8.2 makes `composer install` fail on 8.2 before any test runs. Run `composer check-platform-reqs --lock` on the lowest supported PHP before adding a dev dependency.

---

## Static Analysis

This project uses **PHPStan** at a strict level. Run it before committing:

```bash
./vendor/bin/phpstan analyse
```

All `array` parameters that hold typed values must have a generic annotation (`array<string>`, `array<int, string>`, etc.). PHPStan will reject bare `array` types.

---

## Conventions

- All files have `declare(strict_types=1)` at the top.
- No magic, no dynamic property access, no reflection outside tests.
- `TypeDecoder` treats `STR8` and `SYM8` identically — both decode to PHP `string`. The distinction only matters on the wire (encoding side).
- Pre-encoded binary strings are passed around as `string` in PHP. The type system doesn't distinguish "AMQP-encoded bytes" from "plain string" — rely on naming conventions (`$encodedFoo`).

---

## Lessons Learned

These are non-obvious protocol and implementation details discovered through debugging against a real RabbitMQ broker. Read these before touching filters, session handling, or frame buffering.

### 1. AMQP filter-set: map KEY and described-type DESCRIPTOR can be different symbols

This is the single most confusing aspect of RabbitMQ's AMQP 1.0 filter implementation.

For the SQL filter in RabbitMQ 4.x:
- The **filter-set map key** (what RabbitMQ's `parse_filters/2` pattern-matches on) is: `sql-filter`
- The **described type's internal descriptor** (what `check_descriptor/1` validates) is: `amqp:sql-filter`

```php
// CORRECT
$mapKey     = TypeEncoder::encodeSymbol('sql-filter');        // map KEY
$descriptor = TypeEncoder::encodeSymbol('amqp:sql-filter');   // described type DESCRIPTOR
$pairs[$mapKey] = TypeEncoder::encodeDescribed($descriptor, TypeEncoder::encodeString($sql));

// WRONG — using the same symbol for both silently bypasses the filter
$descriptor = TypeEncoder::encodeSymbol('sql-filter');
$pairs[$descriptor] = TypeEncoder::encodeDescribed($descriptor, ...);
```

When `check_descriptor` returns `error`, RabbitMQ silently ignores the filter and delivers all messages — no error, no rejection, just wrong behaviour.

Verified by decompiling `rabbit_amqp_filter_sql.beam` from the running container:
```bash
docker exec <container> erl -noshell -eval '
  {ok, {_, [{abstract_code, {_, AC}}]}} = beam_lib:chunks(
    "/opt/rabbitmq/plugins/rabbit-4.2.4/ebin/rabbit_amqp_filter_sql.beam",
    [abstract_code]),
  io:format("~p~n", [AC]), halt().'
```

### 2. RabbitMQ streams default to "next" offset — always specify an offset

For **stream queues**, a consumer without an explicit offset specification starts from `next` (i.e., only new messages published after the consumer connects). There is no equivalent of "deliver existing messages" like classic queues have.

If you publish messages and then subscribe without an offset, you receive nothing. Always add `->offset(Offset::first())` when you want to read existing stream content.

```php
// WRONG for streams — receives nothing if messages already exist
$client->consume($address)->filterBloom(['invoices'])->run();

// CORRECT
$client->consume($address)->offset(Offset::first())->filterBloom(['invoices'])->run();
```

This does not apply to classic or quorum queues.

### 3. Session is the only frame reader; links are routed to by the broker's handle

The `Client` shares one session between management, publishers and consumers, so every incoming frame must reach the right party. `Session` does this in two steps per frame:

1. `account()`: session-level bookkeeping, exactly once per frame. This covers incoming/outgoing windows, throwing on CLOSE/END, and dropping heartbeats.
2. `route()`: TRANSFER/FLOW/DETACH go to the link registered for the **broker's** handle (field 1 of its ATTACH reply, which may differ from ours). DISPOSITION goes to the sender that owns each delivery id in `[first, last]`. Anything unclaimed stays in `pendingFrames` for `readFrameOfType()`/`nextFrame()`.

Never read frames with `nextFrame()` in messaging code. Wait on your link's inbox (`ReceiverLink::takeTransfer()`, `SenderLink::takeDisposition()`) and call `Session::pump($remaining)` between checks. The old pattern of reading `nextFrame()` and discarding what you don't want silently drops other links' frames.

The broker's ATTACH reply and its first FLOW/TRANSFERs often arrive in **one** read, before the link is registered. Those frames stay pending and `awaitAttach()` replays them. Replays go through `route()` only, so windows are not counted twice.

Handles are freed (and reused, lowest first) only when the broker's DETACH for that link arrives. A broker-initiated DETACH must be answered (spec §2.6.5).

### 4. Bloom filter: multiple values must be a LIST of strings, not an ARRAY of symbols

RabbitMQ's Erlang decoder expects:
- Single value: `{described, {symbol, "rabbitmq:stream-filter"}, {utf8, "invoices"}}`
- Multiple values: `{described, {symbol, "rabbitmq:stream-filter"}, {list, [{utf8, "a"}, {utf8, "b"}]}}`

Use `TypeEncoder::encodeList(array_map(fn($v) => TypeEncoder::encodeString($v), $values))` for multiple values — not `encodeSymbolArray()`, which produces an AMQP ARRAY of SYM8 elements.

### 5. SQL filter expression syntax: use `properties.subject`, not just `subject`

RabbitMQ's SQL lexer (`rabbit_amqp_sql_lexer.beam`) recognises the `properties.` prefix and maps it to the AMQP standard properties section via `rabbit_amqp_util:section_field_name_to_atom/1`. The expression `properties.subject = 'foo'` is valid and queries the AMQP standard properties `subject` field.

Application properties are accessed by bare key name: `region = 'EMEA'`.

### 6. Decompile RabbitMQ beam files when documentation is ambiguous

RabbitMQ's AMQP 1.0 filter documentation doesn't always match the implementation. When in doubt, decompile the relevant `.beam` file from a running container. The abstract code is readable Erlang-like AST. Key files:

```
/opt/rabbitmq/plugins/rabbit-4.2.4/ebin/rabbit_amqp_filter.beam       # parse_filters/2
/opt/rabbitmq/plugins/rabbit-4.2.4/ebin/rabbit_amqp_filter_sql.beam   # SQL parse/eval
/opt/rabbitmq/plugins/rabbit-4.2.4/ebin/rabbit_amqp_util.beam         # section_field_name_to_atom/1
/opt/rabbitmq/plugins/rabbit-4.2.4/ebin/rabbit_amqp_sql_lexer.beam    # tokenizer
```

### 7. Background EventLoop watchers MUST be unreferenced

The library uses a "transparent event loop" pattern: `RevoltTransport::send()` and `read()` detect `Fiber::getCurrent()` and, when called outside a Fiber, wrap operations in `EventLoop::queue() + EventLoop::run()`. This only terminates correctly when no **referenced** persistent watchers are alive.

Any `EventLoop::repeat()` or other persistent watcher that exists for background purposes (e.g. the AMQP heartbeat timer in `Client::connect()`) must be marked as background work with `EventLoop::unreference()` immediately after creation:

```php
$this->heartbeatTimerId = EventLoop::repeat($intervalSec, $callback);
EventLoop::unreference($this->heartbeatTimerId); // REQUIRED — omitting this causes every one-shot operation to hang forever
```

**Unreferenced watchers still fire** — the connection stays alive — but they no longer prevent `EventLoop::run()` from returning when the real work is done.

The canary tests in `tests/Unit/Transport/EventLoopInvariantsTest.php` guard against this regression. If those tests hang, a referenced persistent watcher has been introduced somewhere.

### 8. Management instances track their own closed state; Client caches them

`Client::management()` caches the `Management` instance to avoid leaking AMQP links on repeated calls. However, callers may close management explicitly with `$mgmt->close()` and then call `$client->management()` again expecting a fresh, usable instance.

To support this, `Management` tracks whether it has been closed (`isClosed()`), and `Client::management()` creates a new instance if the cached one is closed:

```php
if ($this->management === null || $this->management->isClosed()) {
    $this->management = new Management($this->session(), $this->config->timeout);
}
```

**Why this matters:** a closed `Management` has detached its AMQP sender/receiver links. Using it for further requests sends frames with dead handles. The broker responds with an error frame that `awaitResponse()` silently ignores (it only looks for TRANSFER frames), causing a 30-second timeout spin before throwing `ManagementException`.

### 9. IBM MQ: ATTACH capabilities are required for queue routing

IBM MQ's AMQP service treats **all** target addresses as topic strings by default. Without `capabilities=["queue"]` in the ATTACH frame's target terminus (field 6), IBM MQ will respond with `amqp:not-found` on every TRANSFER even for valid queue names. The AMQP trace logs `targetObjectType:topic` in this case.

Always use `withTargetCapabilities(['queue'])` on `PublisherBuilder` and `withSourceCapabilities(['queue'])` on `ConsumerBuilder` when targeting an IBM MQ queue. These propagate via `PerformativeEncoder::attach()` → `encodeTarget()` / `encodeSource()`.

The IBM MQ AMQP trace at `/mnt/mqm/data/trace/amqpRunMQXRService_*.trc` is invaluable — it logs the full decoded ATTACH and TRANSFER frames including capabilities and target object type.

### 10. IBM MQ: the message properties 'to' field is required when sending to a queue

Even when the ATTACH frame already specifies a target address, IBM MQ requires the AMQP message properties `to` field (section 3.2.4, field 2) to also name the destination queue. Without it, IBM MQ throws `AMQXR0032E: ClientIdentifier '...' has not specified an address to obtain the destination name` and rejects the message.

Use `PublisherBuilder::withMessageToAddress()` to inject the target address into the `to` field automatically. Internally, `Publisher::send()` passes the address to `MessageEncoder::encode()` as `$toAddress`, which is used as a fallback when `$props['to']` is not already set on the message.

This is IBM MQ-specific behaviour. RabbitMQ ignores the `to` field when the ATTACH target is set.

### 11. IBM MQ: the AMQP service does not start automatically with the queue manager

`CONTROL(QMGR)` in the MQSC `ALTER SERVICE` statement starts `amqpcsea` (the C side) but does **not** launch the Java `RunMQXRService` listener that accepts AMQP TCP connections. The listener must be started explicitly:

```bash
echo 'START SERVICE(SYSTEM.AMQP.SERVICE)' | runmqsc QM1
```

Additionally, IBM MQ's CHLAUTH backstop rule blocks all channels by default. The MQSC template sets an exception for `SYSTEM.DEF.AMQP` (the template channel), but CHLAUTH checks use the **actual** AMQP channel name (e.g. `DEV.AMQP`). Add the rule for the real channel after the container starts:

```bash
echo "SET CHLAUTH('DEV.AMQP') TYPE(ADDRESSMAP) ADDRESS('*') USERSRC(CHANNEL) CHCKCLNT(REQUIRED) ACTION(REPLACE)" | runmqsc QM1
```

See `tests/Integration/IbmMqTestCase::setUpBeforeClass()` for the full startup sequence.

### 12. IBM MQ: sender ATTACH with null source causes a NullPointerException

IBM MQ 9.4.2's `AMQPServerSessionV10.processProtonUpdates` throws `java.lang.NullPointerException` at line 1564 when the sender ATTACH frame has a null source terminus. The AMQP 1.0 spec permits a null source on sender links, but IBM MQ does not handle it gracefully.

`Publisher` works around this by always sending `source: ''` (an empty string SOURCE terminus). This is harmless on RabbitMQ.

### 13. Unit tests passing does not mean the wire format is correct

`TypeDecoder` decodes both `STR8` and `SYM8` to plain PHP strings, so unit tests asserting decoded map structure can't tell whether the encoder chose the right AMQP type. Always validate filter behaviour against a live RabbitMQ instance when changing encoding logic.

---

### 14. Flow control: obey credit and windows, and keep advancing ours

RabbitMQ 4.2 enforces both levels, measured on 2026-12-05:

- **Session (§2.5.6).** BEGIN reply `incoming-window=400`. Each TRANSFER *frame* uses one unit. The client sends a session FLOW when half its own incoming window is used. Without that, a consumer stalls for good after exactly `incoming-window` transfers (2048 here).
- **Link (§2.6.7).** RabbitMQ grants a new sender `link-credit=170`. Each *delivery* (however many frames) uses one credit. Exceeding it gets `amqp:link:transfer-limit-exceeded`, then the **whole session** is closed, and every later send on it fails. `SenderLink::transfer()` therefore waits for credit.
- `link-credit` is relative to `delivery-count`. Receivers top up with `grantCredit($credit, $deliveryCount)` from the sender's initial-delivery-count (ATTACH field 9). Senders compute `flow.delivery-count + flow.link-credit - deliveryCount`. All of these are uint32 serial numbers: wrap with `& 0xFFFFFFFF`.
- Every link that receives must replenish credit, management's reply link included (it used to run dry after 10 requests).

### 15. RabbitMQ selects the vhost from `vhost:<name>` in the OPEN hostname

RabbitMQ 4.x only honours the OPEN `hostname` field as a virtual host when it is prefixed with `vhost:`. A bare name such as `production` is accepted and **silently uses the default vhost `/`**. An unknown `vhost:<name>` makes the broker drop the TCP connection without a CLOSE frame (the broker logs `virtual host '...' does not exist`). `Connection::resolveVhost()` adds the prefix only when the URI has a path, so URIs ending in `/` (e.g. IBM MQ's) still send the plain host name.

### 16. IBM MQ accepts links to unknown queues, then detaches them

RabbitMQ refuses an ATTACH to a missing queue (null terminus in its reply, then DETACH). IBM MQ 9.4.2 instead echoes the terminus, so the link looks attached, and detaches it about a millisecond later with `amqp:not-found` (`AMQXR2097E ... MQRC 2085`). The client reports this as `LinkDetachedException`, the parent of `LinkRefusedException`. Measured on 2026-12-06 with `IbmMqPublishConsumeTest`.

To empty an IBM MQ queue from MQSC use `CLEAR QLOCAL(name)`. There is no `PURGE QLOCAL` command.

### 17. Artemis: the queue capability, JMS selector encoding, and disk-full blocking

Measured against Artemis 2.44 on 2026-12-06:

- Without `capabilities=["queue"]` an auto-created address is multicast. A publish is **accepted** and the message is dropped if nobody is subscribed, so there's no error at all.
- The JMS selector must be a described type: map key `jms-selector`, descriptor `apache.org:selector-filter:string`, value the selector string. A bare string under the descriptor symbol is silently ignored and every message is delivered. This is the same trap as lesson 1.
- Above 90% disk usage Artemis blocks producers by never granting link credit (`AMQ222212`). Ours times out with "Timeout awaiting link credit". `ArtemisTestCase` starts the broker with `-Dbrokerconfig.maxDiskUsage=100`.

## Debugging Tips

**Capture what's being sent:** Add a hex dump before `$session->transport()->send(...)` in `ReceiverLink::attach()` to inspect the raw ATTACH frame.

**RabbitMQ logs:** Run with `docker logs -f <container>`. A "client unexpectedly closed TCP connection" warning after ~29s means the PHP side timed out waiting for an ATTACH response — RabbitMQ likely rejected the frame silently or via connection CLOSE.

**Beam decompilation:** See Lesson 6 above. The `abstract_code` chunk gives readable function bodies. Pipe through `grep` or write to a file.
