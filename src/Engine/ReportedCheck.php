<?php

declare(strict_types=1);

namespace StackScout\Engine;

use DateTimeImmutable;
use InvalidArgumentException;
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
    ) {
        if ($id === '') {
            throw new InvalidArgumentException('Check id must not be empty.');
        }

        $this->lastAttemptAt = $this->instant($lastAttemptAt);
        $this->lastSuccessAt = $this->instant($lastSuccessAt);
        $this->nextDueAt = $this->instant($nextDueAt);
        $this->diagnostics = $this->diagnostics($diagnostics);
    }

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
}
