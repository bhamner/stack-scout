<?php

declare(strict_types=1);

namespace StackScout\Engine;

use DateTimeImmutable;
use InvalidArgumentException;
use StackScout\Findings\Finding;
use StackScout\Findings\Observation;
use StackScout\Findings\Source;
use StackScout\Findings\UtcInstant;

final readonly class CheckResult
{
    /**
     * @param  array<mixed>  $findings
     * @param  array<mixed>  $diagnostics
     * @param  array<mixed>  $observations
     */
    public function __construct(
        public Completeness $completeness,
        array $findings,
        public Coverage $coverage,
        array $diagnostics,
        public Source $source,
        ?DateTimeImmutable $retryAfter = null,
        array $observations = [],
    ) {
        if (($completeness === Completeness::Complete) !== $coverage->complete) {
            throw new InvalidArgumentException('Complete coverage is required for a complete result and forbidden otherwise.');
        }

        $this->findings = $this->validatedFindings($findings);
        $this->diagnostics = $this->validatedDiagnostics($diagnostics);
        $this->observations = $this->validatedObservations($observations);
        $this->retryAfter = $retryAfter === null ? null : UtcInstant::normalize($retryAfter);
    }

    public ?DateTimeImmutable $retryAfter;

    /**
     * @var list<Finding>
     */
    public array $findings;

    /**
     * @var list<Diagnostic>
     */
    public array $diagnostics;

    /**
     * @var list<Observation>
     */
    public array $observations;

    public function isClean(): bool
    {
        return $this->completeness === Completeness::Complete && $this->findings === [];
    }

    /**
     * @param  array<mixed>  $findings
     * @return list<Finding>
     */
    private function validatedFindings(array $findings): array
    {
        if (! array_is_list($findings)) {
            throw new InvalidArgumentException('Findings must be a list.');
        }

        $validated = [];

        foreach ($findings as $finding) {
            if (! $finding instanceof Finding) {
                throw new InvalidArgumentException('Findings must contain findings.');
            }

            $validated[] = $finding;
        }

        return $validated;
    }

    /**
     * @param  array<mixed>  $diagnostics
     * @return list<Diagnostic>
     */
    private function validatedDiagnostics(array $diagnostics): array
    {
        if (! array_is_list($diagnostics)) {
            throw new InvalidArgumentException('Diagnostics must be a list.');
        }

        $validated = [];

        foreach ($diagnostics as $diagnostic) {
            if (! $diagnostic instanceof Diagnostic) {
                throw new InvalidArgumentException('Diagnostics must contain diagnostics.');
            }

            $validated[] = $diagnostic;
        }

        return $validated;
    }

    /**
     * @param  array<mixed>  $observations
     * @return list<Observation>
     */
    private function validatedObservations(array $observations): array
    {
        if (! array_is_list($observations)) {
            throw new InvalidArgumentException('Observations must be a list.');
        }

        $validated = [];

        foreach ($observations as $observation) {
            if (! $observation instanceof Observation) {
                throw new InvalidArgumentException('Observations must contain observations.');
            }

            $validated[] = $observation;
        }

        return $validated;
    }
}
