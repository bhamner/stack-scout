<?php

declare(strict_types=1);

namespace StackScout\Console;

use DateTimeImmutable;
use StackScout\Console\Presentation\DirectDependencyGroup;
use StackScout\Console\Presentation\EcosystemPresentationLabel;
use StackScout\Console\Presentation\FindingDisplayTier;
use StackScout\Console\Presentation\FormatElapsedSeconds;
use StackScout\Console\Presentation\OrganizeReportFindings;
use StackScout\Console\Presentation\PackageVulnerabilityGroup;
use StackScout\Console\Presentation\TextPresentationOptions;
use StackScout\Engine\Diagnostic;
use StackScout\Engine\Report;
use StackScout\Engine\ReportedCheck;
use StackScout\Findings\Finding;
use StackScout\Findings\ReportState;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class RenderTextReport
{
    private readonly OrganizeReportFindings $organize;

    private readonly ConsoleMarkup $markup;

    public function __construct(private readonly bool $decorated = false, ?OrganizeReportFindings $organize = null)
    {
        $this->organize = $organize ?? new OrganizeReportFindings;
        $this->markup = new ConsoleMarkup(ConsoleFormatterFactory::create($decorated), $decorated);
    }

    public function render(
        Report $report,
        bool $quiet,
        bool $verbose = false,
        TextPresentationOptions $presentation = new TextPresentationOptions,
    ): string {
        $labels = new EcosystemPresentationLabel;
        $lines = [];
        $body = [];

        if ($report->checks === []) {
            $body[] = 'No checks are configured.';
        }

        if (! $quiet && $report->checks !== []) {
            $body[] = $this->markup->heading();
            $body[] = $this->markup->separator();
        }

        foreach ($this->organize->directDependencyGroups($report) as $group) {
            if (! $this->organize->groupShouldShow($group, $report, $verbose)) {
                continue;
            }

            $body = [...$body, ...$this->directDependencyGroup($group, $report, $labels, $quiet, $verbose, $presentation)];
        }

        foreach ($this->organize->prominentFindings($report) as $finding) {
            $body = [...$body, ...$this->prominentFinding($finding, $labels, $verbose)];
        }

        $below = $this->organize->belowThresholdCount($report);

        if (! $quiet && ! $verbose && $below > 0) {
            $body[] = $this->markup->tag('muted', $below.' '.($below === 1 ? 'advisory' : 'advisories').' below '.$report->policy->reportOn->value.' (omitted; see JSON or -v)');
        }

        $checkLines = [];

        foreach ($report->checks as $check) {
            if ($this->organize->checkNeedsAttention($check, $quiet)) {
                $checkLines[] = $this->checkLine($check, $report, $verbose);
            }
        }

        if ($checkLines !== []) {
            if (! $quiet && $body !== []) {
                $body[] = $this->markup->separator();
            }

            $body = [...$body, ...$checkLines];
        }

        if (! $quiet && ($body !== [] || $checkLines !== [])) {
            $body[] = $this->markup->separator();
        }

        $body[] = $this->summaryLine($report, $quiet);

        foreach ($body as $line) {
            $lines[] = $this->markup->formatLine($line);
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @return list<string>
     */
    private function directDependencyGroup(
        DirectDependencyGroup $group,
        Report $report,
        EcosystemPresentationLabel $labels,
        bool $quiet,
        bool $verbose,
        TextPresentationOptions $presentation,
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
        $lines[] = $this->markup->ecosystemPrefix($group->ecosystemLabel).' '.$this->markup->severityBadge($group->maxSeverity()->value);
        $lines[] = $this->markup->indent(2, $this->markup->tag('package', $group->directPackage));

        if ($group->directVersion !== null && $group->directVersion !== '') {
            $lines[] = $this->markup->indent(2, $this->markup->tag('muted', '@'.$group->directVersion));
        }

        if ($counts !== []) {
            $lines[] = $this->markup->indent(2, $this->severityCountText($counts));
        }

        if ($group->unattributed) {
            $lines[] = $this->markup->indent(2, $this->markup->tag('warning', 'unattributed transitive chain'));
        } elseif (! $quiet) {
            $lines[] = $this->markup->indent(2, $this->markup->tag('muted', $group->checkId));
        }

        $preferred = $group->preferredUpgradeOnDirect();

        if ($preferred !== null) {
            $lines[] = $this->markup->indent(2, $this->markup->tag('remediation', 'upgrade').' → '.$this->markup->tag('success', $preferred))
                .$this->plainSuffix(' (compatible on this package)');
        } elseif (($fixed = $group->advisoryFixedVersionsOnDirect()) !== [] && ! $verbose) {
            $lines[] = $this->markup->indent(2, $this->markup->tag('muted', 'advisory fixes: '.implode(', ', $fixed)));
        }

        if ($group->hasTransitiveContributions() && $preferred === null && ! $verbose && ! $quiet) {
            $count = $group->transitiveAdvisoryCount();
            $lines[] = $this->markup->indent(2, $this->markup->tag('muted', $count.' transitive '.($count === 1 ? 'advisory' : 'advisories')
                .'; lockfile update may help (see --transitive)'));
        }

        if ($presentation->showTransitive && ! $verbose) {
            foreach ($group->transitivePackages as $transitive) {
                if (! $this->transitivePackageVisible($transitive, $report, $quiet, $verbose)) {
                    continue;
                }

                $lines = [...$lines, ...$this->transitivePackageLines($transitive, $includeSeverity)];
            }
        }

        $belowInGroup = 0;

        foreach ($group->findings as $finding) {
            if ($this->organize->tier($finding, $reportOn) === FindingDisplayTier::BelowThreshold) {
                $belowInGroup++;
            }
        }

        if (! $quiet && ! $verbose && $belowInGroup > 0) {
            $lines[] = $this->markup->indent(2, $this->markup->tag('muted', '+'.$belowInGroup.' lower-severity '.($belowInGroup === 1 ? 'advisory' : 'advisories')));
        }

        if ($verbose) {
            foreach ($this->sortedFindings($group->findings) as $finding) {
                $lines = [...$lines, ...$this->advisoryDetail($finding)];
            }
        } elseif ($quiet) {
            foreach ($group->findings as $finding) {
                $tier = $this->organize->tier($finding, $reportOn);

                if ($tier !== FindingDisplayTier::Actionable && $tier !== FindingDisplayTier::Prominent) {
                    continue;
                }

                $lines = [...$lines, ...$this->quietAdvisoryHint($finding)];
            }
        }

        $lines[] = '';

        return $lines;
    }

    /**
     * @param  callable(Finding): bool  $includeSeverity
     * @return list<string>
     */
    private function transitivePackageLines(PackageVulnerabilityGroup $group, callable $includeSeverity): array
    {
        $counts = $group->severityCounts($includeSeverity);
        $lines = [
            $this->markup->indent(2, $this->markup->tag('muted', '↳').' '.$this->markup->severityBadge($group->maxSeverity()->value)),
            $this->markup->indent(4, $this->markup->tag('package', $group->package)),
        ];

        if ($group->version !== null && $group->version !== '') {
            $lines[] = $this->markup->indent(4, $this->markup->tag('muted', '@'.$group->version));
        }

        if ($counts !== []) {
            $lines[] = $this->markup->indent(4, $this->severityCountText($counts));
        }

        return $lines;
    }

    private function transitivePackageVisible(
        PackageVulnerabilityGroup $group,
        Report $report,
        bool $quiet,
        bool $verbose,
    ): bool {
        foreach ($group->findings as $finding) {
            $tier = $this->organize->tier($finding, $report->policy->reportOn);

            if ($quiet) {
                if ($tier === FindingDisplayTier::Actionable || $tier === FindingDisplayTier::Prominent) {
                    return true;
                }

                continue;
            }

            if ($verbose || $tier !== FindingDisplayTier::BelowThreshold) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function prominentFinding(Finding $finding, EcosystemPresentationLabel $labels, bool $verbose): array
    {
        $lines = [];
        $label = $labels->forFinding($finding);
        $lines[] = $this->markup->ecosystemPrefix($label).' '.$this->markup->severityBadge($finding->severity->value);
        $lines[] = $this->markup->indent(2, $this->markup->tag('package', $finding->title));
        $lines[] = $this->markup->indent(2, $this->markup->tag('package', $finding->resource->name)
            .($finding->resource->version === null ? '' : ' '.$this->markup->tag('muted', '@'.$finding->resource->version)));
        $lines[] = $this->markup->indent(2, $this->markup->tag('muted', $finding->checkId));

        if ($finding->remediation?->summary !== null) {
            $lines[] = $this->markup->indent(2, $this->markup->tag('muted', $this->truncate($finding->remediation->summary, 96)));
        }

        if ($verbose) {
            $lines = [...$lines, ...$this->advisoryDetail($finding)];
        }

        $lines[] = '';

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function quietAdvisoryHint(Finding $finding): array
    {
        $parts = [];

        if ($finding->evidence->advisoryId !== null) {
            $parts[] = $finding->evidence->advisoryId;
        }

        if ($finding->source->url !== null) {
            $parts[] = $this->truncate($finding->source->url, 72);
        }

        if ($parts === []) {
            return [];
        }

        return [$this->markup->indent(2, $this->markup->tag('muted', implode('  ', $parts)))];
    }

    /**
     * @return list<string>
     */
    private function advisoryDetail(Finding $finding): array
    {
        $lines = [$this->markup->indent(2, $this->markup->tag('muted', $finding->id))];

        if ($finding->evidence->advisoryId !== null) {
            $lines[] = $this->markup->indent(2, 'advisory '.$this->escapePlain($finding->evidence->advisoryId));
        }

        if ($finding->evidence->affectedVersions !== null) {
            $lines[] = $this->markup->indent(2, 'affected '.$this->escapePlain($this->truncate($finding->evidence->affectedVersions, 80)));
        }

        if ($finding->source->url !== null) {
            $lines[] = $this->markup->indent(2, $this->escapePlain($finding->source->url));
        }

        if ($finding->remediation !== null) {
            if ($finding->remediation->fixedVersions !== []) {
                $lines[] = $this->markup->indent(2, 'advisory fix '.$this->escapePlain(implode(', ', $finding->remediation->fixedVersions)));
            }

            if ($finding->remediation->preferredVersion !== null) {
                $lines[] = $this->markup->indent(2, 'preferred '.$this->markup->tag('success', $finding->remediation->preferredVersion));
            }

            if ($finding->remediation->summary !== null) {
                $lines[] = $this->markup->indent(2, $this->escapePlain($finding->remediation->summary));
            }
        }

        return $lines;
    }

    private function checkLine(ReportedCheck $check, Report $report, bool $verbose): string
    {
        $state = $this->markup->tag(match ($check->state) {
            ReportState::Fresh => 'check-fresh',
            ReportState::Cached => 'check-cached',
            ReportState::Stale => 'check-stale',
            ReportState::Unavailable, ReportState::NotChecked => 'check-failed',
            default => 'muted',
        }, $this->stateLabel($check->state));

        $parts = [$this->markup->tag('package', $check->id), $state];

        if (! $check->coverageComplete) {
            $parts[] = $this->markup->tag('warning', 'coverage incomplete');
        }

        $age = $this->cacheAge($check, $report->generatedAt);

        if ($check->state === ReportState::Cached || $check->state === ReportState::Stale) {
            $parts[] = $this->markup->tag('muted', 'cached'.($age === null ? '' : ' · age '.$age));
        }

        if ($check->state === ReportState::Fresh) {
            $ran = $check->lastAttemptAt === null ? '' : $check->lastAttemptAt->format('H:i').' UTC';
            $parts[] = $this->markup->tag('check-fresh', 'fresh run'.($ran === '' ? '' : ' '.$ran));
        }

        $line = $this->markup->indent(2, implode('  ', $parts));

        if ($verbose) {
            foreach ($check->diagnostics as $diagnostic) {
                $line .= "\n".$this->diagnosticLine($diagnostic, $verbose);
            }
        } elseif ($check->diagnostics !== []) {
            $line .= "\n".$this->diagnosticLine($check->diagnostics[0], false);
        }

        return $line;
    }

    private function stateLabel(ReportState $state): string
    {
        return match ($state) {
            ReportState::Fresh => 'fresh',
            ReportState::Cached => 'cached',
            ReportState::Stale => 'stale',
            ReportState::Unavailable => 'unavailable',
            ReportState::NotChecked => 'not checked',
            ReportState::Skipped => 'skipped',
        };
    }

    private function diagnosticLine(Diagnostic $diagnostic, bool $verbose): string
    {
        $line = $this->markup->indent(4, $this->escapePlain($diagnostic->code).': '.$this->escapePlain($diagnostic->message));

        if ($verbose && $diagnostic->verboseDetail !== null) {
            $line .= "\n".$this->markup->indent(6, $this->escapePlain($diagnostic->verboseDetail));
        }

        return $line;
    }

    private function summaryLine(Report $report, bool $quiet): string
    {
        $summary = $report->summary;
        $blocking = $summary->blocking;
        $threshold = $report->policy->reportOn->value;
        $exit = $report->policy->exitCode;

        if ($quiet && $blocking === 0 && $summary->incomplete === 0 && ! $this->hasAttentionChecks($report, true)) {
            return $this->markup->tag('success', 'OK').' — no reportable findings at '.$threshold.'+';
        }

        $parts = [];

        if ($blocking > 0) {
            $parts[] = $this->markup->tag('danger', $blocking.' blocking');
        }

        $reportable = $this->reportableFindingCount($report, $quiet);

        if ($reportable > 0) {
            $parts[] = $reportable.' shown at '.$threshold.'+';
        } elseif (! $quiet) {
            $parts[] = $this->markup->tag('success', 'clean at '.$threshold.'+');
        }

        if (! $quiet) {
            $parts[] = $summary->executed.' run';
            $parts[] = $summary->cached.' cached';

            if ($duration = $this->reportDuration($report)) {
                $parts[] = $this->markup->tag('muted', 'in '.$duration);
            }

            if ($summary->incomplete > 0) {
                $parts[] = $this->markup->tag('warning', $summary->incomplete.' incomplete');
            }
        } elseif ($summary->incomplete > 0) {
            $parts[] = $summary->incomplete.' incomplete';
        }

        $exitStyle = match (true) {
            $exit === 0 => 'success',
            $exit === 1 => 'danger',
            default => 'warning',
        };
        $parts[] = $this->markup->tag($exitStyle, 'exit '.$exit);

        return $this->markup->indent(0, implode('  ·  ', $parts));
    }

    private function plainSuffix(string $suffix): string
    {
        if (! $this->decorated) {
            return $suffix;
        }

        return $this->markup->tag('muted', $suffix);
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
    private function severityCountText(array $counts): string
    {
        $parts = [];

        foreach (['critical', 'high', 'medium', 'low', 'info', 'unknown'] as $severity) {
            if (! isset($counts[$severity])) {
                continue;
            }

            $parts[] = $this->markup->severityCount($severity, $counts[$severity]);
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

    private function reportDuration(Report $report): ?string
    {
        if ($report->summary->executed === 0) {
            return null;
        }

        $earliest = null;

        foreach ($report->checks as $check) {
            if ($check->lastAttemptAt === null) {
                continue;
            }

            $earliest = $earliest === null || $check->lastAttemptAt < $earliest
                ? $check->lastAttemptAt
                : $earliest;
        }

        if ($earliest === null) {
            return null;
        }

        $seconds = $report->generatedAt->getTimestamp() - $earliest->getTimestamp();

        return FormatElapsedSeconds::format(max(0, $seconds));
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

    private function escapePlain(string $text): string
    {
        if (! $this->decorated) {
            return $text;
        }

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
