<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

final readonly class DeclaredDependency
{
    public function __construct(
        public string $ecosystem,
        public string $name,
        public string $section,
        public bool $dev,
        public bool $optional,
    ) {}
}
