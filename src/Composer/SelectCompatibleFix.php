<?php

declare(strict_types=1);

namespace StackScout\Composer;

use Composer\Semver\Comparator;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use UnexpectedValueException;

final class SelectCompatibleFix
{
    /**
     * @param  list<string>  $constraints
     * @param  list<string>  $affectedRanges
     * @param  list<string>  $fixedVersions
     */
    public function preferred(?string $installed, array $constraints, array $affectedRanges, array $fixedVersions): ?string
    {
        if ($installed === null || $installed === '' || $this->stability($installed) !== 'stable') {
            return null;
        }

        foreach ($affectedRanges as $range) {
            if (trim($range) === '' || $this->matches($installed, $range) === null) {
                return null;
            }
        }

        $eligible = [];

        foreach ($this->unique($fixedVersions) as $candidate) {
            if ($this->stability($candidate) !== 'stable' || ! $this->compatible($installed, $candidate) || ! $this->greater($candidate, $installed)) {
                continue;
            }

            if (! $this->clears($candidate, $affectedRanges) || ! $this->satisfiesAll($candidate, $constraints)) {
                continue;
            }

            $eligible[] = $candidate;
        }

        if ($eligible === []) {
            return null;
        }

        try {
            usort($eligible, function (string $left, string $right): int {
                if (Comparator::equalTo($left, $right)) {
                    return 0;
                }

                return Comparator::lessThan($left, $right) ? -1 : 1;
            });
        } catch (UnexpectedValueException) {
            return null;
        }

        return $eligible[0];
    }

    public function isAffected(?string $range, string $version): ?bool
    {
        if ($range === null || trim($range) === '') {
            return null;
        }

        return $this->matches($version, $range);
    }

    /**
     * @param  list<string>  $fixedVersions
     * @return list<string>
     */
    public function outside(?string $affected, array $fixedVersions): array
    {
        if ($affected === null || trim($affected) === '') {
            return [];
        }

        $outside = [];

        foreach ($this->unique($fixedVersions) as $candidate) {
            if ($this->stability($candidate) !== 'stable' || $this->matches($candidate, $affected) !== false) {
                continue;
            }

            $outside[] = $candidate;
        }

        return $outside;
    }

    /**
     * @param  list<string>  $ranges
     */
    private function clears(string $version, array $ranges): bool
    {
        foreach ($ranges as $range) {
            $matched = $this->matches($version, $range);

            if ($matched !== false) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $constraints
     */
    private function satisfiesAll(string $version, array $constraints): bool
    {
        foreach ($constraints as $constraint) {
            if (trim($constraint) === '' || $this->matches($version, $constraint) !== true) {
                return false;
            }
        }

        return true;
    }

    private function compatible(string $installed, string $candidate): bool
    {
        if ($this->stability($candidate) !== 'stable') {
            return false;
        }

        try {
            $parser = new VersionParser;
            $left = explode('.', $parser->normalize($installed));
            $right = explode('.', $parser->normalize($candidate));
        } catch (UnexpectedValueException) {
            return false;
        }

        $leftMajor = (int) $left[0];
        $rightMajor = (int) $right[0];

        if ($leftMajor !== $rightMajor) {
            return false;
        }

        if ($leftMajor > 0) {
            return true;
        }

        $leftMinor = (int) ($left[1] ?? '0');
        $rightMinor = (int) ($right[1] ?? '0');

        if ($leftMinor !== $rightMinor) {
            return false;
        }

        if ($leftMinor > 0) {
            return true;
        }

        return (int) ($left[2] ?? '0') === (int) ($right[2] ?? '0');
    }

    private function greater(string $candidate, string $installed): bool
    {
        try {
            return Comparator::greaterThan($candidate, $installed);
        } catch (UnexpectedValueException) {
            return false;
        }
    }

    private function matches(string $version, string $constraint): ?bool
    {
        try {
            return Semver::satisfies($version, $constraint);
        } catch (UnexpectedValueException) {
            return null;
        }
    }

    private function stability(string $version): ?string
    {
        try {
            return VersionParser::parseStability($version);
        } catch (UnexpectedValueException) {
            return null;
        }
    }

    /**
     * @param  list<string>  $versions
     * @return list<string>
     */
    private function unique(array $versions): array
    {
        $unique = [];

        foreach ($versions as $version) {
            if ($version !== '') {
                $unique[$version] = $version;
            }
        }

        return array_values($unique);
    }
}
