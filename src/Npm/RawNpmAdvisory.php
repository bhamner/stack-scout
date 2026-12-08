<?php

declare(strict_types=1);

namespace StackScout\Npm;

final readonly class RawNpmAdvisory
{
    /**
     * @param  list<string>  $aliases
     * @param  list<string>  $nodes
     */
    public function __construct(
        public string $package,
        public string $advisoryId,
        public string $title,
        public ?string $severity,
        public ?string $affectedVersions,
        public ?string $url,
        public ?string $score,
        public ?string $vector,
        public array $aliases,
        public array $nodes,
        public NpmFix $fix,
    ) {}
}
