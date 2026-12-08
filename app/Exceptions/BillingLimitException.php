<?php

namespace App\Exceptions;

use RuntimeException;

class BillingLimitException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly string $errorCode = 'PLAN_LIMIT_EXCEEDED',
    ) {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
