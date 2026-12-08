<?php

declare(strict_types=1);

namespace StackScout\Engine;

use DateTimeImmutable;
use InvalidArgumentException;
use StackScout\Configuration\CheckDefinition;
use StackScout\Contracts\Clock;
use StackScout\Findings\UtcInstant;

final readonly class CheckContext
{
    public string $projectRoot;

    public DateTimeImmutable $now;

    public DateTimeImmutable $deadline;

    public function __construct(
        string $projectRoot,
        public CheckDefinition $definition,
        DateTimeImmutable $now,
        DateTimeImmutable $deadline,
        public bool $offline,
        public bool $verbose = false,
    ) {
        $canonical = realpath($projectRoot);

        if ($canonical === false || ! is_dir($canonical)) {
            throw new InvalidArgumentException('Project root must be an existing directory.');
        }

        $now = UtcInstant::normalize($now);
        $deadline = UtcInstant::normalize($deadline);

        if ($deadline < $now) {
            throw new InvalidArgumentException('Deadline must not be before the observed time.');
        }

        $this->projectRoot = $canonical;
        $this->now = $now;
        $this->deadline = $deadline;
    }

    public static function open(string $projectRoot, CheckDefinition $definition, Clock $clock, bool $offline, bool $verbose = false): self
    {
        $now = UtcInstant::normalize($clock->now());

        return new self(
            $projectRoot,
            $definition,
            $now,
            $now->modify('+'.$definition->timeout->seconds.' seconds'),
            $offline,
            $verbose,
        );
    }
}
