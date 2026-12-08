<?php

declare(strict_types=1);

namespace StackScout\Console;

use DateTimeImmutable;
use StackScout\Console\Presentation\FindingDisplayTier;
use StackScout\Console\Presentation\FormatElapsedSeconds;
use StackScout\Console\Presentation\OrganizeReportFindings;
use StackScout\Console\Presentation\PackageVulnerabilityGroup;
use StackScout\Engine\Diagnostic;
use StackScout\Engine\Report;
use StackScout\Engine\ReportedCheck;
use StackScout\Findings\Finding;
use StackScout\Findings\ReportState;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class RenderTextReport
{
    private readonly OrganizeReportFindings $organize;

    private readonly OutputFormatter $formatter;

    public function __construct(private readonly bool $decorated = false, ?OrganizeReportFindings $organize = null)
    {
        $this->organize = $organize ?? new OrganizeReportFindings;
        $this->formatter = new OutputFormatter($decorated);
    }

    public function render(Report $report, bool $quiet, bool $verbose = false): string
    {
        $styles = new AnsiText($this->decorated);
        $lines = [];

        if ($report->checks === []) {
            $lines[] = 'No checks are configured.';
        }

        foreach ($this->organize->vulnerabilityGroups($report) as $group) {
            if (! $this->organize->groupShouldShow($group, $report, $verbose)) {
                continue;
            }

            $lines = [...$lines, ...$this->packageGroup($group, $report, $styles, $quiet, $verbose)];
        }

        foreach ($this->organize->prominentFindings($report) as $finding) {
            $lines = [...$lines, ...$this->prominentFinding($finding, $styles, $verbose)];
        }

        $below = $this->organize->belowThresholdCount($report);

        if (! $quiet && ! $verbose && $below > 0) {
            $lines[] = $styles->dim($below.' '.($below === 1 ? 'advisory' : 'advisories').' below '.$report->policy->reportOn->value.' (omitted; see JSON or -v)');
        }

        $showChecks = false;

        foreach ($report->checks as $check) {
            if ($this->organize->checkNeedsAttention($check, $quiet)) {
                $showChecks = true;
                $lines[] = $this->checkLine($check, $report, $styles, $verbose);
            }
        }

        if ($lines !== [] && ($showChecks || ! $quiet)) {
            $lines[] = '';
        }

        $lines[] = $this->summaryLine($report, $styles, $quiet);

        $formatted = array_map(fn (string $line): string => $this->formatLine($line), $lines);

        return implode("\n", $formatted)."\n";
    }

    /**
     * @return list<string>
     */
    private function packageGroup(
        PackageVulnerabilityGroup $group,
        Report $report,
        AnsiText $styles,
        bool $quiet,
        bool $verbose,
    ): array {
        $lines = [];
        $reportOn = $report->policy->reportOn;
        $includeSeverity = function (Finding $finding) use ($report, $quiet, $verbose): bool {
            $tier = $this->organize->tier($finding, $report->policy->reportOn);

            if ($quiet) {
                return $tier === FindingDisplayTier::Actionable || $tier === FindingDisplayTier::Prominent;
            }

            if ($verbose) {
                return true;
            }

            return $tier !== FindingDisplayTier::BelowThreshold;
        };

        $counts = $group->severityCounts($includeSeverity);
        $countsText = $this->severityCountText($counts, $styles);
        $version = $group->version === null || $group->version === '' ? '' : '@'.$this->escape($group->version);
        $head = $styles->severity($group->maxSeverity()->value).'  '
            .$this->escape($group->package).$version
            .($countsText === '' ? '' : '  '.$countsText);

        if (! $quiet) {
            $head .= '  '.$styles->dim($group->checkId);
        }

        $lines[] = $head;

        $preferred = $group->preferredUpgrade();

        if ($preferred !== null) {
            $lines[] = '  '.$styles->wrap('upgrade', 'fg=green').' → '.$this->escape($preferred)
                .' '.$styles->dim('(compatible release)');
        } elseif (($fixed = $group->advisoryFixedVersions()) !== [] && ! $verbose) {
            $lines[] = '  '.$styles->dim('advisory fixes: '.$this->escape(implode(', ', $fixed)));
        }

        $summary = $group->packageRemediationSummary();

        if ($summary !== null && $preferred === null && ! $verbose) {
            $lines[] = '  '.$this->escape($this->truncate($summary, 96));
        }

        $belowInGroup = 0;

        foreach ($group->findings as $finding) {
            if ($this->organize->tier($finding, $reportOn) === FindingDisplayTier::BelowThreshold) {
                $belowInGroup++;
            }
        }

        if (! $quiet && ! $verbose && $belowInGroup > 0) {
            $lines[] = '  '.$styles->dim('+'.$belowInGroup.' lower-severity '.($belowInGroup === 1 ? 'advisory' : 'advisories').' in this package');
        }

        if ($verbose) {
            foreach ($this->sortedFindings($group->findings) as $finding) {
                $lines = [...$lines, ...$this->advisoryDetail($finding, $styles)];
            }
        } elseif ($quiet) {
            foreach ($group->findings as $finding) {
                $tier = $this->organize->tier($finding, $reportOn);

                if ($tier !== FindingDisplayTier::Actionable && $tier !== FindingDisplayTier::Prominent) {
                    continue;
                }

                $lines = [...$lines, ...$this->quietAdvisoryHint($finding, $styles)];
            }
        }

        $lines[] = '';

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function prominentFinding(Finding $finding, AnsiText $styles, bool $verbose): array
    {
        $lines = [];
        $version = $finding->resource->version === null ? '' : '@'.$this->escape($finding->resource->version);
        $lines[] = $styles->severity($finding->severity->value).'  '.$this->escape($finding->title);
        $lines[] = '  '.$this->escape($finding->resource->name).$version.'  '.$styles->dim($finding->checkId);

        if ($finding->remediation?->summary !== null) {
            $lines[] = '  '.$this->escape($this->truncate($finding->remediation->summary, 96));
        }

        if ($verbose) {
            $lines = [...$lines, ...$this->advisoryDetail($finding, $styles)];
        }

        $lines[] = '';

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function quietAdvisoryHint(Finding $finding, AnsiText $styles): array
    {
        $parts = [];

        if ($finding->evidence->advisoryId !== null) {
            $parts[] = $this->escape($finding->evidence->advisoryId);
        }

        if ($finding->source->url !== null) {
            $parts[] = $this->escape($this->truncate($finding->source->url, 72));
        }

        if ($parts === []) {
            return [];
        }

        return ['  '.implode('  ', $parts)];
    }

    /**
     * @return list<string>
     */
    private function advisoryDetail(Finding $finding, AnsiText $styles): array
    {
        $lines = ['  '.$styles->dim($finding->id)];
        $lines[] = '  '.$this->escape($finding->title);

        if ($finding->evidence->advisoryId !== null) {
            $lines[] = '  advisory '.$this->escape($finding->evidence->advisoryId);
        }

        if ($finding->evidence->affectedVersions !== null) {
            $lines[] = '  affected '.$this->escape($this->truncate($finding->evidence->affectedVersions, 80));
        }

        if ($finding->source->url !== null) {
            $lines[] = '  '.$this->escape($finding->source->url);
        }

        if ($finding->remediation !== null) {
            if ($finding->remediation->fixedVersions !== []) {
                $lines[] = '  advisory fix '.$this->escape(implode(', ', $finding->remediation->fixedVersions));
            }

            if ($finding->remediation->preferredVersion !== null) {
                $lines[] = '  preferred '.$this->escape($finding->remediation->preferredVersion);
            }

            if ($finding->remediation->summary !== null) {
                $lines[] = '  '.$this->escape($finding->remediation->summary);
            }
        }

        return $lines;
    }

    private function checkLine(ReportedCheck $check, Report $report, AnsiText $styles, bool $verbose): string
    {
        $parts = [
            $this->escape($check->id),
            $styles->state($check->state->value),
        ];

        if (! $check->coverageComplete) {
            $parts[] = $styles->wrap('coverage incomplete', 'fg=yellow');
        }

        $age = $this->cacheAge($check, $report->generatedAt);

        if ($age !== null) {
            $parts[] = 'cache age '.$age;
        }

        if ($check->state === ReportState::Fresh && $check->lastAttemptAt !== null) {
            $parts[] = 'ran '.$check->lastAttemptAt->format('H:i').' UTC';
        }

        $line = implode(' · ', $parts);

        if ($verbose) {
            foreach ($check->diagnostics as $diagnostic) {
                $line .= "\n  ".$this->diagnosticLine($diagnostic, $verbose);
            }
        } elseif ($check->diagnostics !== []) {
            $first = $check->diagnostics[0];
            $line .= "\n  ".$this->diagnosticLine($first, false);
        }

        return $line;
    }

    private function diagnosticLine(Diagnostic $diagnostic, bool $verbose): string
    {
        $line = $this->escape($diagnostic->code).': '.$this->escape($diagnostic->message);

        if ($verbose && $diagnostic->verboseDetail !== null) {
            $line .= "\n    ".$this->escape($diagnostic->verboseDetail);
        }

        return $line;
    }

    private function summaryLine(Report $report, AnsiText $styles, bool $quiet): string
    {
        $summary = $report->summary;
        $blocking = $summary->blocking;
        $threshold = $report->policy->reportOn->value;

        if ($quiet && $blocking === 0 && $summary->incomplete === 0 && ! $this->hasAttentionChecks($report, true)) {
            return 'OK — no reportable findings at '.$threshold.'+';
        }

        $parts = [];

        if ($blocking > 0) {
            $parts[] = $blocking.' blocking';
        }

        $reportable = $this->reportableFindingCount($report, $quiet);

        if ($reportable > 0) {
            $parts[] = $reportable.' shown at '.$threshold.'+';
        } elseif (! $quiet) {
            $parts[] = 'clean at '.$threshold.'+';
        }

        if (! $quiet) {
            $parts[] = $summary->executed.' run';
            $parts[] = $summary->cached.' cached';

            if ($summary->incomplete > 0) {
                $parts[] = $styles->wrap($summary->incomplete.' incomplete', 'fg=yellow');
            }
        } elseif ($summary->incomplete > 0) {
            $parts[] = $summary->incomplete.' incomplete';
        }

        $parts[] = 'exit '.$report->policy->exitCode;

        return implode(' · ', $parts);
    }

    private function hasAttentionChecks(Report $report, bool $quiet): bool
    {
        foreach ($report->checks as $check) {
            if ($this->organize->checkNeedsAttention($check, $quiet)) {
                return true;
            }
        }

        return false;
    }

    private function reportableFindingCount(Report $report, bool $quiet): int
    {
        $count = 0;

        foreach ($report->findings as $finding) {
            $tier = $this->organize->tier($finding, $report->policy->reportOn);

            if ($quiet) {
                if ($tier === FindingDisplayTier::Actionable || $tier === FindingDisplayTier::Prominent) {
                    $count++;
                }

                continue;
            }

            if ($tier !== FindingDisplayTier::BelowThreshold) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function severityCountText(array $counts, AnsiText $styles): string
    {
        $parts = [];

        foreach (['critical', 'high', 'medium', 'low', 'info', 'unknown'] as $severity) {
            if (! isset($counts[$severity])) {
                continue;
            }

            $parts[] = $styles->severity($severity).'×'.$counts[$severity];
        }

        return implode(' ', $parts);
    }

    /**
     * @param  list<Finding>  $findings
     * @return list<Finding>
     */
    private function sortedFindings(array $findings): array
    {
        $sorted = $findings;

        usort($sorted, function (Finding $left, Finding $right): int {
            $leftRank = $left->severity->rank() ?? -1;
            $rightRank = $right->severity->rank() ?? -1;
            $bySeverity = $rightRank <=> $leftRank;

            if ($bySeverity !== 0) {
                return $bySeverity;
            }

            $leftId = $left->evidence->advisoryId ?? $left->id;
            $rightId = $right->evidence->advisoryId ?? $right->id;

            return $leftId <=> $rightId;
        });

        return $sorted;
    }

    private function cacheAge(ReportedCheck $check, DateTimeImmutable $generatedAt): ?string
    {
        if ($check->state !== ReportState::Cached && $check->state !== ReportState::Stale) {
            return null;
        }

        $reference = $check->lastSuccessAt ?? $check->lastAttemptAt;

        if ($reference === null) {
            return null;
        }

        $seconds = $generatedAt->getTimestamp() - $reference->getTimestamp();

        return FormatElapsedSeconds::format($seconds);
    }

    private function formatLine(string $line): string
    {
        if ($line === '') {
            return '';
        }

        $chunks = explode("\n", $line);
        $formatted = [];

        foreach ($chunks as $chunk) {
            $formatted[] = rtrim($this->formatter->format($chunk) ?? '');
        }

        return implode("\n", $formatted);
    }

    private function escape(string $text): string
    {
        return OutputFormatter::escape($text);
    }

    private function truncate(string $text, int $max): string
    {
        if (strlen($text) <= $max) {
            return $text;
        }

        return substr($text, 0, $max - 1).'…';
    }
}
