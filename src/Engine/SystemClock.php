<?php

declare(strict_types=1);

namespace StackScout\Engine;

use DateTimeImmutable;
use DateTimeZone;
use StackScout\Contracts\Clock;

final class SystemClock implements Clock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
