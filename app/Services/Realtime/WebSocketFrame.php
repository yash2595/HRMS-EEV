<?php

namespace App\Services\Realtime;

/**
 * Minimal RFC 6455 framing for the real-time push server (Group 6).
 *
 * Dependency-free by design: no composer binary exists in this VM and the
 * worktree shares the main tree's vendor/ with an identical composer.lock,
 * so adding Ratchet/Reverb cannot install cleanly here. The server side of
 * the protocol is small — handshake accept key, unmasked server frames,
 * masked client frames, ping/pong/close — and this class keeps it in one
 * unit-testable place. Production follow-up: replace the transport with
 * Laravel Reverb; the hub payloads and the frontend hook stay the same.
 */
final class WebSocketFrame
{
    public const GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    public const OPCODE_CONTINUATION = 0x0;

    public const OPCODE_TEXT = 0x1;

    public const OPCODE_BINARY = 0x2;

    public const OPCODE_CLOSE = 0x8;

    public const OPCODE_PING = 0x9;

    public const OPCODE_PONG = 0xA;

    public static function acceptKey(string $key): string
    {
        return base64_encode(sha1(trim($key) . self::GUID, true));
    }

    public static function encodeText(string $payload): string
    {
        return self::encode($payload, self::OPCODE_TEXT);
    }

    public static function encodePing(string $payload = ''): string
    {
        return self::encode($payload, self::OPCODE_PING);
    }

    public static function encodePong(string $payload): string
    {
        return self::encode($payload, self::OPCODE_PONG);
    }

    public static function encodeClose(int $code = 1000, string $reason = ''): string
    {
        $payload = $code > 0 ? pack('n', $code) . $reason : $reason;

        return self::encode($payload, self::OPCODE_CLOSE);
    }

    /** Server-to-client frames are never masked (RFC 6455 §5.1). */
    public static function encode(string $payload, int $opcode): string
    {
        $length = strlen($payload);
        $header = chr(0x80 | ($opcode & 0x0F));
        if ($length < 126) {
            $header .= chr($length);
        } elseif ($length <= 0xFFFF) {
            $header .= chr(126) . pack('n', $length);
        } else {
            $header .= chr(127) . pack('J', $length);
        }

        return $header . $payload;
    }
}
