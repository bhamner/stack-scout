<?php

declare(strict_types=1);

namespace StackScout\Findings;

use InvalidArgumentException;

final readonly class Remediation
{
    /**
     * @param  array<mixed>  $fixedVersions
     */
    public function __construct(
        public ?string $summary = null,
        array $fixedVersions = [],
        public ?string $preferredVersion = null,
    ) {
        if ($summary === '') {
            throw new InvalidArgumentException('Remediation summary must not be empty.');
        }

        if ($preferredVersion === '') {
            throw new InvalidArgumentException('Preferred version must not be empty.');
        }

        if (! array_is_list($fixedVersions)) {
            throw new InvalidArgumentException('Fixed versions must be a list.');
        }

        $versions = [];

        foreach ($fixedVersions as $version) {
            if (! is_string($version) || $version === '') {
                throw new InvalidArgumentException('Fixed version must not be empty.');
            }

            $versions[] = $version;
        }

        $this->fixedVersions = $versions;
    }

    /**
     * @var list<string>
     */
    public array $fixedVersions;
}
