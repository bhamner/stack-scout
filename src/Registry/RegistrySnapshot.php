<?php

declare(strict_types=1);

namespace StackScout\Registry;

use DateTimeImmutable;

final readonly class RegistrySnapshot
{
    public function __construct(
        public IntegrationRegistry $registry,
        public string $source,
        public ?DateTimeImmutable $retrievedAt,
        public ?string $etag,
    ) {}
}
