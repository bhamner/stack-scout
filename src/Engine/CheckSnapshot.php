<?php

declare(strict_types=1);

namespace StackScout\Engine;

use DateTimeImmutable;
use InvalidArgumentException;
use StackScout\Findings\UtcInstant;

final readonly class CheckSnapshot
{
    public DateTimeImmutable $observedAt;

    public function __construct(
        public CheckResult $result,
        public string $fingerprint,
        public string $providerRevision,
        DateTimeImmutable $observedAt,
    ) {
        if ($fingerprint === '' || $providerRevision === '') {
            throw new InvalidArgumentException('Fingerprint and provider revision must not be empty.');
        }

        $this->observedAt = UtcInstant::normalize($observedAt);
    }
}
