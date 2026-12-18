<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use StackScout\Engine\Diagnostic;
use StackScout\Findings\Observation;

final readonly class LifecycleRetrieval
{
    /**
     * @param  list<Observation>  $observations
     */
    public function __construct(
        public LifecycleOutcome $outcome,
        public array $observations,
        public ?Diagnostic $diagnostic,
        public ?int $retryAfterSeconds = null,
    ) {}
}
