<?php

declare(strict_types=1);

namespace AMQP10\Messaging;

use AMQP10\Protocol\Descriptor;
use AMQP10\Protocol\TypeDecoder;

/**
 * Decodes AMQP 1.0 wire-format message sections into a Message object.
 */
class MessageDecoder
{
    public static function decode(string $payload): Message
    {
        $decoder = new TypeDecoder($payload);
        $body = '';
        $props = [];
        $appProps = [];
        $annotations = [];
        // Spec §3.2.1 defaults, used when the message has no header section.
        $durable = false;
        $priority = 4;
        $ttl = 0;

        while ($decoder->remaining() > 0) {
            $section = $decoder->decode(); // each section is a described type
            if (! is_array($section) || ! isset($section['descriptor'])) {
                continue;
            }
            $value = $section['value'] ?? null;

            switch ($section['descriptor']) {
                case Descriptor::MSG_HEADER:
                    $fields = is_array($value) ? $value : [];
                    $durable = ($fields[0] ?? false) === true;
                    $priority = is_int($fields[1] ?? null) ? $fields[1] : 4;
                    $ttl = is_int($fields[2] ?? null) ? $fields[2] : 0;
                    break;
                case Descriptor::MSG_DATA:
                    $body .= is_string($value) ? $value : ''; // a body may span several data sections
                    break;
                case Descriptor::MSG_AMQP_VALUE:
                    // Other clients often send string bodies as amqp-value; expose scalars as a string.
                    if (is_string($value) || is_int($value) || is_float($value)) {
                        $body = (string) $value;
                    }
                    break;
                case Descriptor::MSG_ANNOTATIONS:
                    $annotations = is_array($value) ? $value : [];
                    break;
                case Descriptor::MSG_PROPERTIES:
                    $props = self::extractProperties(is_array($value) ? $value : []);
                    break;
                case Descriptor::MSG_APPLICATION_PROPS:
                    $appProps = is_array($value) ? $value : [];
                    break;
            }
        }

        $subject = $props['subject'] ?? null;

        return new Message(
            $body,
            properties: $props,
            applicationProperties: $appProps,
            annotations: $annotations,
            ttl: $ttl,
            priority: $priority,
            durable: $durable,
            subject: is_string($subject) ? $subject : null,
        );
    }

    /**
     * @param  array<int, mixed>  $fields
     * @return array<string, mixed>
     */
    private static function extractProperties(array $fields): array
    {
        $map = [];
        // Properties list fields (spec §3.2.4):
        $names = [
            0 => 'message-id',
            1 => 'user-id',
            2 => 'to',
            3 => 'subject',
            4 => 'reply-to',
            5 => 'correlation-id',
            6 => 'content-type',
            7 => 'content-encoding',
            8 => 'absolute-expiry-time',
            9 => 'creation-time',
            10 => 'group-id',
            11 => 'group-sequence',
            12 => 'reply-to-group-id',
        ];
        foreach ($names as $index => $name) {
            if (isset($fields[$index])) {
                $map[$name] = $fields[$index];
            }
        }

        return $map;
    }
}
