<?php

declare(strict_types=1);

namespace StackScout\Npm;

use StackScout\Composer\SelectCompatibleFix;

final class SelectNpmFix
{
    public function __construct(
        private readonly SelectCompatibleFix $fixes = new SelectCompatibleFix,
        private readonly NormalizeNpmRange $ranges = new NormalizeNpmRange,
    ) {}

    /**
     * @param  list<string>  $constraints
     * @param  list<string>  $affectedRanges
     * @param  list<string>  $fixedVersions
     */
    public function preferred(?string $installed, array $constraints, array $affectedRanges, array $fixedVersions, bool $breaking): ?string
    {
        if ($breaking || $constraints === []) {
            return null;
        }

        $normalized = [];

        foreach ($constraints as $constraint) {
            $converted = $this->ranges->toComposer($constraint);

            if ($converted === null || trim($converted) === '') {
                return null;
            }

            $normalized[] = $converted;
        }

        return $this->fixes->preferred($installed, $normalized, $this->normalizeList($affectedRanges), $fixedVersions);
    }

    /**
     * @param  list<string>  $fixedVersions
     * @return list<string>
     */
    public function outside(?string $affected, array $fixedVersions): array
    {
        return $this->fixes->outside($this->ranges->toComposer($affected), $fixedVersions);
    }

    public function isAffected(?string $range, string $version): ?bool
    {
        return $this->fixes->isAffected($this->ranges->toComposer($range), $version);
    }

    /**
     * @param  list<string>  $ranges
     * @return list<string>
     */
    private function normalizeList(array $ranges): array
    {
        $normalized = [];

        foreach ($ranges as $range) {
            $converted = $this->ranges->toComposer($range);

            if ($converted !== null) {
                $normalized[] = $converted;
            }
        }

        return $normalized;
    }
}
