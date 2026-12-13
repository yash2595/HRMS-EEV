<?php

namespace App\Services\Realtime;

use RuntimeException;

/**
 * Streaming parser for client-to-server frames.
 *
 * Feed TCP chunks; complete frames come back as
 * `['opcode' => int, 'payload' => string]`. Text frames fragmented across
 * continuation frames are reassembled before delivery. Control frames must
 * not be fragmented and are limited to 125 bytes (RFC 6455 §5.5) — a
 * violation throws a RuntimeException and the server closes the socket.
 * Client frames MUST be masked (§5.1); an unmasked frame is a protocol
 * error.
 */
final class WebSocketFrameParser
{
    private string $buffer = '';

    private string $fragmentBuffer = '';

    private ?int $fragmentOpcode = null;

    /** @return list<array{opcode: int, payload: string}> */
    public function feed(string $chunk): array
    {
        $this->buffer .= $chunk;
        $frames = [];

        while (true) {
            $frame = $this->tryParseOne();
            if ($frame === null) {
                break;
            }
            if ($frame['opcode'] === WebSocketFrame::OPCODE_CONTINUATION) {
                if ($this->fragmentOpcode === null) {
                    throw new RuntimeException('Unexpected continuation frame.');
                }
                $this->fragmentBuffer .= $frame['payload'];
                if ($frame['fin']) {
                    $frames[] = ['opcode' => $this->fragmentOpcode, 'payload' => $this->fragmentBuffer];
                    $this->fragmentBuffer = '';
                    $this->fragmentOpcode = null;
                }

                continue;
            }
            if (! $frame['fin'] && in_array($frame['opcode'], [WebSocketFrame::OPCODE_TEXT, WebSocketFrame::OPCODE_BINARY], true)) {
                $this->fragmentOpcode = $frame['opcode'];
                $this->fragmentBuffer = $frame['payload'];

                continue;
            }
            $frames[] = ['opcode' => $frame['opcode'], 'payload' => $frame['payload']];
        }

        return $frames;
    }

    /** @return array{opcode: int, payload: string, fin: bool}|null */
    private function tryParseOne(): ?array
    {
        if (strlen($this->buffer) < 2) {
            return null;
        }
        $first = ord($this->buffer[0]);
        $second = ord($this->buffer[1]);
        $fin = ($first & 0x80) !== 0;
        $rsv = $first & 0x70;
        $opcode = $first & 0x0F;
        $masked = ($second & 0x80) !== 0;
        $length = $second & 0x7F;

        if ($rsv !== 0) {
            throw new RuntimeException('RSV bits set without a negotiated extension.');
        }
        if (! $masked) {
            throw new RuntimeException('Client frame is not masked.');
        }
        $offset = 2;
        if ($length === 126) {
            if (strlen($this->buffer) < 4) {
                return null;
            }
            $length = unpack('n', substr($this->buffer, 2, 2))[1];
            $offset = 4;
        } elseif ($length === 127) {
            if (strlen($this->buffer) < 10) {
                return null;
            }
            $length = unpack('J', substr($this->buffer, 2, 8))[1];
            $offset = 10;
        }
        if ($opcode >= 0x8) {
            if ($length > 125) {
                throw new RuntimeException('Control frame payload exceeds 125 bytes.');
            }
            if (! $fin) {
                throw new RuntimeException('Fragmented control frame.');
            }
        }
        if (strlen($this->buffer) < $offset + 4 + $length) {
            return null;
        }
        $mask = substr($this->buffer, $offset, 4);
        $payload = substr($this->buffer, $offset + 4, $length);
        $this->buffer = substr($this->buffer, $offset + 4 + $length);
        $unmasked = '';
        for ($i = 0; $i < $length; $i++) {
            $unmasked .= $payload[$i] ^ $mask[$i % 4];
        }

        return ['opcode' => $opcode, 'payload' => $unmasked, 'fin' => $fin];
    }
}
