<?php

declare(strict_types=1);

namespace StackScout\Configuration;

use InvalidArgumentException;

final readonly class Duration
{
    private function __construct(public int $seconds) {}

    public static function parse(string $value): self
    {
        if (preg_match('/^[1-9][0-9]*[smhd]$/', $value) !== 1) {
            throw new InvalidArgumentException('Duration must be a positive integer and a unit of s, m, h, or d.');
        }

        $unit = $value[strlen($value) - 1];
        $amount = (int) substr($value, 0, -1);
        $unitSeconds = match ($unit) {
            's' => 1,
            'm' => 60,
            'h' => 3600,
            'd' => 86400,
            default => throw new InvalidArgumentException('Duration must be a positive integer and a unit of s, m, h, or d.'),
        };

        if ($amount > intdiv(PHP_INT_MAX, $unitSeconds)) {
            throw new InvalidArgumentException('Duration is too large.');
        }

        return new self($amount * $unitSeconds);
    }
}
