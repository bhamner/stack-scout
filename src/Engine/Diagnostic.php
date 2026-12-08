<?php

declare(strict_types=1);

namespace StackScout\Engine;

use InvalidArgumentException;

final readonly class Diagnostic
{
    public function __construct(
        public string $code,
        public string $message,
        public ?string $verboseDetail = null,
    ) {
        if (preg_match('/^[a-z0-9_]+$/', $code) !== 1) {
            throw new InvalidArgumentException('Diagnostic code must be a lowercase token.');
        }

        if ($message === '') {
            throw new InvalidArgumentException('Diagnostic message must not be empty.');
        }
    }
}
