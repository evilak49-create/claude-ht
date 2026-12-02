<?php

namespace App\Services;

use RuntimeException;

class BusinessRule extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $data = [],
    ) {
        parent::__construct($message);
    }
}
