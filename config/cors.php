<?php

$rawOrigins = (string) env('CORS_ALLOWED_ORIGINS', env('FRONTEND_URL', 'http://localhost:5173,http://localhost:8000'));
$allowedOrigins = array_values(array_filter(array_map('trim', explode(',', $rawOrigins))));

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie', 'up'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => $allowedOrigins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => [
        'Accept',
        'Authorization',
        'Content-Type',
        'Origin',
        'X-Requested-With',
        'X-Tenant-Id',
        'X-Legacya-Source',
        'X-Legacya-Timestamp',
        'X-Legacya-Signature',
    ],

    'exposed_headers' => [
        'Content-Disposition',
    ],

    'max_age' => 86400,

    'supports_credentials' => true,
];