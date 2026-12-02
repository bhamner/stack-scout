<?php

declare(strict_types=1);

namespace StackScout\Configuration;

final readonly class ProjectInitialization
{
    /**
     * @param  list<string>  $manifests
     * @param  list<string>  $enabledChecks
     */
    public function __construct(
        public string $projectRoot,
        public array $manifests,
        public array $enabledChecks,
        public string $message,
    ) {}
}
