<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

final readonly class ConfiguredModel
{
    public function __construct(
        public string $provider,
        public string $modelId,
        public string $variable,
    ) {}
}
