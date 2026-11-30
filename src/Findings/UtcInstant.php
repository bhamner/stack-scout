<?php

declare(strict_types=1);

namespace StackScout\Findings;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class UtcInstant
{
    public static function normalize(DateTimeImmutable $instant): DateTimeImmutable
    {
        if ($instant->getOffset() !== 0) {
            throw new InvalidArgumentException('Timestamp must use a UTC offset.');
        }

        return $instant->setTimezone(new DateTimeZone('UTC'));
    }
}
