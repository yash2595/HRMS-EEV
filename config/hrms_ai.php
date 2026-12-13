<?php

return [
    'enabled' => (bool) env('HRMS_AI_ENABLED', false),
    'base_url' => env('HRMS_AI_BASE_URL', 'http://127.0.0.1:11434'),
    'model' => env('HRMS_AI_MODEL', 'qwen3:4b-instruct'),
    'connect_timeout_seconds' => 3,
    'timeout_seconds' => 60,
    'max_input_bytes' => 24_000,
    'max_output_tokens' => 512,
    'max_document_bytes' => 5 * 1024 * 1024,
    'max_document_text_chars' => 16_000,
    'max_policy_sources' => 4,
    'policy_text_chars' => 2_500,
];
