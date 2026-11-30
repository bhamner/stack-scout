<?php

declare(strict_types=1);

namespace StackScout\Engine;

use DateTimeImmutable;
use InvalidArgumentException;
use StackScout\Findings\Finding;
use StackScout\Findings\UtcInstant;

final readonly class Report
{
    public DateTimeImmutable $generatedAt;

    /**
     * @var list<ReportedCheck>
     */
    public array $checks;

    /**
     * @var list<Finding>
     */
    public array $findings;

    /**
     * @param  array<mixed>  $checks
     * @param  array<mixed>  $findings
     */
    public function __construct(
        public int $schemaVersion,
        DateTimeImmutable $generatedAt,
        array $checks,
        array $findings,
        public ReportSummary $summary,
        public PolicyResult $policy,
    ) {
        if ($schemaVersion !== 1) {
            throw new InvalidArgumentException('Report schema version must be 1.');
        }

        $this->generatedAt = UtcInstant::normalize($generatedAt);
        $this->checks = $this->orderedChecks($checks);
        $this->findings = $this->orderedFindings($findings);
    }

    /**
     * @param  array<mixed>  $checks
     * @return list<ReportedCheck>
     */
    private function orderedChecks(array $checks): array
    {
        if (! array_is_list($checks)) {
            throw new InvalidArgumentException('Checks must be a list.');
        }

        $validated = [];

        foreach ($checks as $index => $check) {
            if (! $check instanceof ReportedCheck) {
                throw new InvalidArgumentException('Checks must contain reported checks.');
            }

            $validated[] = ['index' => $index, 'check' => $check];
        }

        usort($validated, function (array $left, array $right): int {
            $byId = $left['check']->id <=> $right['check']->id;

            return $byId !== 0 ? $byId : $left['index'] <=> $right['index'];
        });

        return array_map(fn (array $entry): ReportedCheck => $entry['check'], $validated);
    }

    /**
     * @param  array<mixed>  $findings
     * @return list<Finding>
     */
    private function orderedFindings(array $findings): array
    {
        if (! array_is_list($findings)) {
            throw new InvalidArgumentException('Findings must be a list.');
        }

        $validated = [];

        foreach ($findings as $index => $finding) {
            if (! $finding instanceof Finding) {
                throw new InvalidArgumentException('Findings must contain findings.');
            }

            $validated[] = ['index' => $index, 'finding' => $finding];
        }

        usort($validated, function (array $left, array $right): int {
            $byId = $left['finding']->id <=> $right['finding']->id;

            return $byId !== 0 ? $byId : $left['index'] <=> $right['index'];
        });

        return array_map(fn (array $entry): Finding => $entry['finding'], $validated);
    }
}
