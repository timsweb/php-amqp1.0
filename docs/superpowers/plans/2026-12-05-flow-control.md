# Session/Link Flow Control and Frame Routing Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make long-running publishers and consumers correct: obey session windows and link credit, route each incoming frame to the link it belongs to, and reuse link handles.

**Architecture:** `Session` becomes the single dispatcher for incoming frames. It tracks the session windows and sends session FLOWs, maps the broker's handles to registered links, and routes TRANSFER/FLOW/DETACH by handle and DISPOSITION by delivery id. Links keep their own inboxes and credit state. Publisher, Consumer and Management wait by calling `Session::pump()` until their link's inbox has what they need.

**Tech Stack:** PHP 8.2–8.6, Revolt event loop, PHPUnit 10, PHPStan level 8, Pint PER-3.

**Spec:** AMQP 1.0 Transport §2.5.6 (session flow control), §2.6.7 (link flow control), §2.6.2 (handle reuse). The bugs it fixes are findings 2, 3 and 5 of the 2026-12-05 review, all confirmed against RabbitMQ 4.2.4.

## Facts measured on RabbitMQ 4.2.4 (2026-12-05)

- BEGIN reply: `next-outgoing-id=0, incoming-window=400, outgoing-window=4294967295, handle-max=255`.
- After a sender ATTACH, the broker sends `FLOW{handle=0, delivery-count=0, link-credit=170}`.
- Exceeding link credit leads to DETACH `amqp:link:transfer-limit-exceeded`, then the session is closed.
- A consumer stalls after exactly 2048 incoming transfers when `next-incoming-id`/`incoming-window` are never advanced.
- `$client->publish($a)->send()` fails on the 255th call (handle exhaustion).

## Global Constraints

- `declare(strict_types=1)`, PHPStan level 8 clean, Pint PER-3 clean, and PHPUnit with zero deprecations, notices and warnings on PHP 8.2 and 8.6.
- Transfer ids, delivery ids and delivery counts are uint32 serial numbers: wrap with `& 0xFFFFFFFF`.
- Each TRANSFER *frame* consumes one transfer id and one unit of session window. Each *delivery* (a multi-frame message counts once) consumes one delivery id and one unit of link credit.
- Public API stays source-compatible except where the CHANGELOG already notes a break.

## Review Focus

1. Multi-frame (large) messages while windows are near zero: frames must not be counted as deliveries for credit, and each frame must be counted for the session window. Test: `test_large_message_consumes_one_credit_and_n_window_units` (Task 3).
2. Publisher and consumer on one client at the same time: neither may drop the other's frames. Test: `test_transfer_for_consumer_is_kept_while_publisher_awaits_disposition` (Task 2).
3. Broker handle differs from our handle: route by the broker's handle from its ATTACH reply. Test: `test_frames_routed_by_remote_handle` (Task 2).
4. Fire-and-forget burst larger than the credit: send blocks until a FLOW arrives, and times out with `MessageTimeoutException` if none does. Test: `test_transfer_waits_for_credit_then_times_out` (Task 3).
5. Repeated `publish()` on one client: no new link per call. Test: `test_publish_builders_share_one_link_per_address` (Task 5).

---

### Task 1: Session flow-control state and session FLOW

**Files:** Modify `src/AMQP10/Connection/Session.php`. Test: `tests/Unit/Connection/SessionFlowControlTest.php`.

**Interfaces — Produces:**
- `Session::nextTransferId(): int`, which consumes one outgoing transfer id and one unit of the remote incoming window.
- `Session::awaitOutgoingWindow(float $deadline): void`, which pumps until the remote incoming window > 0 and throws `MessageTimeoutException` at the deadline.
- `Session::pump(?float $timeout = null): bool`, which reads once (bounded), dispatches the frames, and returns whether any frame arrived.
- `Session::flowFields(): array{nextIncomingId: int, incomingWindow: int, nextOutgoingId: int, outgoingWindow: int}`, for link FLOWs.

- [ ] Test `test_begin_reply_initialises_next_incoming_id` asserts that after a BEGIN reply with next-outgoing-id 7, the first link FLOW sent carries next-incoming-id 7.
- [ ] Test `test_session_flow_sent_when_half_the_incoming_window_is_used` uses incomingWindow 4: after 2 incoming TRANSFER frames, a FLOW with no handle is sent with next-incoming-id=2 and incoming-window=4.
- [ ] Test `test_outgoing_transfer_blocks_when_remote_window_exhausted` uses a BEGIN reply incoming-window=1: the first `awaitOutgoingWindow` passes and the second times out. Once a FLOW{next-incoming-id=1, incoming-window=5} arrives, it passes again.
- [ ] Implement it. Remote window = `flow.next-incoming-id + flow.incoming-window - nextOutgoingId`. When next-incoming-id is absent, use `flow.incoming-window` alone. Delivery ids move to their own counter (`nextDeliveryId()` keeps its name).
- [ ] Run the unit suite, PHPStan and Pint, then commit.

### Task 2: Link registry and frame routing

**Files:** Modify `Session.php`, `SenderLink.php`, `ReceiverLink.php`. Test: `tests/Unit/Connection/FrameRoutingTest.php`.

