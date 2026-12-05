<?php

declare(strict_types=1);

namespace AMQP10\Messaging;

use AMQP10\Protocol\Descriptor;
use AMQP10\Protocol\TypeEncoder;
use InvalidArgumentException;
use Stringable;

/**
 * Encodes a Message to AMQP 1.0 wire format (concatenated message sections).
 *
 * Message sections (spec §3.2):
 *   header              (descriptor 0x70)
 *   message-annotations (descriptor 0x72)
 *   properties          (descriptor 0x73)
 *   application-props   (descriptor 0x74)
 *   data                (descriptor 0x75) — body as binary
 */
class MessageEncoder
{
    /**
     * @param  string|null  $toAddress  Injected into the 'to' properties field when not already set on the
     *                                   message. Required by IBM MQ when sending to a queue.
     */
    public static function encode(Message $message, ?string $toAddress = null): string
    {
        $sections = '';

        // Header section (if durable, TTL, or priority differs from wire defaults)
        if ($message->durable() || $message->ttl() > 0 || $message->priority() !== 4) {
            $sections .= self::section(Descriptor::MSG_HEADER, [
                TypeEncoder::encodeBool($message->durable()),  // durable
                TypeEncoder::encodeUbyte($message->priority()), // priority
                $message->ttl() > 0
                    ? TypeEncoder::encodeUint($message->ttl())
                    : TypeEncoder::encodeNull(),             // ttl
            ]);
        }

        // Message annotations section
        $annotations = $message->annotations();
        if (! empty($annotations)) {
            $pairs = [];
            foreach ($annotations as $key => $value) {
                $encodedKey = TypeEncoder::encodeSymbol((string) $key);
                $pairs[$encodedKey] = self::encodeSimpleValue($value, "annotation '$key'");
            }
            $sections .= self::sectionMap(Descriptor::MSG_ANNOTATIONS, $pairs);
        }

        // Properties section (spec §3.2.4)
        $props = $message->properties();
        // Use explicit 'to' from message, or fall back to injected toAddress.
        $to = $props['to'] ?? $toAddress;
        if (! empty($props) || $message->subject() !== null || $to !== null) {
            $sections .= self::section(Descriptor::MSG_PROPERTIES, [
                isset($props['message-id'])
                    ? TypeEncoder::encodeString($props['message-id'])
                    : TypeEncoder::encodeNull(),
                isset($props['user-id'])
                    ? TypeEncoder::encodeBinary($props['user-id'])
                    : TypeEncoder::encodeNull(),
                $to !== null
                    ? TypeEncoder::encodeString($to)
                    : TypeEncoder::encodeNull(),
                ($message->subject() ?? $props['subject'] ?? null) !== null
                    ? TypeEncoder::encodeString($message->subject() ?? $props['subject'])
                    : TypeEncoder::encodeNull(),
                isset($props['reply-to'])
                    ? TypeEncoder::encodeString($props['reply-to'])
                    : TypeEncoder::encodeNull(),
                isset($props['correlation-id'])
                    ? TypeEncoder::encodeString($props['correlation-id'])
                    : TypeEncoder::encodeNull(),
                isset($props['content-type'])
                    ? TypeEncoder::encodeSymbol($props['content-type'])
                    : TypeEncoder::encodeNull(),
                isset($props['content-encoding'])
                    ? TypeEncoder::encodeSymbol($props['content-encoding'])
                    : TypeEncoder::encodeNull(),
            ]);
        }

        // Application properties section
        $appProps = $message->applicationProperties();
        if (! empty($appProps)) {
            $pairs = [];
            foreach ($appProps as $key => $value) {
                $pairs[TypeEncoder::encodeString((string) $key)] = self::encodeSimpleValue($value, "application property '$key'");
            }
            $sections .= self::sectionMap(Descriptor::MSG_APPLICATION_PROPS, $pairs);
        }

        // Data section (body as binary)
        $sections .= TypeEncoder::encodeDescribed(
            TypeEncoder::encodeUlong(Descriptor::MSG_DATA),
            TypeEncoder::encodeBinary($message->body()),
        );

        return $sections;
    }

    /**
     * Encode a scalar keeping its type, as application-properties and annotations require
     * (spec §3.2.5: simple types only). Integers are signed longs, floats are doubles.
     */
    private static function encodeSimpleValue(mixed $value, string $what): string
    {
        return match (true) {
            $value === null => TypeEncoder::encodeNull(),
            is_bool($value) => TypeEncoder::encodeBool($value),
            is_int($value) => TypeEncoder::encodeLong($value),
            is_float($value) => TypeEncoder::encodeDouble($value),
            is_string($value) => TypeEncoder::encodeString($value),
            $value instanceof Stringable => TypeEncoder::encodeString((string) $value),
            default => throw new InvalidArgumentException(
                "Unsupported value type for $what: " . get_debug_type($value) . ' (expected scalar or null)'
            ),
        };
    }

    /**
     * @param  array<int, string>  $fields
     */
    private static function section(int $descriptor, array $fields): string
    {
        return TypeEncoder::encodeDescribed(
            TypeEncoder::encodeUlong($descriptor),
            TypeEncoder::encodeList($fields),
        );
    }

    /**
     * @param  array<string, string>  $pairs
     */
    private static function sectionMap(int $descriptor, array $pairs): string
    {
        return TypeEncoder::encodeDescribed(
            TypeEncoder::encodeUlong($descriptor),
            TypeEncoder::encodeMap($pairs),
        );
    }
}
