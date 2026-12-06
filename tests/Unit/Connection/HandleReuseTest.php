<?php

declare(strict_types=1);

namespace AMQP10\Tests\Connection;

use AMQP10\Connection\SenderLink;
use AMQP10\Connection\Session;
use AMQP10\Exception\LinkLimitException;
use AMQP10\Protocol\Descriptor;
use AMQP10\Protocol\PerformativeEncoder;
use AMQP10\Tests\Mocks\Frames;
use AMQP10\Tests\Mocks\SentFrames;
use AMQP10\Tests\Mocks\TransportMock;
use PHPUnit\Framework\TestCase;

class HandleReuseTest extends TestCase
{
    /** @return array{TransportMock, Session} */
    private function session(int $handleMax = 255): array
    {
        $mock = new TransportMock();
        $mock->connect('amqp://test');
        $mock->queueIncoming(Frames::beginReply(handleMax: $handleMax));
        $session = new Session($mock, channel: 0, timeout: 0.2);
        $session->begin();

        return [$mock, $session];
    }

    private function attachSender(TransportMock $mock, Session $session, int $expectedHandle): SenderLink
    {
        $mock->queueIncoming(Frames::senderAttachReply(handle: $expectedHandle));
        $link = new SenderLink($session, name: "s$expectedHandle", target: '/queues/q');
        $link->attach();

        return $link;
    }

    public function test_handle_reused_after_detach_completes(): void
    {
        [$mock, $session] = $this->session();
        $first = $this->attachSender($mock, $session, 0);
        $first->detach();
        $mock->queueIncoming(PerformativeEncoder::detach(0, 0)); // broker confirms
        $session->pump(0.05);

        $second = new SenderLink($session, name: 'again', target: '/queues/q');

        $this->assertSame(0, $second->handle());
    }

    public function test_handle_not_reused_before_broker_detach(): void
    {
        [$mock, $session] = $this->session();
        $first = $this->attachSender($mock, $session, 0);
        $first->detach(); // broker has not answered yet

        $second = new SenderLink($session, name: 'again', target: '/queues/q');

        $this->assertSame(1, $second->handle());
    }

    public function test_broker_initiated_detach_is_answered_and_frees_the_handle(): void
    {
        [$mock, $session] = $this->session();
        $this->attachSender($mock, $session, 0);
        $mock->clearSent();
        $mock->queueIncoming(PerformativeEncoder::detach(0, 0, true, 'amqp:resource-deleted', 'queue deleted'));
        $session->pump(0.05);

        $detaches = SentFrames::performatives($mock, Descriptor::DETACH);
        $this->assertCount(1, $detaches, 'spec §2.6.5: we must answer the broker\'s DETACH');
        $this->assertSame(0, (new SenderLink($session, name: 'again', target: '/queues/q'))->handle());
    }

    public function test_exhausted_handles_throw_link_limit_exception(): void
    {
        [$mock, $session] = $this->session(handleMax: 1);
        $session->allocateHandle(); // 0
        $session->allocateHandle(); // 1 (handle-max is inclusive)

        $this->expectException(LinkLimitException::class);
        $session->allocateHandle();
    }
}
