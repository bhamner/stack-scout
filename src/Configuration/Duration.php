<?php

declare(strict_types=1);

namespace StackScout\Configuration;

use InvalidArgumentException;

final readonly class Duration
{
    public const MAX_SECONDS = 366 * 86400;

    public const MAX_TIMEOUT_SECONDS = 86400;

    private function __construct(public int $seconds) {}

    public static function parse(string $value, int $maxSeconds = self::MAX_SECONDS): self
    {
        if ($maxSeconds < 1) {
            throw new InvalidArgumentException('Duration limit must be positive.');
        }

        if (preg_match('/^([1-9][0-9]*)[smhd]$/', $value, $matches) !== 1) {
            throw new InvalidArgumentException('Duration must be a positive integer and a unit of s, m, h, or d.');
        }

        $amountText = $matches[1];

        if ($amountText !== (string) (int) $amountText) {
            throw new InvalidArgumentException('Duration is too large.');
        }

        $amount = (int) $amountText;
        $unit = $value[strlen($value) - 1];
        $unitSeconds = match ($unit) {
            's' => 1,
            'm' => 60,
            'h' => 3600,
            'd' => 86400,
            default => throw new InvalidArgumentException('Duration must be a positive integer and a unit of s, m, h, or d.'),
        };

        if ($amount > intdiv($maxSeconds, $unitSeconds)) {
            throw new InvalidArgumentException('Duration is too large.');
        }

        return new self($amount * $unitSeconds);
    }
}
