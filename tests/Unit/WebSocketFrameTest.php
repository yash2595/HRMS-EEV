<?php

namespace Tests\Unit;

use App\Services\Realtime\WebSocketFrame;
use App\Services\Realtime\WebSocketFrameParser;
use RuntimeException;
use Tests\TestCase;

/**
 * RFC 6455 framing for the WebSocket push channel (Group 6).
 * Covers the handshake accept key (RFC 6455 §1.3 example), server frame
 * encoding (unmasked, 7/16/64-bit lengths), and the streaming client-frame
 * parser (masked frames, split TCP chunks, fragmented text, control frames,
 * unmasked-frame rejection).
 */
final class WebSocketFrameTest extends TestCase
{
    public function test_accept_key_matches_rfc6455_example(): void
    {
        self::assertSame('s3pPLMBiTxaQ9kYGzzhZRbK+xOo=', WebSocketFrame::acceptKey('dGhlIHNhbXBsZSBub25jZQ=='));
    }

    public function test_encode_text_small_payload_is_unmasked_with_7bit_length(): void
    {
        $frame = WebSocketFrame::encodeText('Hello');
        self::assertSame("\x81\x05Hello", $frame);
    }

    public function test_encode_text_uses_extended_lengths(): void
    {
        $medium = str_repeat('a', 200);
        $frame = WebSocketFrame::encodeText($medium);
        self::assertSame("\x81\x7e", substr($frame, 0, 2));
        self::assertSame(200, unpack('n', substr($frame, 2, 2))[1]);
        self::assertSame($medium, substr($frame, 4));

        $large = str_repeat('b', 70000);
        $frame = WebSocketFrame::encodeText($large);
        self::assertSame("\x81\x7f", substr($frame, 0, 2));
        self::assertSame(70000, unpack('J', substr($frame, 2, 8))[1]);
        self::assertSame($large, substr($frame, 10));
    }

    public function test_encode_close_carries_status_code(): void
    {
        $frame = WebSocketFrame::encodeClose(1000, 'done');
        self::assertSame("\x88", substr($frame, 0, 1));
        // Payload is the 2-byte code + 'done' = 6 bytes.
        self::assertSame("\x06", substr($frame, 1, 1));
        self::assertSame(1000, unpack('n', substr($frame, 2, 2))[1]);
        self::assertSame('done', substr($frame, 4));
    }

    public function test_parser_decodes_masked_client_frame_split_across_chunks(): void
    {
        $parser = new WebSocketFrameParser();
        $raw = self::maskedClientFrame('Hello', WebSocketFrame::OPCODE_TEXT);
        // Split mid-payload: nothing complete until the second chunk.
        self::assertSame([], $parser->feed(substr($raw, 0, 5)));
        $frames = $parser->feed(substr($raw, 5));
        self::assertCount(1, $frames);
        self::assertSame(WebSocketFrame::OPCODE_TEXT, $frames[0]['opcode']);
        self::assertSame('Hello', $frames[0]['payload']);
    }

    public function test_parser_reassembles_fragmented_text_frames(): void
    {
        $parser = new WebSocketFrameParser();
        $first = self::maskedClientFrame('Hel', WebSocketFrame::OPCODE_TEXT, false);
        $second = self::maskedClientFrame('lo', WebSocketFrame::OPCODE_CONTINUATION, true);
        self::assertSame([], $parser->feed($first));
        $frames = $parser->feed($second);
        self::assertCount(1, $frames);
        self::assertSame(WebSocketFrame::OPCODE_TEXT, $frames[0]['opcode']);
        self::assertSame('Hello', $frames[0]['payload']);
    }

    public function test_parser_passes_through_ping_frames(): void
    {
        $parser = new WebSocketFrameParser();
        $frames = $parser->feed(self::maskedClientFrame('ping?', WebSocketFrame::OPCODE_PING));
        self::assertCount(1, $frames);
        self::assertSame(WebSocketFrame::OPCODE_PING, $frames[0]['opcode']);
        self::assertSame('ping?', $frames[0]['payload']);
    }

    public function test_parser_rejects_unmasked_client_frames(): void
    {
        $this->expectException(RuntimeException::class);
        $parser = new WebSocketFrameParser();
        $parser->feed(WebSocketFrame::encodeText('Hello'));
    }

    public function test_parser_rejects_fragmented_control_frames(): void
    {
        $this->expectException(RuntimeException::class);
        $parser = new WebSocketFrameParser();
        $parser->feed(self::maskedClientFrame('x', WebSocketFrame::OPCODE_PING, false));
    }

    /** Build a client-to-server frame: masked, optionally non-final. */
    private static function maskedClientFrame(string $payload, int $opcode, bool $fin = true): string
    {
        $mask = "\x01\x02\x03\x04";
        $masked = '';
        for ($i = 0, $length = strlen($payload); $i < $length; $i++) {
            $masked .= $payload[$i] ^ $mask[$i % 4];
        }
        $header = chr(($fin ? 0x80 : 0x00) | $opcode) . chr(0x80 | strlen($payload));

        return $header . $mask . $masked;
    }
}
