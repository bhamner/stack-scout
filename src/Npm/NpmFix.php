<?php

declare(strict_types=1);

namespace StackScout\Npm;

final readonly class NpmFix
{
    public function __construct(
        public bool $present,
        public bool $available,
        public ?string $name = null,
        public ?string $version = null,
        public ?bool $semverMajor = null,
    ) {}

    public static function missing(): self
    {
        return new self(false, false);
    }
}
