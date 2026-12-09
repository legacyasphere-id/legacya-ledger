<?php

declare(strict_types=1);

require_once __DIR__.'/../app/Support/ServerlessRuntime.php';

$publicIndex = __DIR__.'/../public/index.php';

\App\Support\ServerlessRuntime::bootstrapVercelRequest($publicIndex);

require $publicIndex;
