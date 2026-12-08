<?php

declare(strict_types=1);

use StackScout\Configuration\IncompleteHandling;
use StackScout\Console\Presentation\TextPresentationOptions;
use StackScout\Console\RenderTextReport;
use StackScout\Engine\Coverage;
use StackScout\Engine\Diagnostic;
use StackScout\Engine\PolicyResult;
use StackScout\Engine\Report;
use StackScout\Engine\ReportedCheck;
use StackScout\Engine\ReportSummary;
use StackScout\Engine\Scope;
use StackScout\Findings\Category;
use StackScout\Findings\Remediation;
use StackScout\Findings\ReportState;
use StackScout\Findings\Severity;
use Tests\Support\SampleFinding;

function renderReport(Report $report, bool $quiet = false, bool $verbose = false, TextPresentationOptions $presentation = new TextPresentationOptions): string
{
    return (new RenderTextReport(false))->render($report, $quiet, $verbose, $presentation);
}

function textReport(array $findings, array $checks, ReportSummary $summary, int $exit = 0, Severity $reportOn = Severity::Critical): Report
{
    return new Report(
        1,
        new DateTimeImmutable('2026-01-01T12:00:00Z'),
        $checks,
        $findings,
        $summary,
        new PolicyResult('critical', IncompleteHandling::Warn, $exit, $reportOn),
    );
}

function textCheck(string $id, ReportState $state, bool $complete = true, ?DateTimeImmutable $lastSuccess = null, array $diagnostics = []): ReportedCheck
{
    $observed = new DateTimeImmutable('2026-01-01T08:00:00Z');
    $coverage = new Coverage(Scope::All, true, $complete);

    return new ReportedCheck(
        $id,
        $state,
        $complete,
        $lastSuccess ?? $observed,
        $lastSuccess ?? $observed,
        null,
        $coverage,
        $diagnostics,
    );
}

it('renders a concise clean summary without listing checks', function () {
    $report = textReport(
        [],
        [textCheck('security.composer', ReportState::Cached)],
        new ReportSummary(1, 0, 1, 0, 0),
    );

    $text = renderReport($report);

    expect($text)->toContain('clean at critical+')
        ->and($text)->toContain('exit 0')
        ->and($text)->not->toContain('example/http-client');
});

it('groups multiple advisories for one package with severity counts', function () {
    $high = SampleFinding::make(rule: 'ADV-1', severity: Severity::High, package: 'vendor/pkg');
    $medium = SampleFinding::make(rule: 'ADV-2', severity: Severity::Medium, package: 'vendor/pkg');
    $report = textReport(
        [$high, $medium],
        [textCheck('security.composer', ReportState::Fresh)],
        new ReportSummary(1, 1, 0, 0, 1),
        exit: 1,
        reportOn: Severity::Low,
    );

    $text = renderReport($report);

    expect($text)->toContain('[COMPOSER]')
        ->and($text)->toContain('vendor/pkg')
        ->and($text)->toContain('@1.2.0')
        ->and($text)->toContain('high×1')
        ->and($text)->toContain('medium×1')
        ->and($text)->toContain('upgrade')
        ->and($text)->not->toContain('ADV-1')
        ->and($text)->not->toContain('ADV-2');
});

it('summarizes findings below the reporting threshold', function () {
    $critical = SampleFinding::make(rule: 'CRIT', severity: Severity::Critical);
    $low = SampleFinding::make(rule: 'LOW', severity: Severity::Low, package: 'other/pkg');
    $report = textReport(
        [$critical, $low],
        [textCheck('security.composer', ReportState::Fresh)],
        new ReportSummary(1, 1, 0, 0, 1),
        exit: 1,
    );

    $text = renderReport($report);

    expect($text)->toContain('example/http-client')
        ->and($text)->not->toContain('other/pkg')
        ->and($text)->toContain('1 advisory below critical');
});

