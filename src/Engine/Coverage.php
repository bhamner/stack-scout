<?php

declare(strict_types=1);

namespace StackScout\Engine;

final readonly class Coverage
{
    public function __construct(
        public Scope $scope,
        public bool $includeDev,
        public bool $complete,
    ) {}
}
