<?php

namespace App\Services\Ai;

use Illuminate\Validation\ValidationException;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;

class PrivatePdfTextExtractor
{
    public function extract(string $content): string
    {
        if (strlen($content) < 8 || strlen($content) > (int) config('hrms_ai.max_document_bytes', 5 * 1024 * 1024)
            || preg_match('/\A.{0,1024}%PDF-/s', $content) !== 1) {
            throw ValidationException::withMessages(['document' => 'A supported, bounded PDF document is required.']);
        }

        $config = new Config;
        $config->setRetainImageContent(false);
        $config->setDecodeMemoryLimit(32 * 1024 * 1024);
        $config->setMaxNestingDepth(256);

        try {
            $text = (new Parser([], $config))->parseContent($content)->getText();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['document' => 'The PDF has no safely extractable text.']);
        }

        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $text) ?? '';
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '') {
            throw ValidationException::withMessages(['document' => 'The PDF has no safely extractable text.']);
        }

        return mb_substr($text, 0, (int) config('hrms_ai.max_document_text_chars', 16_000));
    }
}
