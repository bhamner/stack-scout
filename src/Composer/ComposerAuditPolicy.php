<?php

declare(strict_types=1);

namespace StackScout\Composer;

final readonly class ComposerAuditPolicy
{
    public function __construct(
        public bool $vulnerabilitiesEnabled,
        public bool $abandonedReported,
        public bool $vulnerabilityIgnores,
        public bool $abandonedIgnores,
    ) {}
}
