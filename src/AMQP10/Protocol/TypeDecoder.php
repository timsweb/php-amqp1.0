<?php

declare(strict_types=1);

namespace AMQP10\Protocol;

use AMQP10\Exception\FrameException;

class TypeDecoder
{
    private const MAX_VAR_SIZE = 1_048_576; // 1 MB

    private int $offset = 0;

    public function __construct(private readonly string $buffer) {}

    public function decode(): mixed
    {
        $code = $this->readByte();

        return match ($code) {
            TypeCode::NULL => null,
            TypeCode::BOOL_TRUE => true,
            TypeCode::BOOL_FALSE => false,
            TypeCode::BOOL => $this->readByte() !== 0,

            TypeCode::UINT_ZERO => 0,
            TypeCode::UINT_SMALL => $this->readByte(),
            TypeCode::UINT => $this->readUint32(),

            TypeCode::ULONG_ZERO => 0,
            TypeCode::ULONG_SMALL => $this->readByte(),
            TypeCode::ULONG => $this->readUint64(),

            TypeCode::UBYTE => $this->readByte(),
            TypeCode::USHORT => $this->readUint16(),

            TypeCode::BYTE => $this->readInt8(),
            TypeCode::SHORT => $this->readInt16(),
            TypeCode::INT_SMALL => $this->readInt8(),
            TypeCode::INT => $this->readInt32(),
            TypeCode::LONG_SMALL => $this->readInt8(),
            TypeCode::LONG => $this->readInt64(),

            TypeCode::FLOAT => $this->readFloat(),
            TypeCode::DOUBLE => $this->readDouble(),

            TypeCode::TIMESTAMP => $this->readInt64(),

            TypeCode::STR8, TypeCode::SYM8, TypeCode::VBIN8 => $this->readVar8(),
            TypeCode::STR32, TypeCode::SYM32, TypeCode::VBIN32 => $this->readVar32(),

            TypeCode::LIST0 => [],
            TypeCode::LIST8 => $this->decodeList8(),
            TypeCode::LIST32 => $this->decodeList32(),

            TypeCode::MAP8 => $this->decodeMap8(),
            TypeCode::MAP32 => $this->decodeMap32(),

            TypeCode::ARRAY8 => $this->decodeArray8(),
            TypeCode::ARRAY32 => $this->decodeArray32(),

            TypeCode::DESCRIBED => $this->decodeDescribed(),

            default => throw new FrameException(
                sprintf('Unknown AMQP type code: 0x%02x at offset %d', $code, $this->offset - 1)
            ),
        };
    }

    public function remaining(): int
    {
        return strlen($this->buffer) - $this->offset;
    }

    public function offset(): int
    {
        return $this->offset;
    }

    /** @return array<int, mixed> */
    private function decodeList8(): array
    {
        $size = $this->readByte();
        $count = $this->readByte();

        return $this->decodeItems($count);
    }

    /** @return array<int, mixed> */
    private function decodeList32(): array
    {
        $size = $this->readUint32();
        $count = $this->readUint32();

        return $this->decodeItems($count);
    }

    /** @return array<int, mixed> */
    private function decodeItems(int $count): array
    {
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $items[] = $this->decode();
        }