it('shows unknown severity and hides sub-threshold vulnerability lines', function () {
    $unknown = SampleFinding::make(rule: 'UNKNOWN-1', severity: Severity::Unknown);
    $low = SampleFinding::make(rule: 'LOW-1', severity: Severity::Low, package: 'hidden/pkg');
    $report = textReport(
        [$unknown, $low],
        [textCheck('security.composer', ReportState::Fresh)],
        new ReportSummary(1, 1, 0, 0, 0),
    );

    $text = renderReport($report);

    expect($text)->toContain('unknown')
        ->and($text)->toContain($unknown->resource->name)
        ->and($text)->not->toContain('hidden/pkg');
});

it('lists advisories in verbose mode while default stays grouped', function () {
    $first = SampleFinding::make(rule: 'ADV-A', severity: Severity::Critical);
    $second = SampleFinding::make(rule: 'ADV-B', severity: Severity::High, remediation: new Remediation(null, ['2.0.0'], null));
    $report = textReport(
        [$first, $second],
        [textCheck('security.composer', ReportState::Fresh)],
        new ReportSummary(1, 1, 0, 0, 1),
        exit: 1,
    );

    $normal = renderReport($report);
    $verbose = renderReport($report, verbose: true);

    expect($normal)->not->toContain('ADV-A')
        ->and($verbose)->toContain('ADV-A')
        ->and($verbose)->toContain('ADV-B')
        ->and($verbose)->toContain('advisory fix');
});

it('renders quiet output with actionable essentials only', function () {
    $critical = SampleFinding::make(rule: 'CVE-1', severity: Severity::Critical, sourceUrl: 'https://example.test/adv');
    $low = SampleFinding::make(rule: 'LOW', severity: Severity::Low, package: 'quiet-hidden/pkg');
    $report = textReport(
        [$critical, $low],
        [textCheck('security.composer', ReportState::Cached)],
        new ReportSummary(1, 0, 1, 0, 1),
        exit: 1,
    );

    $quiet = renderReport($report, quiet: true);

    expect($quiet)->toContain('example/http-client')
        ->and($quiet)->toContain('CVE-1')
        ->and($quiet)->toContain('https://example.test/adv')
        ->and($quiet)->not->toContain('quiet-hidden')
        ->and($quiet)->not->toContain('security.composer · cached');
});

it('reports quiet success when nothing is reportable', function () {
    $report = textReport(
        [],
        [textCheck('security.composer', ReportState::Cached)],
        new ReportSummary(1, 0, 1, 0, 0),
    );

    $quiet = renderReport($report, quiet: true);

    expect($quiet)->toBe("OK — no reportable findings at critical+\n");
});

it('shows cache age and coverage failures', function () {
    $report = textReport(
        [],
        [
            textCheck('security.composer', ReportState::Cached, complete: false, diagnostics: [
                new Diagnostic('partial_response', 'Coverage is incomplete.'),
            ]),
        ],
        new ReportSummary(1, 0, 1, 1, 0),
        exit: 0,
    );

    $text = renderReport($report);

    expect($text)->toContain('security.composer')
        ->and($text)->toContain('cached')
        ->and($text)->toContain('cached · age 4h')
        ->and($text)->toContain('coverage incomplete')
        ->and($text)->toContain('partial_response');
});

it('surfaces unavailable provider state', function () {
    $report = textReport(
        [],
        [
            textCheck('security.composer', ReportState::Unavailable, diagnostics: [
                new Diagnostic('composer_output_invalid', 'Composer audit output did not match a supported result.'),
            ]),
        ],
        new ReportSummary(1, 0, 0, 1, 0),
        exit: 2,
    );

    $quiet = renderReport($report, quiet: true);

    expect($quiet)->toContain('unavailable')
        ->and($quiet)->toContain('composer_output_invalid');
});

it('keeps prominent abandonment visible at low reporting thresholds', function () {
    $abandoned = SampleFinding::make(
        rule: 'ABAN',
        severity: Severity::Low,
        category: Category::AbandonedDependency,
        remediation: new Remediation('Replace this abandoned package.', [], null),
    );
    $report = textReport(
        [$abandoned],
        [textCheck('security.composer', ReportState::Fresh)],
        new ReportSummary(1, 1, 0, 0, 0),
    );

    $text = renderReport($report);

    expect($text)->toContain($abandoned->title)
        ->and($text)->toContain($abandoned->resource->name);
});
