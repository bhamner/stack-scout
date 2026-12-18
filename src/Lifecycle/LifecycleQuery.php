<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

final readonly class LifecycleQuery
{
    public function __construct(
        public ?string $credential,
        public int $timeoutSeconds,
    ) {}
}
