<?php

namespace App\Services\Import;

use RuntimeException;

class ImportValidationException extends RuntimeException
{
    /** @param array<int, string> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', $errors));
    }
}
