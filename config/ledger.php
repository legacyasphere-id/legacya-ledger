<?php

return [
    'demo_enabled' => filter_var(env('LEDGER_DEMO_ENABLED', false), FILTER_VALIDATE_BOOL),

    'stream' => [
        'replay_tolerance_seconds' => (int) env('STREAM_REPLAY_TOLERANCE_SECONDS', 300),
    ],

    'ai' => [
        'api_key' => env('GEMINI_API_KEY'),
        'base_url' => rtrim((string) env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta/openai'), '/'),
        'model' => (string) env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
        'fallback_model' => (string) env('GEMINI_FALLBACK_MODEL', 'gemini-flash-lite-latest'),
        'max_tokens' => (int) env('GEMINI_MAX_TOKENS', 1200),
        'timeout' => (int) env('GEMINI_TIMEOUT_SECONDS', 30),
        'auto_post_min_confidence' => (float) env('AI_AUTO_POST_MIN_CONFIDENCE', 0.85),
    ],
];