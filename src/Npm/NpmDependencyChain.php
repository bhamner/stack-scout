<?php

declare(strict_types=1);

namespace StackScout\Npm;

final readonly class NpmDependencyChain
{
    public function __construct(
        public string $dependent,
        public string $through,
        public NpmFix $fix,
    ) {}
}
