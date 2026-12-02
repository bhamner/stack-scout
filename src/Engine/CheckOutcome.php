<?php

declare(strict_types=1);

namespace StackScout\Engine;

use StackScout\Findings\Finding;

final readonly class CheckOutcome
{
    /**
     * @param  list<Finding>  $findings
     */
    public function __construct(
        public ReportedCheck $check,
        public array $findings,
        public bool $executed,
        public bool $cached,
        public bool $applicable,
    ) {}
}
