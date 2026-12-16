<?php

namespace App\Services\Import;

use RuntimeException;

class RowInvalidException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?string $columnName = null,
        public readonly ?string $rawValue = null,
    ) {
        parent::__construct($message);
    }
}
