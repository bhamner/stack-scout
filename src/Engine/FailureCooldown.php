<?php

declare(strict_types=1);

namespace StackScout\Engine;

use DateTimeImmutable;
use StackScout\Findings\UtcInstant;

final class FailureCooldown
{
    public const DEFAULT_SECONDS = 300;

    public const MAX_SECONDS = 86400;

    public static function until(DateTimeImmutable $now, ?DateTimeImmutable $providerRetryAfter = null): DateTimeImmutable
    {
        $now = UtcInstant::normalize($now);
        $floor = $now->modify('+'.self::DEFAULT_SECONDS.' seconds');
        $cap = $now->modify('+'.self::MAX_SECONDS.' seconds');

        if ($providerRetryAfter === null) {
            return $floor;
        }

        $requested = UtcInstant::normalize($providerRetryAfter);
        $chosen = $requested > $floor ? $requested : $floor;

        return $chosen > $cap ? $cap : $chosen;
    }
}
