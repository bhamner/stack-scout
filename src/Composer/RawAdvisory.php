<?php

declare(strict_types=1);

namespace StackScout\Composer;

final readonly class RawAdvisory
{
    /**
     * @param  list<string>  $aliases
     * @param  list<string>  $fixedVersions
     */
    public function __construct(
        public string $package,
        public string $advisoryId,
        public string $title,
        public ?string $affectedVersions,
        public ?string $cve,
        public ?string $link,
        public ?string $severity,
        public array $aliases,
        public ?string $sourceName,
        public array $fixedVersions,
        public bool $ignored,
    ) {}
}
