<?php

namespace App\Services\Employees\OrientationVoiceProviders;

use App\Services\Employees\OrientationVoiceProvider;
use RuntimeException;

/**
 * Voice provider used when no AI voice is configured (or provider `manual`):
 * generation is impossible, so the orientation page shows the name card only
 * (audio_missing) instead of falling back to generic TTS.
 */
class NullVoiceProvider implements OrientationVoiceProvider
{
    public function generateSpeech(string $text, array $config): string
    {
        throw new RuntimeException('No orientation voice provider is configured. Ask an Admin to configure the AI voice used for the orientation video.');
    }
}
