<?php

declare(strict_types=1);

namespace AMQP10\Tests\Messaging;

use AMQP10\Messaging\Message;
use AMQP10\Messaging\MessageDecoder;
use AMQP10\Messaging\MessageEncoder;
use AMQP10\Protocol\Descriptor;
use AMQP10\Protocol\TypeEncoder;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class MessageFidelityTest extends TestCase
{
    private function roundtrip(Message $message): Message
    {
        return MessageDecoder::decode(MessageEncoder::encode($message));
    }

    public function test_decoded_message_exposes_subject_via_subject_accessor(): void
    {
        $decoded = $this->roundtrip(Message::create('x')->withSubject('orders.created'));

        $this->assertSame('orders.created', $decoded->subject());
    }

    public function test_decoded_message_reflects_header_section(): void
    {
        $decoded = $this->roundtrip(
            Message::create('x')->withDurable(false)->withPriority(7)->withTtl(5000)
        );

        $this->assertFalse($decoded->durable());
        $this->assertSame(7, $decoded->priority());
        $this->assertSame(5000, $decoded->ttl());
    }

    public function test_message_without_header_decodes_to_spec_defaults(): void
    {
        // Spec §3.2.1: absent header means durable=false, priority=4, no ttl.
        $payload = TypeEncoder::encodeDescribed(
            TypeEncoder::encodeUlong(Descriptor::MSG_DATA),
            TypeEncoder::encodeBinary('x'),
        );

        $decoded = MessageDecoder::decode($payload);

        $this->assertFalse($decoded->durable());
        $this->assertSame(4, $decoded->priority());
        $this->assertSame(0, $decoded->ttl());
    }

    public function test_amqp_value_string_body_is_decoded(): void
    {
        // Java/.NET clients commonly send string bodies as an amqp-value section.
        $payload = TypeEncoder::encodeDescribed(
            TypeEncoder::encodeUlong(Descriptor::MSG_AMQP_VALUE),
            TypeEncoder::encodeString('hello from java'),
        );

        $this->assertSame('hello from java', MessageDecoder::decode($payload)->body());
    }

    public function test_multiple_data_sections_are_concatenated(): void
    {
        $data = fn(string $chunk) => TypeEncoder::encodeDescribed(
            TypeEncoder::encodeUlong(Descriptor::MSG_DATA),
            TypeEncoder::encodeBinary($chunk),
        );

        $this->assertSame('hello world', MessageDecoder::decode($data('hello ') . $data('world'))->body());
    }

    public function test_application_properties_keep_their_types(): void
    {
        $decoded = $this->roundtrip(Message::create('x')
            ->withApplicationProperty('count', 5)
            ->withApplicationProperty('negative', -3)
            ->withApplicationProperty('flag', false)
            ->withApplicationProperty('ratio', 1.5)
            ->withApplicationProperty('nothing', null)
            ->withApplicationProperty('region', 'EMEA'));

        $this->assertSame(5, $decoded->applicationProperty('count'));
        $this->assertSame(-3, $decoded->applicationProperty('negative'));
        $this->assertFalse($decoded->applicationProperty('flag'));
        $this->assertSame(1.5, $decoded->applicationProperty('ratio'));
        $this->assertArrayHasKey('nothing', $decoded->applicationProperties());
        $this->assertNull($decoded->applicationProperty('nothing'));
        $this->assertSame('EMEA', $decoded->applicationProperty('region'));
    }

    public function test_non_scalar_application_property_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MessageEncoder::encode(Message::create('x')->withApplicationProperty('list', [1, 2]));
    }

    public function test_negative_integer_annotation_is_encoded_as_signed_long(): void
    {
        $decoded = $this->roundtrip(Message::create('x')->withAnnotation('x-opt-offset', -1));

        $this->assertSame(-1, $decoded->annotation('x-opt-offset'));
    }
}
