<?php

declare(strict_types=1);

namespace StackScout\Composer;

final readonly class LockedPackage
{
    public function __construct(
        public string $name,
        public string $version,
        public bool $dev,
        public bool $abandoned,
        public ?string $replacement,
    ) {}
}
