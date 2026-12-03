<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

/**
 * A deal change that breaks a rule; $error is the code the manager translates, $context its details.
 */
final class DealException extends RuntimeException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public readonly string $error,
        public readonly int $status = 422,
        public readonly array $context = [],
    ) {
        parent::__construct($error);
    }
}
