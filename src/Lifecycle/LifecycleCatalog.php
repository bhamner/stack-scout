<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use DateTimeImmutable;
use StackScout\Findings\Observation;

final readonly class LifecycleCatalog
{
    public const FRESH_SECONDS = 86400;

    /**
     * @param  list<Observation>  $observations
     */
    public function __construct(
        public DateTimeImmutable $retrievedAt,
        public string $credentialHash,
        public array $observations,
    ) {}

    public function fresh(DateTimeImmutable $now): bool
    {
        return $this->retrievedAt->getTimestamp() + self::FRESH_SECONDS > $now->getTimestamp();
    }
}
