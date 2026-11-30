<?php

declare(strict_types=1);

namespace StackScout\Engine;

use DateTimeImmutable;
use InvalidArgumentException;
use StackScout\Findings\UtcInstant;

final readonly class CheckRecord
{
    public ?DateTimeImmutable $retryAfter;

    public function __construct(
        public ?CheckSnapshot $lastComplete,
        public ?CheckSnapshot $lastAttempt,
        ?DateTimeImmutable $retryAfter,
    ) {
        if ($lastComplete !== null && $lastAttempt === null) {
            throw new InvalidArgumentException('A complete snapshot requires an attempt.');
        }

        $this->retryAfter = $retryAfter === null ? null : UtcInstant::normalize($retryAfter);
    }

    public function recordAttempt(CheckSnapshot $attempt): self
    {
        $complete = $attempt->result->completeness === Completeness::Complete
            ? $attempt
            : $this->lastComplete;

        return new self($complete, $attempt, $this->retryAfter);
    }

    public function withRetryAfter(?DateTimeImmutable $retryAfter): self
    {
        return new self($this->lastComplete, $this->lastAttempt, $retryAfter);
    }
}
