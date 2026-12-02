<?php

declare(strict_types=1);

namespace StackScout\Engine;

use DateTimeImmutable;
use InvalidArgumentException;
use StackScout\Findings\Finding;
use StackScout\Findings\UtcInstant;

final readonly class CheckRecord
{
    public ?DateTimeImmutable $retryAfter;

    /**
     * @var list<Finding>
     */
    public array $carriedFindings;

    /**
     * @param  array<mixed>  $carriedFindings
     */
    public function __construct(
        public ?CheckSnapshot $lastComplete,
        public ?CheckSnapshot $lastAttempt,
        ?DateTimeImmutable $retryAfter,
        array $carriedFindings = [],
    ) {
        if ($lastComplete !== null && $lastAttempt === null) {
            throw new InvalidArgumentException('A complete snapshot requires an attempt.');
        }

        $this->retryAfter = $retryAfter === null ? null : UtcInstant::normalize($retryAfter);
        $this->carriedFindings = $this->findings($carriedFindings);
    }

    public function recordAttempt(CheckSnapshot $attempt): self
    {
        if ($attempt->result->completeness === Completeness::Complete) {
            return new self($attempt, $attempt, $this->retryAfter, $attempt->result->findings);
        }

        return new self(
            $this->lastComplete,
            $attempt,
            $this->retryAfter,
            $this->merge($this->unresolvedFindings(), $attempt->result->findings),
        );
    }

    /**
     * @return list<Finding>
     */
    public function unresolvedFindings(): array
    {
        if ($this->carriedFindings !== []) {
            return $this->carriedFindings;
        }

        return $this->lastComplete?->result->findings ?? [];
    }

    public function withRetryAfter(?DateTimeImmutable $retryAfter): self
    {
        return new self($this->lastComplete, $this->lastAttempt, $retryAfter, $this->carriedFindings);
    }

    /**
     * @param  list<Finding>  $kept
     * @param  list<Finding>  $incoming
     * @return list<Finding>
     */
    private function merge(array $kept, array $incoming): array
    {
        $byId = [];

        foreach ($kept as $finding) {
            $byId[$finding->id] = $finding;
        }

        foreach ($incoming as $finding) {
            if (! isset($byId[$finding->id])) {
                $byId[$finding->id] = $finding;
            }
        }

        ksort($byId);

        return array_values($byId);
    }

    /**
     * @param  array<mixed>  $findings
     * @return list<Finding>
     */
    private function findings(array $findings): array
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
}
