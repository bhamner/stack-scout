<?php

declare(strict_types=1);

namespace StackScout\Console\Presentation;

use StackScout\Findings\Finding;
use StackScout\Findings\Severity;

final readonly class DirectDependencyGroup
{
    /**
     * @param  list<Finding>  $findings
     * @param  list<PackageVulnerabilityGroup>  $transitivePackages
     */
    public function __construct(
        public string $checkId,
        public string $ecosystemLabel,
        public string $directPackage,
        public ?string $directVersion,
        public array $findings,
        public array $transitivePackages,
        public bool $unattributed = false,
    ) {}

    public function sortKey(): int
    {
        $max = $this->maxKnownSeverity();

        return $max->rank() ?? -1;
    }

    public function maxSeverity(): Severity
    {
        return $this->maxKnownSeverity();
    }

    public function maxKnownSeverity(): Severity
    {
        $max = null;

        foreach ($this->findings as $finding) {
            $rank = $finding->severity->rank();

            if ($rank === null) {
                continue;
            }

            if ($max === null || $rank > $max->rank()) {
                $max = $finding->severity;
            }
        }

        return $max ?? Severity::Unknown;
    }

    /**
     * @param  callable(Finding): bool  $isReportable
     */
    public function hasOnlyUnknownReportable(callable $isReportable): bool
    {
        $hasReportable = false;

        foreach ($this->findings as $finding) {
            if (! $isReportable($finding)) {
                continue;
            }

            $hasReportable = true;

            if ($finding->severity !== Severity::Unknown) {
                return false;
            }
        }

        return $hasReportable;
    }

    public function unknownReportableCount(callable $isReportable): int
    {
        $count = 0;

        foreach ($this->findings as $finding) {
            if (! $isReportable($finding)) {
                continue;
            }

            if ($finding->severity === Severity::Unknown) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param  (callable(Finding): bool)|null  $include
     * @return array<string, int>
     */
    public function severityCounts(?callable $include = null): array
    {
        $order = ['critical', 'high', 'medium', 'low', 'info', 'unknown'];
        $counts = array_fill_keys($order, 0);

        foreach ($this->findings as $finding) {
            if ($include !== null && ! $include($finding)) {
                continue;
            }

            $counts[$finding->severity->value]++;
        }

        return array_filter($counts, fn (int $count): bool => $count > 0);
    }

    public function preferredUpgradeOnDirect(): ?string
    {
        foreach ($this->findings as $finding) {
            if ($finding->resource->name !== $this->directPackage) {
                continue;
            }

            if ($finding->remediation?->preferredVersion !== null) {
                return $finding->remediation->preferredVersion;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function advisoryFixedVersionsOnDirect(): array
    {
        $versions = [];

        foreach ($this->findings as $finding) {
            if ($finding->resource->name !== $this->directPackage || $finding->remediation === null) {
                continue;
            }

            foreach ($finding->remediation->fixedVersions as $version) {
                $versions[$version] = $version;
            }
        }

        return array_values($versions);
    }

    public function hasTransitiveContributions(): bool
    {
        foreach ($this->findings as $finding) {
            if ($finding->resource->name !== $this->directPackage || $finding->resource->direct === false) {
                return true;
            }
        }

        return $this->transitivePackages !== [];
    }

    public function transitiveAdvisoryCount(): int
    {
        $ids = [];

        foreach ($this->findings as $finding) {
            if ($finding->resource->name === $this->directPackage && $finding->resource->direct !== false) {
                continue;
            }

            $ids[$finding->id] = true;
        }

        return count($ids);
    }
}
