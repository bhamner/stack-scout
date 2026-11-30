<?php

declare(strict_types=1);

namespace StackScout\Configuration;

final readonly class Interval
{
    private function __construct(
        public ?Duration $duration,
        public bool $always,
        public bool $manual,
    ) {}

    public static function parse(string $value): self
    {
        if ($value === 'always') {
            return new self(null, true, false);
        }

        if ($value === 'manual') {
            return new self(null, false, true);
        }

        return new self(Duration::parse($value), false, false);
    }
}
