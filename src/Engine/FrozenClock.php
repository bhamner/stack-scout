<?php

declare(strict_types=1);

namespace StackScout\Engine;

use DateTimeImmutable;
use StackScout\Contracts\Clock;
use StackScout\Findings\UtcInstant;

final readonly class FrozenClock implements Clock
{
    private DateTimeImmutable $instant;

    public function __construct(DateTimeImmutable $instant)
    {
        $this->instant = UtcInstant::normalize($instant);
    }

    public function now(): DateTimeImmutable
    {
        return $this->instant;
    }
}
