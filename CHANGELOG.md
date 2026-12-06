# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed
- `filterJms()` had no effect: the selector was sent as a bare string, which Artemis ignores. It is
  now a described type (`apache.org:selector-filter:string`) under the `jms-selector` key, per the
  Apache filter registry.
- Consumers stalled for good after ~2048 messages per connection: the session incoming window was
  never advanced. Session flow control is now implemented both ways (spec §2.5.6).
- Fire-and-forget publishing ignored link credit, so RabbitMQ detached the link
  (`transfer-limit-exceeded`) and closed the session, and later sends were silently lost. Senders now
  wait for credit (spec §2.6.7).
- Each `$client->publish($address)` opened a new link that was never closed, so the session ran out
  of handles after ~255 calls. Builders with the same settings now share one link per connection, and
  handles are reused after detach.
- A publisher and a consumer on one client discarded each other's frames. Frames are now routed to
  their link by handle and delivery id.
- The management reply link ran out of credit after 10 requests on one `Management` instance.
- Frames nobody claimed piled up in memory for the life of the process. Unowned DISPOSITIONs (e.g.
  for a publish that already timed out) are now dropped, and other unclaimed frames are capped at
  `Session::MAX_PENDING_FRAMES` (256), with the oldest dropped first.
- Publishing after ~30s idle threw `FrameException`: broker heartbeat frames reached the publisher.
  Heartbeats are now consumed by the session and never surface.
- `credit(1)` consumers stopped after one message, and credit top-ups did not refill the window.
  The consumer now tops up to the full credit, counting from the broker's delivery-count.
- `withIdleTimeout()` below the 30s transport timeout had no effect.
- Virtual hosts were ignored: RabbitMQ only selects a vhost from `vhost:<name>`, so `amqp://host/v1`
  silently used `/`. The OPEN hostname now carries the prefix.
- Percent-encoded usernames and passwords in the URI were sent still encoded.
- A broker refusing a link (e.g. unknown queue) went unnoticed until a 30s timeout. It now throws
  `LinkRefusedException` straight away, carrying the broker's error.
- A broker CLOSE or END is now reported immediately as `ConnectionClosedException` with the broker's
  error, instead of a timeout.
- Reconnect: `Client::close()` no longer throws on a dead connection, publisher connection loss is
  retried, and `withReconnect()` consumers now reconnect when the connection drops. The retry budget
  resets after a successful delivery.
- Received messages now expose `subject()`, `durable()`, `priority()` and `ttl()`. AmqpValue string
  bodies and multi-section bodies are decoded.
- Application properties and annotations keep their types (int → long, float → double, bool, null).
  Previously everything became a string; non-scalar values now throw `InvalidArgumentException`.
- The decoder throws `FrameException` on truncated input, instead of PHP warnings and `TypeError`.

### Changed (breaking)
- `Session::nextFrame()` returns only frames no link claimed. Link traffic is delivered to
  `ReceiverLink::takeTransfer()` / `SenderLink::takeDisposition()`.
- `SenderLink::transfer()` blocks until the broker grants credit, and throws `MessageTimeoutException`
  if none arrives in time.
- New exceptions: `LinkDetachedException` (broker detached a link in use) and `LinkLimitException`
  (all link handles in use). `LinkRefusedException` now extends `LinkDetachedException`: IBM MQ
  accepts a link to an unknown queue and then detaches it, where RabbitMQ refuses the ATTACH. Catch
  `LinkDetachedException` to handle both.
- `TransportInterface::read()` takes an optional `?float $timeout` argument; custom transports
  must add it.
- Connection loss while awaiting a publish outcome throws `ConnectionFailedException`
  (was `PublishException`).
- `PerformativeEncoder::close()` now takes `(channel, errorCondition, errorDescription)` and encodes a
  spec-compliant error.

### Changed
- Apache ActiveMQ Artemis is now a tested broker: a new `Artemis` integration suite runs in CI.
  See `docs/brokers/artemis.md`.
