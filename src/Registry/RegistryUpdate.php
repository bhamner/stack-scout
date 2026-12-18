<?php

declare(strict_types=1);

namespace StackScout\Registry;

final readonly class RegistryUpdate
{
    public function __construct(
        public RegistrySnapshot $snapshot,
        public string $status,
        public string $message,
    ) {}
}
