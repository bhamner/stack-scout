<?php

declare(strict_types=1);

namespace StackScout\Engine;

use DateTimeImmutable;
use InvalidArgumentException;
use StackScout\Findings\Observation;
use StackScout\Findings\ReportState;
use StackScout\Findings\UtcInstant;

final readonly class ReportedCheck
{
    public ?DateTimeImmutable $lastAttemptAt;

    public ?DateTimeImmutable $lastSuccessAt;

    public ?DateTimeImmutable $nextDueAt;

    /**
     * @var list<Diagnostic>
     */
    public array $diagnostics;

    /**
     * @param  array<mixed>  $diagnostics
     * @param  array<mixed>  $observations
     */
    public function __construct(
        public string $id,
        public ReportState $state,
        public bool $coverageComplete,
        ?DateTimeImmutable $lastAttemptAt,
        ?DateTimeImmutable $lastSuccessAt,
        ?DateTimeImmutable $nextDueAt,
        public Coverage $coverage,
        array $diagnostics,
        array $observations = [],
    ) {
        if ($id === '') {
            throw new InvalidArgumentException('Check id must not be empty.');
        }

        $this->lastAttemptAt = $this->instant($lastAttemptAt);
        $this->lastSuccessAt = $this->instant($lastSuccessAt);
        $this->nextDueAt = $this->instant($nextDueAt);
        $this->diagnostics = $this->diagnostics($diagnostics);
        $this->observations = $this->validatedObservations($observations);
    }

    /**
     * @var list<Observation>
     */
    public array $observations;

    private function instant(?DateTimeImmutable $instant): ?DateTimeImmutable
    {
        if ($instant === null) {
            return null;
        }

        return UtcInstant::normalize($instant);
    }

    /**
     * @param  array<mixed>  $diagnostics
     * @return list<Diagnostic>
     */
    private function diagnostics(array $diagnostics): array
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
