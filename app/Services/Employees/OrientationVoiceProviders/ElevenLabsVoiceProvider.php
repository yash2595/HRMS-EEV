<?php

namespace App\Services\Employees\OrientationVoiceProviders;

use App\Services\Employees\OrientationVoiceProvider;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

/**
 * ElevenLabs text-to-speech provider for orientation greetings.
 *
 * POST https://api.elevenlabs.io/v1/text-to-speech/{voice_id} with the
 * configured voice ID + model; the response body is raw MP3 audio bytes.
 * The API key is passed only in the xi-api-key header and is never logged
 * or included in any exception message or response.
 */
class ElevenLabsVoiceProvider implements OrientationVoiceProvider
{
    public const ENDPOINT = 'https://api.elevenlabs.io/v1/text-to-speech/';

    public const DEFAULT_MODEL = 'eleven_multilingual_v2';

    public function generateSpeech(string $text, array $config): string
    {
        $voiceId = is_string($config['voice_id'] ?? null) ? trim((string) $config['voice_id']) : '';
        $apiKey = is_string($config['api_key'] ?? null) ? (string) $config['api_key'] : '';
        if ($voiceId === '') {
            throw new InvalidArgumentException('ElevenLabs voice_id is not configured.');
        }
        if ($apiKey === '') {
            throw new InvalidArgumentException('ElevenLabs API key is not configured.');
        }

        try {
            $response = Http::withHeaders([
                'xi-api-key' => $apiKey,
                'Accept' => 'audio/mpeg',
                'Content-Type' => 'application/json',
            ])
                ->connectTimeout(5)
                ->timeout(60)
                ->withOptions(['allow_redirects' => false, 'verify' => true])
                ->post(self::ENDPOINT.rawurlencode($voiceId), [
                    'text' => $text,
                    'model_id' => is_string($config['model'] ?? null) && trim((string) $config['model']) !== ''
                        ? trim((string) $config['model'])
                        : self::DEFAULT_MODEL,
                    'voice_settings' => [
                        'stability' => 0.5,
                        'similarity_boost' => 0.75,
                    ],
                ]);
        } catch (\Throwable $exception) {
            throw new RuntimeException('ElevenLabs text-to-speech request failed: '.$exception->getMessage());
        }

        if (! $response->successful()) {
            throw new RuntimeException('ElevenLabs text-to-speech request failed with HTTP '.$response->status().'.');
        }

        $audio = $response->body();
        if (! is_string($audio) || strlen($audio) < 16) {
            throw new RuntimeException('ElevenLabs returned an empty or invalid audio response.');
        }

        return $audio;
    }
}