        return $items;
    }

    /** @return array<mixed, mixed> */
    private function decodeMap8(): array
    {
        $size = $this->readByte();
        $count = $this->readByte();

        return $this->decodeMapItems($count);
    }

    /** @return array<mixed, mixed> */
    private function decodeMap32(): array
    {
        $size = $this->readUint32();
        $count = $this->readUint32();

        return $this->decodeMapItems($count);
    }

    /** @return array<mixed, mixed> */
    private function decodeMapItems(int $count): array
    {
        if ($count % 2 !== 0) {
            throw new FrameException("Map item count must be even, got {$count}");
        }
        $map = [];
        for ($i = 0; $i < $count; $i += 2) {
            $key = self::mapKey($this->decode());
            $value = $this->decode();
            $map[$key] = $value;
        }

        return $map;
    }

    /** @return array<int, mixed> */
    private function decodeArray8(): array
    {
        $size = $this->readByte();
        $count = $this->readByte();
        $constructor = $this->readByte();

        return $this->decodeArrayElements($count, $constructor);
    }

    /** @return array<int, mixed> */
    private function decodeArray32(): array
    {
        $size = $this->readUint32();
        $count = $this->readUint32();
        $constructor = $this->readByte();

        return $this->decodeArrayElements($count, $constructor);
    }

    /** @return array<int, mixed> */
    private function decodeArrayElements(int $count, int $constructor): array
    {
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $elementDecoder = new self(pack('C', $constructor) . substr($this->buffer, $this->offset));
            $item = $elementDecoder->decode();
            $this->offset += $elementDecoder->offset() - 1; // -1: sub-decoder buffer starts with prepended constructor byte
            $items[] = $item;
        }

        return $items;
    }

    /** @return array<string, mixed> */
    private function decodeDescribed(): array
    {
        $descriptor = $this->decode();
        $value = $this->decode();

        return ['descriptor' => $descriptor, 'value' => $value];
    }

    /**
     * Normalise a decoded AMQP map key into something PHP accepts as an array key.
     * Real-world keys are symbols/strings/integers; null maps to '' (PHP 8.5+ deprecates null offsets).
     */
    private static function mapKey(mixed $key): int|string
    {
        return match (true) {
            is_int($key), is_string($key) => $key,
            $key === null => '',
            is_bool($key) => (int) $key,
            is_float($key) => (string) $key,
            default => throw new FrameException('Unsupported AMQP map key type: ' . get_debug_type($key)),
        };
    }

    /** Read exactly $length bytes, or throw if the buffer is too short. */
    private function readBytes(int $length): string
    {
        if ($length > $this->remaining()) {
            throw new FrameException("Buffer too short: need {$length} bytes, have {$this->remaining()}");
        }
        $bytes = substr($this->buffer, $this->offset, $length);
        $this->offset += $length;

        return $bytes;
    }

    /** @return array<int|string, mixed> */
    private function unpackBytes(string $format, int $length): array
    {
        $unpacked = unpack($format, $this->readBytes($length));
        assert(is_array($unpacked));

        return $unpacked;
    }

    private function readByte(): int
    {
        if ($this->offset >= strlen($this->buffer)) {
            throw new FrameException('Unexpected end of buffer');
        }

        return ord($this->buffer[$this->offset++]);
    }

    private function readInt8(): int
    {
        $v = $this->readByte();

        return $v >= 0x80 ? $v - 0x100 : $v;
    }

    private function readUint16(): int
    {
        return $this->unpackBytes('n', 2)[1];
    }

    private function readInt16(): int
    {
        $v = $this->readUint16();

        return $v >= 0x8000 ? $v - 0x10000 : $v;
    }

    private function readUint32(): int
    {
        return $this->unpackBytes('N', 4)[1];
    }

    private function readInt32(): int
    {
        $v = $this->readUint32();

        return $v >= 0x80000000 ? $v - 0x100000000 : $v;
    }

    private function readUint64(): int
    {
        if ($this->remaining() < 8) {
            throw new FrameException("Buffer too short: need 8 bytes, have {$this->remaining()}");
        }
        $high = $this->readUint32();
        $low = $this->readUint32();

        return ($high << 32) | $low;
    }

    private function readInt64(): int
    {
        return $this->readUint64();
    }

    private function readFloat(): float
    {
        return $this->unpackBytes('G', 4)[1];
    }

    private function readDouble(): float
    {
        return $this->unpackBytes('E', 8)[1];
    }

    private function readVar8(): string
    {
        $len = $this->readByte();
        if ($len > $this->remaining()) {
            throw new FrameException("Buffer too short: need {$len} bytes, have {$this->remaining()}");
        }
        $value = substr($this->buffer, $this->offset, $len);
        $this->offset += $len;

        return $value;
    }

    private function readVar32(): string
    {
        $len = $this->readUint32();
        if ($len > self::MAX_VAR_SIZE) {
            throw new FrameException("Variable-length field size {$len} exceeds maximum (" . self::MAX_VAR_SIZE . ' bytes)');
        }
        if ($len > $this->remaining()) {
            throw new FrameException("Buffer too short: need {$len} bytes, have {$this->remaining()}");
        }
        $value = substr($this->buffer, $this->offset, $len);
        $this->offset += $len;

        return $value;
    }
}
