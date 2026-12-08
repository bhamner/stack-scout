<?php

declare(strict_types=1);

namespace StackScout\Console;

use StackScout\Engine\Report;
use StackScout\Engine\ReportedCheck;
use StackScout\Findings\Category;
use StackScout\Findings\Finding;
use StackScout\Findings\ReportState;
use StackScout\Findings\Severity;

final class RenderTextReport
{
    public function render(Report $report, bool $quiet, bool $verbose = false): string
    {
        $lines = [];

        if ($report->checks === []) {
            $lines[] = 'No checks are configured.';
        }

        foreach ($report->findings as $finding) {
            if (! $this->visible($finding, $report)) {
                continue;
            }

            $version = $finding->resource->version === null ? '' : ' '.$finding->resource->version;
            $lines[] = $finding->severity->value.'  '.$finding->title;
            $lines[] = $finding->resource->name.$version;
            $lines[] = $finding->id;
            $lines[] = 'observed '.$finding->observedAt->format('Y-m-d\TH:i:s\Z').'  '.$finding->freshness->value;

            if ($finding->remediation?->summary !== null) {
                $lines[] = $finding->remediation->summary;
            }

            $lines[] = '';
        }

        foreach ($report->checks as $check) {
            if ($quiet && ! $this->attention($check)) {
                continue;
            }

            $lines[] = $this->check($check, $verbose);
        }

        if ($report->checks !== []) {
            $lines[] = '';
        }

        $summary = $report->summary;
        $lines[] = 'applicable '.$summary->applicable.', executed '.$summary->executed.', cached '.$summary->cached.', incomplete '.$summary->incomplete.', blocking '.$summary->blocking;

        return implode("\n", $lines)."\n";
    }

    private function visible(Finding $finding, Report $report): bool
    {
        if ($finding->severity === Severity::Unknown || $finding->category === Category::AbandonedDependency || $finding->category === Category::ModelLifecycle) {
            return true;
        }

        return $finding->severity->isAtLeast($report->policy->reportOn);
    }

    private function attention(ReportedCheck $check): bool
    {
        if (! $check->coverageComplete || $check->state === ReportState::Unavailable || $check->state === ReportState::NotChecked) {
            return true;
        }

        foreach ($check->diagnostics as $diagnostic) {
            if (in_array($diagnostic->code, ['corrupt_cache', 'unsupported_cache', 'lock_contention', 'custom_command_not_allowed', 'offline_command'], true)) {
                return true;
            }
        }

        return false;
    }

    private function check(ReportedCheck $check, bool $verbose): string
    {
        $line = $check->id.'  '.$check->state->value;

        if (! $check->coverageComplete) {
            $line .= '  coverage incomplete';
        }

        if ($check->lastSuccessAt !== null) {
            $line .= '  last success '.$check->lastSuccessAt->format('Y-m-d\TH:i:s\Z');
        }

        foreach ($check->diagnostics as $diagnostic) {
            $line .= "\n  ".$diagnostic->code.': '.$diagnostic->message;

            if ($verbose && $diagnostic->verboseDetail !== null) {
                $line .= "\n    ".$diagnostic->verboseDetail;
            }
        }

        return $line;
    }
}
