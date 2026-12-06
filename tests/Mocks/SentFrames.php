<?php

declare(strict_types=1);

namespace AMQP10\Tests\Mocks;

use AMQP10\Protocol\FrameParser;
use AMQP10\Protocol\TypeDecoder;

/** Decodes the frames a TransportMock has sent. */
final class SentFrames
{
    /** @return array<int, array{descriptor: int, value: array<int, mixed>}> */
    public static function performatives(TransportMock $mock, ?int $descriptor = null): array
    {
        $parser = new FrameParser();
        $parser->feed($mock->sent());
        $out = [];
        foreach ($parser->readyFrames() as $frame) {
            $body = FrameParser::extractBody($frame);
            if ($body === '') {
                continue;
            }
            $perf = (new TypeDecoder($body))->decode();
            if (is_array($perf) && ($descriptor === null || $perf['descriptor'] === $descriptor)) {
                $out[] = $perf;
            }
        }

        return $out;
    }
}
