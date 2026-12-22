<?php

namespace App\Services;

use RuntimeException;
use Throwable;

class ProductImageStorageException extends RuntimeException
{
    /** @param array<int, string> $objectKeys */
    public function __construct(
        public readonly string $disk,
        public readonly array $objectKeys,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
