<?php

declare(strict_types=1);

namespace StackScout\Engine;

use StackScout\Findings\ReportState;

final readonly class DueDecision
{
    public function __construct(
        public bool $execute,
        public bool $reusable,
        public DueReason $reason,
        public ReportState $state,
    ) {}
}
