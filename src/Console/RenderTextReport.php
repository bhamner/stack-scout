<?php

declare(strict_types=1);

namespace StackScout\Console;

use DateTimeImmutable;
use StackScout\Console\Presentation\AlignMarkupLine;
use StackScout\Console\Presentation\CheckScanTitle;
use StackScout\Console\Presentation\CountUniqueFindings;
use StackScout\Console\Presentation\DirectDependencyGroup;
use StackScout\Console\Presentation\EcosystemPresentationLabel;
use StackScout\Console\Presentation\FindingDisplayTier;
use StackScout\Console\Presentation\FormatElapsedSeconds;
use StackScout\Console\Presentation\OrganizeReportFindings;
use StackScout\Console\Presentation\PackageVulnerabilityGroup;
use StackScout\Console\Presentation\ResolveContentWidth;
use StackScout\Console\Presentation\TextPresentationOptions;
use StackScout\Engine\Diagnostic;
use StackScout\Engine\Report;
use StackScout\Engine\ReportedCheck;
use StackScout\Findings\Category;
use StackScout\Findings\Finding;
use StackScout\Findings\Observation;
use StackScout\Findings\ReportState;
use StackScout\Findings\ResourceType;
use StackScout\Findings\Severity;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class RenderTextReport
{
    private readonly OrganizeReportFindings $organize;

    private readonly ConsoleMarkup $markup;

    private readonly int $contentWidth;

    public function __construct(
        private readonly bool $decorated = false,
        ?int $terminalWidth = null,
        ?OrganizeReportFindings $organize = null,
    ) {
        $this->organize = $organize ?? new OrganizeReportFindings;
        $this->markup = new ConsoleMarkup(ConsoleFormatterFactory::create($decorated), $decorated);
        $this->contentWidth = ResolveContentWidth::fromTerminal($terminalWidth);
    }

    public function render(
        Report $report,
        bool $quiet,
        bool $verbose = false,
        TextPresentationOptions $presentation = new TextPresentationOptions,
    ): string {
        if ($report->checks === [] && $report->findings === []) {
            return $this->formatLines(['No checks are configured.']);
        }

        $raw = $quiet
            ? $this->renderQuiet($report, $verbose, $presentation)
            : $this->renderDefault($report, $verbose, $presentation);

        return $this->formatLines($raw);
    }

    /**
     * @return list<string>
     */
    private function renderDefault(Report $report, bool $verbose, TextPresentationOptions $presentation): array
    {
        $lines = [
            $this->markup->heading(),
            $this->markup->separator($this->contentWidth),
            '',
        ];

        foreach ($this->scanLines($report, $verbose, false) as $scanLine) {
            $lines[] = $scanLine;
        }

        $integrations = $this->integrationLines($report);

        if ($integrations !== []) {
            $lines[] = '';
            $lines = [...$lines, ...$integrations];
        }

        if ($report->checks !== []) {
            $lines[] = '';
            $lines[] = '';
        }

        [$attentionGroups, $unclassifiedGroups] = $this->partitionDirectGroups($report, $verbose);
        $prominent = $this->organize->prominentFindings($report);
        $hasAttention = $attentionGroups !== [] || $prominent !== [];

        if ($hasAttention) {
            $lines[] = $this->markup->sectionTitle('REQUIRES ATTENTION');
            $lines[] = '';

            foreach ($attentionGroups as $group) {
                $lines = [...$lines, ...$this->attentionGroupLines($group, $report, $verbose, $presentation)];
            }

            foreach ($prominent as $finding) {
                $lines = [...$lines, ...$this->prominentFindingLines($finding, $verbose)];
            }
        }

        if ($unclassifiedGroups !== []) {
            if ($hasAttention) {
                $lines[] = '';
                $lines[] = $this->markup->separator($this->contentWidth);
                $lines[] = '';
            }

            $lines[] = $this->markup->sectionTitle('UNCLASSIFIED SEVERITY');
            $lines[] = '';

            foreach ($unclassifiedGroups as $group) {
                $lines[] = $this->unclassifiedGroupLine($group, $report, $verbose);
            }

            $lines[] = '';
        }

        $lines[] = '';
        $lines[] = $this->markup->separator($this->contentWidth);
        $lines[] = '';

        return [...$lines, ...$this->footerLines($report, $verbose, $presentation, false)];
    }

    /**
     * @return list<string>
     */
    private function renderQuiet(Report $report, bool $verbose, TextPresentationOptions $presentation): array
    {
        $lines = [];

        foreach ($this->scanLines($report, $verbose, true) as $scanLine) {
            $lines[] = $scanLine;
        }

        $quietIntegration = $this->integrationQuietLine($report);

        if ($quietIntegration !== null) {
            $lines[] = $quietIntegration;
        }

        if ($lines !== []) {
            $lines[] = '';
        }

        [$attentionGroups, $unclassifiedGroups] = $this->partitionDirectGroups($report, $verbose, true);
        $prominent = array_filter(
            $this->organize->prominentFindings($report),
            fn (Finding $finding): bool => $this->isQuietActionable($finding, $report),
        );

        foreach ($attentionGroups as $group) {
            $lines = [...$lines, ...$this->attentionGroupLines($group, $report, $verbose, $presentation, true)];
        }

        foreach ($unclassifiedGroups as $group) {
            $lines[] = $this->unclassifiedGroupLine($group, $report, $verbose);
            $lines[] = '';
        }

        foreach ($prominent as $finding) {
            $lines = [...$lines, ...$this->prominentFindingLines($finding, $verbose, true)];
        }

        if ($lines === []) {
            $summary = $report->summary;

            if ($summary->blocking === 0 && $summary->incomplete === 0) {
                return [$this->markup->tag('success', 'OK').' — no reportable findings at '.$report->policy->reportOn->value.'+'];
            }
        }

        return [...$lines, ...$this->footerLines($report, $verbose, $presentation, true)];
    }

    /**
     * @return array{0: list<DirectDependencyGroup>, 1: list<DirectDependencyGroup>}
     */
    private function partitionDirectGroups(Report $report, bool $verbose, bool $quiet = false): array
    {
        $attention = [];
        $unclassified = [];

        foreach ($this->organize->directDependencyGroups($report) as $group) {
            if (! $this->organize->groupShouldShow($group, $report, $verbose)) {
                continue;
            }

            if ($quiet && ! $this->groupHasQuietActionable($group, $report)) {
                continue;
            }

            $isReportable = fn (Finding $finding): bool => $this->findingIsReportable($finding, $report, $verbose, $quiet);

            if ($group->hasOnlyUnknownReportable($isReportable)) {
                $unclassified[] = $group;

                continue;
            }

            $attention[] = $group;
        }

        usort($attention, fn (DirectDependencyGroup $left, DirectDependencyGroup $right): int => $this->compareGroups($left, $right));
        usort($unclassified, fn (DirectDependencyGroup $left, DirectDependencyGroup $right): int => $left->directPackage <=> $right->directPackage);

        return [$attention, $unclassified];
    }

    private function compareGroups(DirectDependencyGroup $left, DirectDependencyGroup $right): int
    {
        $bySeverity = $right->sortKey() <=> $left->sortKey();

        if ($bySeverity !== 0) {
            return $bySeverity;
        }

        return $left->directPackage <=> $right->directPackage;
    }

    /**
     * @return list<string>
     */
    private function scanLines(Report $report, bool $verbose, bool $quiet): array
    {
        $lines = [];

        foreach ($report->checks as $check) {
            if ($quiet && $check->id !== 'lifecycle.models' && ! $this->organize->checkNeedsAttention($check, true)) {
                continue;
            }

            $lines[] = $this->scanLine($check, $report, $verbose);
        }

        return $lines;
    }

    private function scanLine(ReportedCheck $check, Report $report, bool $verbose): string
    {
        if ($check->id === 'lifecycle.models') {
            return $this->lifecycleScanLine($check, $report, $verbose);
        }

        $title = CheckScanTitle::forCheckId($check->id);
        $failed = $this->scanFailed($check);
        $icon = $failed ? $this->markup->scanFailedIcon() : $this->markup->scanOkIcon();
        $left = $icon.' '.$title;
        $right = $this->scanStatusLabel($check, $report);
        $line = AlignMarkupLine::pair($left, $right, $this->contentWidth);

        if ($verbose) {
            foreach ($check->diagnostics as $diagnostic) {
                $line .= "\n".$this->diagnosticLine($diagnostic, true);
            }
        } elseif ($check->diagnostics !== []) {
            $line .= "\n".$this->diagnosticLine($check->diagnostics[0], false);
        }

        if (! $check->coverageComplete) {
            $line .= "\n".$this->markup->indent(2, $this->markup->tag('warning', 'coverage incomplete'));
        }

        return $line;
    }

    private function scanFailed(ReportedCheck $check): bool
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

        return false;
    }

    private function lifecycleScanLine(ReportedCheck $check, Report $report, bool $verbose): string
    {
        $outcome = $this->lifecycleOutcome($check);
        $icon = match ($outcome) {
            'checked' => $this->markup->scanOkIcon(),
            'unavailable' => $this->markup->scanFailedIcon(),
            default => $this->markup->tag('muted', '–'),
        };
        $left = $icon.' '.CheckScanTitle::forCheckId($check->id);
        $line = AlignMarkupLine::pair($left, $this->lifecycleStatus($check, $report, $outcome), $this->contentWidth);

        if ($verbose) {
            foreach ($check->diagnostics as $diagnostic) {
                $line .= "\n".$this->diagnosticLine($diagnostic, true);
            }
        } else {
            foreach ($check->diagnostics as $diagnostic) {
                if (in_array($diagnostic->code, ['ai_sdk_absent', 'model_unconfigured'], true)) {
                    continue;
                }

                $line .= "\n".$this->diagnosticLine($diagnostic, false);
            }
        }

        if (! $check->coverageComplete && $outcome !== 'disabled') {
            $line .= "\n".$this->markup->indent(2, $this->markup->tag('warning', 'coverage incomplete'));
        }

        return $line;
    }

    private function lifecycleOutcome(ReportedCheck $check): string
    {
        $codes = [];

        foreach ($check->diagnostics as $diagnostic) {
            $codes[$diagnostic->code] = true;
        }

        if ($check->state === ReportState::Skipped && isset($codes['disabled'])) {
            return 'disabled';
        }

        if ($check->state === ReportState::Unavailable || $check->state === ReportState::NotChecked) {
            return 'unavailable';
        }

        if (isset($codes['credentials_missing'])) {
            return 'credentials';
        }

        if (isset($codes['lifecycle_source_unavailable']) && $check->observations === []) {
            return 'unavailable';
        }

        if (isset($codes['model_unconfigured']) && $check->observations === []) {
            return 'unconfigured';
        }

        if (isset($codes['ai_sdk_absent'])) {
            return 'absent';
        }

        return 'checked';
    }

    private function lifecycleStatus(ReportedCheck $check, Report $report, string $outcome): string
    {
        $label = match ($outcome) {
            'disabled' => 'Disabled',
            'unavailable' => 'Unavailable',
            'credentials' => 'Credentials missing',
            'unconfigured' => 'Unconfigured',
            'absent' => 'No AI SDK',
            default => 'Checked',
        };

        if (! in_array($check->state, [ReportState::Fresh, ReportState::Cached, ReportState::Stale], true)) {
            return $this->markup->tag($outcome === 'unavailable' ? 'check-failed' : 'muted', $label);
        }

        $freshness = match ($check->state) {
            ReportState::Fresh => 'Fresh',
            ReportState::Cached => 'Cached',
            default => 'Stale',
        };
        $age = $this->referenceAgeSeconds($check, $report->generatedAt);
        $ago = $age === null ? '' : ' · '.FormatElapsedSeconds::formatAgo($age);
        $style = $outcome === 'checked' && $check->state === ReportState::Fresh ? 'success' : 'muted';

        return $this->markup->tag($style, $label.' · '.$freshness.$ago);
    }

    private function scanStatusLabel(ReportedCheck $check, Report $report): string
    {
        $ageSeconds = $this->referenceAgeSeconds($check, $report->generatedAt);
        $ago = $ageSeconds === null ? '' : FormatElapsedSeconds::formatAgo($ageSeconds);

        $suffix = $ago === '' ? '' : ' · '.$ago;

        return match ($check->state) {
            ReportState::Unavailable => $this->markup->tag('check-failed', 'Unavailable'),
            ReportState::NotChecked => $this->markup->tag('check-failed', 'Not checked'),
            ReportState::Skipped => $this->markup->tag('muted', 'Skipped'),
            ReportState::Fresh => $this->markup->tag('success', 'Fresh'.$suffix),
            ReportState::Cached => $this->markup->tag('muted', 'Cached'.$suffix),
            ReportState::Stale => $this->markup->tag('muted', 'Stale'.$suffix),
        };
    }

    private function referenceAgeSeconds(ReportedCheck $check, DateTimeImmutable $generatedAt): ?int
    {
        $reference = match ($check->state) {
            ReportState::Fresh, ReportState::Cached, ReportState::Stale => $check->lastSuccessAt ?? $check->lastAttemptAt,
            default => null,
        };

        if ($reference === null) {
            return null;
        }

        return max(0, $generatedAt->getTimestamp() - $reference->getTimestamp());
    }

    /**
     * @return list<string>
     */
    private function attentionGroupLines(
        DirectDependencyGroup $group,
        Report $report,
        bool $verbose,
        TextPresentationOptions $presentation,
        bool $quiet = false,
    ): array {
        $lines = [];
        $includeSeverity = fn (Finding $finding): bool => $this->findingCountsInSummary($finding, $report, $quiet, $verbose);
        $max = $group->maxKnownSeverity();
        $left = $this->markup->ecosystemPrefix($group->ecosystemLabel).' '.$this->markup->tag('package', $group->directPackage);
        $right = $max === Severity::Unknown ? '' : $this->markup->severityBadge($max->value);
        $lines[] = AlignMarkupLine::pair($left, $right, $this->contentWidth);

        if ($group->directVersion !== null && $group->directVersion !== '') {
            $lines[] = $this->markup->indent(2, $this->markup->tag('muted', 'Installed: '.$group->directVersion));
        }

        $preferred = $group->preferredUpgradeOnDirect();

        if ($preferred !== null && $max !== Severity::Unknown) {
            $lines[] = $this->markup->indent(
                2,
                $this->markup->tag('muted', ucfirst($max->value).' fix candidate:').' '.$this->markup->tag('success', $preferred),
            );
        } elseif ($verbose && ($fixed = $group->advisoryFixedVersionsOnDirect()) !== []) {
            $lines[] = $this->markup->indent(2, $this->markup->tag('muted', 'Advisory fixes: '.implode(', ', $fixed)));
        }

        $summary = $this->groupSeveritySummary($group, $report, $includeSeverity);

        if ($summary !== '') {
            $lines[] = $this->markup->indent(2, $summary);
        }

        if ($group->unattributed) {
            $lines[] = $this->markup->indent(2, $this->markup->tag('warning', 'unattributed transitive chain'));
        }

        if ($presentation->showTransitive && ! $verbose) {
            foreach ($group->transitivePackages as $transitive) {
                if (! $this->transitivePackageVisible($transitive, $report, $quiet, $verbose)) {
                    continue;
                }

                $lines = [...$lines, ...$this->transitivePackageLines($transitive, $includeSeverity)];
            }
        }

        if ($verbose) {
            foreach ($this->sortedFindings($group->findings) as $finding) {
                $lines = [...$lines, ...$this->advisoryDetail($finding)];
            }
        } elseif ($quiet) {
            foreach ($group->findings as $finding) {
                if (! $this->isQuietActionable($finding, $report)) {
                    continue;
                }

                $lines = [...$lines, ...$this->quietAdvisoryHint($finding)];
            }
        }

        $lines[] = '';

        return $lines;
    }

    private function unclassifiedGroupLine(DirectDependencyGroup $group, Report $report, bool $verbose): string
    {
        $isReportable = fn (Finding $finding): bool => $this->findingIsReportable($finding, $report, $verbose, false);
        $count = $group->unknownReportableCount($isReportable);
        $left = $this->markup->ecosystemPrefix($group->ecosystemLabel).' '.$this->markup->tag('package', $group->directPackage);
        $right = $this->markup->tag('muted', $count.' unknown');

        return AlignMarkupLine::pair($left, $right, $this->contentWidth);
    }

    /**
     * @param  callable(Finding): bool  $includeSeverity
     * @return list<string>
     */
    private function transitivePackageLines(PackageVulnerabilityGroup $group, callable $includeSeverity): array
    {
        $max = $group->maxKnownSeverity();
        $left = $this->markup->indent(2, $this->markup->tag('muted', '↳').' '.$this->markup->tag('package', $group->package));
        $right = $max === Severity::Unknown ? '' : $this->markup->severityBadge($max->value);
        $lines = [AlignMarkupLine::pair($left, $right, $this->contentWidth - 2)];

        if ($group->version !== null && $group->version !== '') {
            $lines[] = $this->markup->indent(4, $this->markup->tag('muted', 'Installed: '.$group->version));
        }

        $summary = $this->packageSeveritySummary($group->severityCounts($includeSeverity), 0);

        if ($summary !== '') {
            $lines[] = $this->markup->indent(4, $summary);
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function prominentFindingLines(Finding $finding, bool $verbose, bool $quiet = false): array
    {
        if ($finding->resource->type === ResourceType::Model) {
            return $this->modelFindingLines($finding, $verbose, $quiet);
        }

        $labels = new EcosystemPresentationLabel;
        $label = $labels->forFinding($finding);
        $left = $this->markup->ecosystemPrefix($label).' '.$this->markup->tag('package', $finding->resource->name);
        $right = $this->markup->severityBadge($finding->severity->value);
        $lines = [AlignMarkupLine::pair($left, $right, $this->contentWidth)];

        if ($finding->resource->version !== null && $finding->resource->version !== '') {
            $lines[] = $this->markup->indent(2, $this->markup->tag('muted', 'Installed: '.$finding->resource->version));
        }

        if ($finding->title !== '' && $finding->title !== $finding->resource->name) {
            $lines[] = $this->markup->indent(2, $this->escapePlain($finding->title));
        }

        if ($finding->remediation?->summary !== null) {
            $lines[] = $this->markup->indent(2, $this->markup->tag('muted', $this->truncate($finding->remediation->summary, 96)));
        }

        if ($verbose) {
            $lines = [...$lines, ...$this->advisoryDetail($finding)];
        } elseif ($quiet) {
            $lines = [...$lines, ...$this->quietAdvisoryHint($finding)];
        }

        $lines[] = '';

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function footerLines(Report $report, bool $verbose, TextPresentationOptions $presentation, bool $quiet): array
    {
        $summary = $report->summary;
        $exit = $report->policy->exitCode;
        $lines = [];

        $blockingText = $this->countPhrase($summary->blocking, 'blocking finding', 'blocking findings');
        $blockingStyled = $summary->blocking > 0
            ? $blockingText
            : $this->markup->tag('muted', $blockingText);
        $exitStyled = $this->markup->tag(match (true) {
            $exit === 0 => 'success',
            $exit === 1 => 'danger',
            default => 'warning',
        }, 'EXIT '.$exit);

        if ($quiet) {
            $parts = [];

            if ($summary->blocking > 0) {
                $parts[] = $blockingText;
            }

            if ($summary->incomplete > 0) {
                $parts[] = $summary->incomplete.' incomplete';
            }

            $parts[] = 'EXIT '.$exit;

            return [implode('  ·  ', $parts)];
        }

        $lines[] = AlignMarkupLine::pair($blockingStyled, $exitStyled, $this->contentWidth);

        $below = CountUniqueFindings::count(
            $report,
            fn (Finding $finding): bool => $this->organize->tier($finding, $report->policy->reportOn) === FindingDisplayTier::BelowThreshold,
        );

        if (! $verbose && $below > 0) {
            $lines[] = $this->markup->tag(
                'muted',
                $below.' lower-severity '.($below === 1 ? 'advisory' : 'advisories').' omitted',
            );
        }

        $lines[] = $this->markup->tag(
            'muted',
            $this->countPhrase($summary->cached, 'cached check', 'cached checks')
            .' · '.
            $this->countPhrase($summary->executed, 'scan executed', 'scans executed'),
        );

        if ($summary->incomplete > 0) {
            $lines[] = $this->markup->tag('warning', $this->countPhrase($summary->incomplete, 'incomplete check', 'incomplete checks'));
        }

        if (! $verbose && $this->hasDependencyFindings($report)) {
            $hint = $presentation->showTransitive
                ? 'Use --verbose for per-advisory detail.'
                : 'Use --transitive or --verbose for details.';
            $lines[] = $this->markup->tag('muted', $hint);
        }

        return $lines;
    }

    /**
     * @param  callable(Finding): bool  $includeSeverity
     */
    private function groupSeveritySummary(DirectDependencyGroup $group, Report $report, callable $includeSeverity): string
    {
        $below = 0;

        foreach ($group->findings as $finding) {
            if ($this->organize->tier($finding, $report->policy->reportOn) === FindingDisplayTier::BelowThreshold) {
                $below++;
            }
        }

        return $this->packageSeveritySummary($group->severityCounts($includeSeverity), $below);
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function packageSeveritySummary(array $counts, int $belowThreshold): string
    {
        $segments = [];

        foreach (['critical', 'high', 'medium', 'low', 'info', 'unknown'] as $severity) {
            if (! isset($counts[$severity])) {
                continue;
            }

            $segments[] = $counts[$severity].' '.$severity;
        }

        if ($belowThreshold > 0) {
            $segments[] = $belowThreshold.' lower severity';
        }

        if ($segments === []) {
            return '';
        }

        return $this->markup->tag('muted', implode(' · ', $segments));
    }

    private function findingIsReportable(Finding $finding, Report $report, bool $verbose, bool $quiet): bool
    {
        $tier = $this->organize->tier($finding, $report->policy->reportOn);

        if ($verbose) {
            return true;
        }

        if ($quiet) {
            return $tier === FindingDisplayTier::Actionable || $tier === FindingDisplayTier::Prominent;
        }

        return $tier !== FindingDisplayTier::BelowThreshold;
    }

    private function findingCountsInSummary(Finding $finding, Report $report, bool $quiet, bool $verbose): bool
    {
        return $this->findingIsReportable($finding, $report, $verbose, $quiet);
    }

    private function groupHasQuietActionable(DirectDependencyGroup $group, Report $report): bool
    {
        foreach ($group->findings as $finding) {
            if ($this->isQuietActionable($finding, $report)) {
                return true;
            }
        }

        return false;
    }

    private function isQuietActionable(Finding $finding, Report $report): bool
    {
        $tier = $this->organize->tier($finding, $report->policy->reportOn);

        return $tier === FindingDisplayTier::Actionable || $tier === FindingDisplayTier::Prominent;
    }

    private function transitivePackageVisible(
        PackageVulnerabilityGroup $group,
        Report $report,
        bool $quiet,
        bool $verbose,
    ): bool {
        foreach ($group->findings as $finding) {
            if ($this->findingIsReportable($finding, $report, $verbose, $quiet)) {
                return true;
            }
        }

        return false;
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

    private function diagnosticLine(Diagnostic $diagnostic, bool $verbose): string
    {
        if (! $verbose) {
            return $this->markup->indent(2, $this->escapePlain($this->diagnosticSummary($diagnostic)));
        }

        $line = $this->markup->indent(2, $this->escapePlain($diagnostic->code).': '.$this->escapePlain($diagnostic->message));

        if ($diagnostic->verboseDetail !== null) {
            $line .= "\n".$this->markup->indent(4, $this->escapePlain($diagnostic->verboseDetail));
        }

        return $line;
    }

    private function diagnosticSummary(Diagnostic $diagnostic): string
    {
        return match ($diagnostic->code) {
            'lifecycle_coverage_limited' => 'Coverage is the current OpenAI model list.',
            default => $diagnostic->message,
        };
    }

    private function hasDependencyFindings(Report $report): bool
    {
        foreach ($report->findings as $finding) {
            if ($finding->category === Category::Vulnerability || $finding->category === Category::AbandonedDependency) {
                return true;
            }
        }

        return false;
    }

    private function countPhrase(int $count, string $singular, string $plural): string
    {
        return $count.' '.($count === 1 ? $singular : $plural);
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

    /**
     * @return list<string>
     */
    private function integrationLines(Report $report): array
    {
        $findings = $this->integrationFindings($report);
        $infoModels = $this->infoModelFindings($report);
        $observations = $this->uncoveredObservations($report);
        $absent = $this->absentDiscoveryLine($report);

        if ($findings === [] && $infoModels === [] && $observations === [] && $absent === null) {
            return [];
        }

        $lines = [$this->markup->sectionTitle('AI INTEGRATIONS'), ''];

        if ($absent !== null && $findings === []) {
            $lines[] = $this->escapePlain($absent);
            $lines[] = '';
        }

        foreach ($findings as $finding) {
            $left = $this->markup->ecosystemPrefix((new EcosystemPresentationLabel)->forFinding($finding)).' '.$this->markup->tag('package', $finding->resource->name);
            $lines[] = AlignMarkupLine::pair($left, $this->markup->tag('muted', $this->integrationStatus($finding)), $this->contentWidth);

            if ($finding->resource->dev === true) {
                $lines[] = $this->markup->indent(2, $this->markup->tag('muted', 'Development dependency'));
            }

            $lines[] = $this->markup->indent(2, $this->escapePlain($finding->title));

            if ($finding->remediation?->summary !== null) {
                $summary = $finding->evidence->sourceSeverity === 'unconfigured'
                    ? $finding->remediation->summary
                    : $this->truncate($finding->remediation->summary, 160);
                $lines[] = $this->markup->indent(2, $this->markup->tag('muted', $summary));
            }

            $lines[] = '';
        }

        foreach ($infoModels as $finding) {
            $lines = [...$lines, ...$this->modelFindingLines($finding, false, false)];
        }

        foreach ($observations as $observation) {
            $date = $observation->retirementDate ?? 'no retirement date';
            $lines[] = $this->markup->indent(2, $this->escapePlain($observation->modelId.' · '.$observation->status.' · '.$date));
            $lines[] = '';
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function modelFindingLines(Finding $finding, bool $verbose, bool $quiet): array
    {
        $labels = new EcosystemPresentationLabel;
        $label = $labels->forFinding($finding);
        $left = $this->markup->ecosystemPrefix($label).' '.$this->markup->tag('package', $finding->resource->name);
        $right = $this->markup->severityBadge($finding->severity->value);

        if ($quiet) {
            return [$this->markup->formatLine($left.'  '.$right.'  '.$this->escapePlain($finding->title)), ''];
        }

        $lines = [
            AlignMarkupLine::pair($left, $right, $this->contentWidth),
            $this->markup->indent(2, $this->escapePlain($finding->title)),
        ];
        $discovered = $this->discoveredIn($finding->evidence->aliases);

        if ($discovered !== '') {
            $lines[] = $this->markup->indent(2, $this->markup->tag('muted', $discovered));
        }

        if ($finding->remediation?->summary !== null) {
            $lines[] = $this->markup->indent(2, $this->markup->tag('muted', $this->escapePlain($finding->remediation->summary)));
        }

        if ($verbose && $finding->source->url !== null) {
            $lines[] = $this->markup->indent(2, $this->markup->tag('muted', $this->escapePlain($finding->source->name.' · '.$finding->source->url)));
        }

        $lines[] = '';

        return $lines;
    }

    /**
     * @param  list<string>  $variables
     */
    private function discoveredIn(array $variables): string
    {
        if ($variables === []) {
            return '';
        }

        if (count($variables) === 1) {
            return 'Discovered in '.$variables[0];
        }

        $last = array_pop($variables);

        return 'Discovered in '.implode(', ', $variables).' and '.$last;
    }

    /**
     * @return list<Finding>
     */
    private function infoModelFindings(Report $report): array
    {
        $findings = [];

        foreach ($report->findings as $finding) {
            if ($finding->category === Category::ModelLifecycle && ! $finding->severity->isAtLeast(Severity::Low)) {
                $findings[] = $finding;
            }
        }

        return $findings;
    }

    /**
     * @return list<Observation>
     */
    private function uncoveredObservations(Report $report): array
    {
        $covered = [];

        foreach ($report->findings as $finding) {
            if ($finding->category !== Category::ModelLifecycle || $finding->resource->ecosystem === null) {
                continue;
            }

            $covered[$finding->resource->ecosystem."\0".$finding->resource->name] = true;
        }

        $observations = [];

        foreach ($this->observations($report) as $observation) {
            if (isset($covered[$observation->provider."\0".$observation->modelId])) {
                continue;
            }

            $observations[] = $observation;
        }

        return $observations;
    }

    private function absentDiscoveryLine(Report $report): ?string
    {
        foreach ($report->checks as $check) {
            if ($check->id !== 'lifecycle.models') {
                continue;
            }

            foreach ($check->diagnostics as $diagnostic) {
                if ($diagnostic->code === 'ai_sdk_absent') {
                    return $diagnostic->message;
                }
            }
        }

        return null;
    }

    private function integrationStatus(Finding $finding): string
    {
        return match ($finding->evidence->sourceSeverity) {
            'unconfigured' => 'UNCONFIGURED',
            'monitored' => 'MONITORED',
            default => 'POTENTIAL',
        };
    }

    private function integrationQuietLine(Report $report): ?string
    {
        $findings = $this->integrationFindings($report);
        $diagnostics = $this->integrationDiagnostics($report);

        if ($findings === [] && $diagnostics === []) {
            return null;
        }

        foreach ($report->checks as $check) {
            if (! $check->coverageComplete) {
                return null;
            }
        }

        $parts = [];

        foreach ($findings as $finding) {
            if ($finding->evidence->sourceSeverity !== 'unconfigured') {
                continue;
            }

            $label = (new EcosystemPresentationLabel)->forFinding($finding);
            $parts[] = $label.' '.$finding->resource->name.' UNCONFIGURED'.($finding->remediation?->summary === null ? '' : ' '.$finding->remediation->summary);
        }

        foreach ($diagnostics as $diagnostic) {
            if (in_array($diagnostic->code, ['credentials_missing', 'lifecycle_metadata_missing', 'lifecycle_model_unlisted', 'lifecycle_source_unavailable', 'lifecycle_refresh_failed'], true)) {
                $parts[] = $diagnostic->message;
            }
        }

        if ($parts === []) {
            return null;
        }

        return $this->escapePlain(implode(' ', $parts));
    }

    /**
     * @return list<Finding>
     */
    private function integrationFindings(Report $report): array
    {
        $findings = [];

        foreach ($report->findings as $finding) {
            if ($finding->category === Category::AiIntegration) {
                $findings[] = $finding;
            }
        }

        return $findings;
    }

    /**
     * @return list<Observation>
     */
    private function observations(Report $report): array
    {
        $observations = [];

        foreach ($report->checks as $check) {
            foreach ($check->observations as $observation) {
                $observations[] = $observation;
            }
        }

        return $observations;
    }

    /**
     * @return list<Diagnostic>
     */
    private function integrationDiagnostics(Report $report): array
    {
        $diagnostics = [];

        foreach ($report->checks as $check) {
            if (! $check->coverageComplete) {
                continue;
            }

            foreach ($check->diagnostics as $diagnostic) {
                if (in_array($diagnostic->code, ['credentials_missing', 'lifecycle_metadata_missing', 'lifecycle_model_unlisted', 'lifecycle_source_unavailable', 'lifecycle_coverage_limited', 'model_unconfigured'], true)) {
                    $diagnostics[] = $diagnostic;
                }
            }
        }

        return $diagnostics;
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

    /**
     * @param  list<string>  $lines
     */
    private function formatLines(array $lines): string
    {
        $formatted = [];

        foreach ($lines as $line) {
            $formatted[] = $this->markup->formatLine($line);
        }

        return implode("\n", $formatted)."\n";
    }
}