- PHP 8.6 support: CI now tests PHP 8.2–8.6, plus a lowest-dependency job on 8.6.
- `revolt/event-loop` minimum raised to `^1.0.8`; v1.0.0–1.0.7 emit "Increment on non-numeric string"
  deprecations on PHP 8.3+.
- PHPUnit now fails on any deprecation, notice or warning.
- Dev: `laravel/pint` is no longer in `require-dev`; install it globally (`composer global require
  laravel/pint:^1.31`). Pint 1.31+ is needed for a deprecation-free run on PHP 8.6 but requires PHP 8.3,
  and locking it broke `composer install` on PHP 8.2.

## [0.1.0] - 2026-03-15

Initial release.

### Added

**Core protocol**
- AMQP 1.0 type system: encoder and decoder for all primitive and composite types
- Frame builder and parser with stream-safe TCP frame reassembly
- Performative encoder for all AMQP 1.0 and SASL performatives
- Descriptor constants for AMQP 1.0 performatives and message sections
- Session with spec-compliant BEGIN handshake and shared frame buffer (`readFrameOfType` / `nextFrame`)
- SenderLink and ReceiverLink with spec-compliant ATTACH handshake (awaits server response)
- Multi-frame TRANSFER support for large messages

**Transport**
- `RevoltTransport` — async transport using [Revolt](https://revolt.run/) Fibers for non-blocking I/O
- TLS support with configurable options (`cafile`, `verify_peer`, etc.)
- Transparent event loop: one-shot publish/connect operations work without event loop boilerplate
- Keepalive heartbeat using AMQP 1.0 idle-timeout negotiation

**Connection**
- SASL PLAIN and EXTERNAL authentication
- Virtual host from URI path (including `%2F` for the default `/` vhost)
- Server idle-timeout parsing from OPEN frame
- Typed exception hierarchy (`AmqpException`, `AuthenticationException`, `ConnectionException`, etc.)

**Messaging**
- `Publisher` / `PublisherBuilder` with fire-and-forget (pre-settled) mode and link caching
- `Consumer` / `ConsumerBuilder` with:
  - Configurable flow-control credit and credit replenishment
  - Stable link names for durable consumers
  - TerminusDurability and ExpiryPolicy configuration
  - Reconnect with configurable retries and backoff
  - Graceful shutdown via `stopOnSignal()` (requires `ext-pcntl`)
  - Consumer stop control via cached `Consumer` reference (`consumer()` before `run()`)
  - Idle timeout configuration (`withIdleTimeout()`)
- `Message` with fluent wither API (`withSubject`, `withContentType`, `withMessageId`, `withCorrelationId`, `withApplicationProperty`, `withTtl`, `withDurable`)
- `InboundMessage` — unified received-message object with delegated read accessors and settlement methods (`accept()`, `release()`, `reject()`, `modify()`)
- Modified outcome for dead-letter and retry-elsewhere patterns

**Stream filtering** (RabbitMQ streams)
- Bloom filter (`filterBloom()`) — efficient chunk-level Stage 1 filtering with `matchUnfiltered` support
- AMQP SQL filter (`filterAmqpSql()` / `filterSql()`) — Stage 2 server-side SQL expressions
- JMS SQL selector (`filterJms()`) — ActiveMQ/Artemis compatibility
- Offset-based consume (`Offset::offset()`, `Offset::first()`, `Offset::last()`, `Offset::timestamp()`)

**Management**
- `Management` API over HTTP-over-AMQP on the `/management` link
- Declare and delete queues (classic, quorum, stream)
- Declare and delete exchanges (direct, fanout, topic, headers)
- Bind queues to exchanges with routing key

**Client API**
- `Client` facade with fluent configuration (`withSasl()`, `withTlsOptions()`)
- RabbitMQ AMQP 1.0 v2 address format (`/queues/name`, `/exchanges/name/routing-key`)

**Testing**
- 260 unit tests, 476 assertions
- Integration test suite using [testcontainers-php](https://github.com/testcontainers/testcontainers-php) (requires Docker)
