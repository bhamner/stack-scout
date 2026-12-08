<?php

declare(strict_types=1);

namespace StackScout\Composer;

final readonly class RawAbandoned
{
    public function __construct(
        public string $package,
        public ?string $replacement,
    ) {}
}