**Interfaces — Produces:**
- `Session::register(SenderLink|ReceiverLink $link): void`, called in `attach()` before sending. The broker's handle is learned from its ATTACH reply (field 1).
- `ReceiverLink::takeTransfer(): ?string`, which returns the next routed TRANSFER frame for this link.
- `SenderLink::takeDisposition(int $deliveryId): mixed`, which returns the decoded delivery state, or `false` if no disposition has arrived yet. DISPOSITION frames with role=receiver are routed by delivery-id range `[first, last ?? first]` to the sender that owns the id. `Session::trackDelivery(int $deliveryId, SenderLink $link)` and `untrackDelivery` record ownership.
- Frames for unknown handles are dropped. Session-level frames are consumed by Task 1. `nextFrame()` returns only unrouted frames, for backward compatibility.

- [ ] Test `test_transfer_for_consumer_is_kept_while_publisher_awaits_disposition`: a sender and a receiver share the session, and a TRANSFER for the receiver arrives before the sender's DISPOSITION. The publisher gets its outcome, then the receiver's `takeTransfer()` still returns that TRANSFER.
- [ ] Test `test_frames_routed_by_remote_handle`: our handle is 0 and the broker's ATTACH reply says handle 5. TRANSFER handle 5 reaches the link.
- [ ] Test `test_disposition_range_settles_every_delivery_in_range`: DISPOSITION first=0 last=2 makes `takeDisposition()` non-false for ids 0, 1 and 2.
- [ ] Implement it, then switch `Publisher::awaitOutcome`, `Consumer::receive` and `Management::awaitResponse` to the link inboxes plus `pump()`. All existing tests must pass, adding sender FLOW credit frames to the test fixtures (Task 3) where needed.
- [ ] Run the suite and commit.

### Task 3: Sender link credit and transfer accounting

**Files:** Modify `SenderLink.php`. Test: `tests/Unit/Connection/SenderCreditTest.php`. Add fixture helper `tests/Mocks/Frames.php` (`Frames::senderAttachReply()`, `Frames::credit(int $handle, int $credit, int $deliveryCount = 0)`).

**Interfaces — Produces:** `SenderLink::onFlow(?int $deliveryCount, int $linkCredit): void` (called by Session). `SenderLink::credit(): int`. `transfer(string $payload, float $timeout): int` waits for credit and window.

- [ ] Test `test_transfer_waits_for_credit_then_times_out`: with credit 1, the first transfer succeeds and the second throws `MessageTimeoutException`.
- [ ] Test `test_flow_credit_is_relative_to_delivery_count`: after 3 transfers with credit 3, `FLOW{delivery-count=1, link-credit=5}` makes the credit 1+5-3 = 3.
- [ ] Test `test_large_message_consumes_one_credit_and_n_window_units`: a 3-frame payload uses 1 credit and 3 transfer ids.
- [ ] Implement it, then update the existing Publisher/Management fixtures to queue `Frames::credit()` after each sender attach reply.
- [ ] Run the suite and commit.

### Task 4: Handle reuse and detach completion

**Files:** Modify `Session.php`, links. Test: `tests/Unit/Connection/HandleReuseTest.php`.

**Interfaces — Produces:** `allocateHandle()` returns the lowest free handle not above `min(255, broker handle-max)` and throws `AmqpException` subclass `LinkLimitException` when exhausted. A handle is freed when the broker's DETACH for it arrives after ours.

- [ ] Test `test_handle_reused_after_detach_completes`: attach → detach → broker DETACH; the next link gets handle 0 again.
- [ ] Test `test_handle_not_reused_before_broker_detach`.
- [ ] Test `test_exhausted_handles_throw_link_limit_exception` uses broker handle-max 1.
- [ ] Implement it, run the suite, and commit.

### Task 5: Client-level publisher reuse

**Files:** Modify `Client.php` and `PublisherBuilder.php`. Test: `tests/Unit/Messaging/PublisherReuseTest.php`.

**Interfaces — Produces:** `Client::sharedPublisher(string $key, Closure $factory): Publisher`, cached per connection and cleared on close/reconnect. `PublisherBuilder::publisher()` uses the key `address|preSettled|capabilities|toAddress`. `PublisherBuilder::close()` closes it and evicts it.

- [ ] Test `test_publish_builders_share_one_link_per_address`: two `$client->publish('/queues/q')` builders send. Exactly one ATTACH is sent.
- [ ] Test `test_different_settle_modes_use_different_links`.
- [ ] Implement it, run the suite, and commit.

### Task 6: Live verification and docs

- [ ] Rerun the probes (`many` with 3000 messages, `fireforget` with 5000, `handles` with 400 publishes, plus a publisher and consumer sharing a client) against RabbitMQ on PHP 8.6. All of them must deliver every message.
- [ ] Run `phpunit --testsuite Unit,Integration` on 8.6 and Unit on 8.2. Add an integration test that consumes 3000 messages and one that fires and forgets 1000 messages, to `PublishConsumeIntegrationTest`.
- [ ] Update the CHANGELOG, update AGENTS.md lesson 3 (DETACH handling) and add a flow-control lesson, update the project memory, and commit.
