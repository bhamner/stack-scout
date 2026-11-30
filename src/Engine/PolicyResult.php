<?php

declare(strict_types=1);

namespace StackScout\Engine;

use InvalidArgumentException;
use StackScout\Configuration\IncompleteHandling;

final readonly class PolicyResult
{
    public function __construct(
        public string $failOn,
        public IncompleteHandling $incomplete,
        public int $exitCode,
    ) {
        if (! in_array($failOn, ['none', 'info', 'low', 'medium', 'high', 'critical'], true)) {
            throw new InvalidArgumentException('Failure threshold is invalid.');
        }

        if ($exitCode < 0 || $exitCode > 3) {
            throw new InvalidArgumentException('Exit code must be between 0 and 3.');
        }
    }
}
