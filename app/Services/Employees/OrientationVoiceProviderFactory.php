<?php

namespace App\Services\Employees;

use App\Services\Employees\OrientationVoiceProviders\ElevenLabsVoiceProvider;
use App\Services\Employees\OrientationVoiceProviders\NullVoiceProvider;
use RuntimeException;

/**
 * Resolves the configured orientation voice provider from the stored voice
 * settings (system_settings `orientation.voice.*`, see
 * OnboardingOrientationService::voiceSettings()).
 *
 * - `elevenlabs` → ElevenLabsVoiceProvider (implemented).
 * - `manual` / unconfigured / anything else → NullVoiceProvider: generation
 *   is impossible and the page shows the name card only, never generic TTS.
 * - `azure` → throws: Azure is not implemented yet (interface only). The
 *   resolver in OnboardingOrientationService catches this, logs a warning
 *   and returns audio_missing instead of breaking the orientation page.
 */
class OrientationVoiceProviderFactory
{
    /**
     * @param  array{provider?: string|null, voice_id?: string|null, model?: string|null, api_key?: string|null, configured?: bool}  $settings
     */
    public function make(array $settings): OrientationVoiceProvider
    {
        $provider = strtolower(trim((string) ($settings['provider'] ?? '')));

        if ($provider === 'elevenlabs') {
            return new ElevenLabsVoiceProvider();
        }

        if ($provider === 'azure') {
            throw new RuntimeException('The Azure orientation voice provider is not implemented yet. Configure ElevenLabs or use manual uploads only.');
        }

        return new NullVoiceProvider();
    }
}
