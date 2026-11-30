<?php

declare(strict_types=1);

namespace StackScout\Configuration;

use InvalidArgumentException;
use StackScout\Findings\Severity;

final readonly class Policy
{
    public function __construct(
        public Severity $reportOn,
        public ?Severity $failOn,
        public IncompleteHandling $incomplete,
        public IncompleteHandling $ciIncomplete,
    ) {
        if ($reportOn === Severity::Unknown || $failOn === Severity::Unknown) {
            throw new InvalidArgumentException('Unknown severity cannot be a report or failure threshold.');
        }
    }
}
