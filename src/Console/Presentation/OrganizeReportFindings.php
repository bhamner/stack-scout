<?php

declare(strict_types=1);

namespace StackScout\Console\Presentation;

use StackScout\Engine\Report;
use StackScout\Engine\ReportedCheck;
use StackScout\Findings\Category;
use StackScout\Findings\Finding;
use StackScout\Findings\ReportState;
use StackScout\Findings\Severity;

final class OrganizeReportFindings
{
    public function __construct(private readonly ClassifyFindingForDisplay $classify = new ClassifyFindingForDisplay) {}

    /**
     * @return list<PackageVulnerabilityGroup>
     */
    public function vulnerabilityGroups(Report $report): array
    {
        /** @var array<string, list<Finding>> $buckets */
        $buckets = [];

        foreach ($report->findings as $finding) {
            if ($finding->category !== Category::Vulnerability) {
                continue;
            }

            $key = $finding->checkId."\0".$finding->resource->name."\0".($finding->resource->version ?? '');
            $buckets[$key][] = $finding;
        }

        $groups = [];

        foreach ($buckets as $findings) {
            $first = $findings[0];
            $groups[] = new PackageVulnerabilityGroup(
                $first->checkId,
                $first->resource->name,
                $first->resource->version,
                $first->resource->ecosystem ?? '',
                $findings,
            );
        }

        usort($groups, function (PackageVulnerabilityGroup $left, PackageVulnerabilityGroup $right): int {
            $bySeverity = $right->sortKey() <=> $left->sortKey();

            if ($bySeverity !== 0) {
                return $bySeverity;
            }

            $byPackage = $left->package <=> $right->package;

            return $byPackage !== 0 ? $byPackage : $left->checkId <=> $right->checkId;
        });

        return $groups;
    }

    /**
     * @return list<Finding>
     */
    public function prominentFindings(Report $report): array
    {
        $findings = [];

        foreach ($report->findings as $finding) {
            if ($finding->category === Category::Vulnerability) {
                continue;
            }

            $findings[] = $finding;
        }

        return $findings;
    }

    public function belowThresholdCount(Report $report): int
    {
        $count = 0;

        foreach ($report->findings as $finding) {
            if ($this->tier($finding, $report->policy->reportOn) === FindingDisplayTier::BelowThreshold) {
                $count++;
            }
        }

        return $count;
    }

    public function tier(Finding $finding, Severity $reportOn): FindingDisplayTier
    {
        return $this->classify->tier($finding, $reportOn);
    }

    public function groupShouldShow(PackageVulnerabilityGroup $group, Report $report, bool $verbose): bool
    {
        if ($verbose) {
            return $group->findings !== [];
        }

        foreach ($group->findings as $finding) {
            if ($this->tier($finding, $report->policy->reportOn) !== FindingDisplayTier::BelowThreshold) {
                return true;
            }
        }

        return false;
    }

    public function checkNeedsAttention(ReportedCheck $check, bool $quiet): bool
    {
        if (! $check->coverageComplete
            || $check->state === ReportState::Unavailable
            || $check->state === ReportState::NotChecked) {
            return true;
        }

        foreach ($check->diagnostics as $diagnostic) {
            if (in_array($diagnostic->code, ['corrupt_cache', 'unsupported_cache', 'lock_contention', 'custom_command_not_allowed', 'offline_command'], true)) {
                return true;
            }
        }

        if ($quiet) {
            return false;
        }

        return true;
    }
}
