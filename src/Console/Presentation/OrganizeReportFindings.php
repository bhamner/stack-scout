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
    public function __construct(
        private readonly ClassifyFindingForDisplay $classify = new ClassifyFindingForDisplay,
        private readonly BuildDirectDependencyGroups $directGroups = new BuildDirectDependencyGroups,
    ) {}

    /**
     * @return list<DirectDependencyGroup>
     */
    public function directDependencyGroups(Report $report): array
    {
        return $this->directGroups->build($report);
    }

    /**
     * @return list<Finding>
     */
    public function prominentFindings(Report $report): array
    {
        $findings = [];

        foreach ($report->findings as $finding) {
            if ($finding->category === Category::Vulnerability || $finding->category === Category::AiIntegration) {
                continue;
            }

            if ($finding->category === Category::ModelLifecycle && ! $finding->severity->isAtLeast(Severity::Low)) {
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

    public function groupShouldShow(DirectDependencyGroup $group, Report $report, bool $verbose): bool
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
