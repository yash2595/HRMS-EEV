<?php

namespace App\Services\Employees;

/**
 * Orientation greeting voice provider.
 *
 * The greeting is spoken in the SAME AI voice/dubbing tool that produced the
 * orientation video — never generic TTS. A provider turns the fixed greeting
 * text (name injected) into raw audio bytes in that voice. The resolver in
 * OnboardingOrientationService caches the result, so each name is generated
 * once and replayed instantly afterwards.
 *
 * Only ElevenLabs is implemented. Azure is intentionally unimplemented: the
 * factory throws a clear error for it until someone implements the provider
 * against this interface.
 */
interface OrientationVoiceProvider
{
    /**
     * @param  array{voice_id?: string|null, model?: string|null, api_key?: string|null}  $config
     *
     * @throws \RuntimeException when the provider is not configured or generation fails.
     */
    public function generateSpeech(string $text, array $config): string;
}
