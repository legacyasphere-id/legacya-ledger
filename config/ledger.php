<?php

return [
    'demo_enabled' => filter_var(env('LEDGER_DEMO_ENABLED', false), FILTER_VALIDATE_BOOL),

    'trusted_proxies' => env('TRUSTED_PROXIES'),

    'force_https' => filter_var(env('FORCE_HTTPS', false), FILTER_VALIDATE_BOOL),

    'cron_secret' => env('CRON_SECRET'),

    'stream' => [
        'replay_tolerance_seconds' => (int) env('STREAM_REPLAY_TOLERANCE_SECONDS', 300),
        'outbox_max_attempts' => (int) env('STREAM_OUTBOX_MAX_ATTEMPTS', 5),
        'outbox_base_backoff_seconds' => (int) env('STREAM_OUTBOX_BASE_BACKOFF_SECONDS', 30),
        'webhook_timeout_seconds' => (int) env('STREAM_WEBHOOK_TIMEOUT_SECONDS', 10),
        'allow_private_webhooks' => filter_var(env('LEDGER_ALLOW_PRIVATE_WEBHOOKS', false), FILTER_VALIDATE_BOOL),
    ],

    'billing' => [
        'enforced' => filter_var(env('LEDGER_BILLING_ENFORCED', false), FILTER_VALIDATE_BOOL),
        'webhook_secret' => env('LEDGER_BILLING_WEBHOOK_SECRET', env('STRIPE_WEBHOOK_SECRET')),
        'webhook_tolerance_seconds' => (int) env('LEDGER_BILLING_WEBHOOK_TOLERANCE_SECONDS', env('STREAM_REPLAY_TOLERANCE_SECONDS', 300)),
        'plans' => [
            'starter' => [
                'label' => 'Starter',
                'max_monthly_journals' => 250,
                'max_webhook_subscriptions' => 2,
                'max_recurring_templates' => 5,
            ],
            'growth' => [
                'label' => 'Growth',
                'max_monthly_journals' => 5000,
                'max_webhook_subscriptions' => 15,
                'max_recurring_templates' => 50,
            ],
            'enterprise' => [
                'label' => 'Enterprise',
                'max_monthly_journals' => null,
                'max_webhook_subscriptions' => null,
                'max_recurring_templates' => null,
            ],
        ],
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
