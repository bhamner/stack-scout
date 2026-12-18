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

function renderReport(Report $report, bool $quiet = false, bool $verbose = false, TextPresentationOptions $presentation = new TextPresentationOptions, int $width = 100): string
{
    return (new RenderTextReport(false, $width))->render($report, $quiet, $verbose, $presentation);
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

it('renders scan status before findings and a footer when clean', function () {
    $report = textReport(
        [],
        [textCheck('security.composer', ReportState::Cached)],
        new ReportSummary(1, 0, 1, 0, 0),
    );

    $text = renderReport($report);

    expect($text)->toContain('STACK SCOUT')
        ->and($text)->toContain('✓ Composer scan')
        ->and($text)->toContain('Cached · 4h ago')
        ->and($text)->not->toContain('REQUIRES ATTENTION')
        ->and($text)->toContain('0 blocking findings')
        ->and($text)->not->toContain('Use --transitive')
        ->and($text)->toContain('EXIT 0')
        ->and($text)->not->toContain('security.composer');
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

    expect($text)->toContain('[COMPOSER] vendor/pkg')
        ->and($text)->toContain('HIGH')
        ->and($text)->toContain('Installed: 1.2.0')
        ->and($text)->toContain('1 high · 1 medium')
        ->and($text)->toContain('High fix candidate: 1.2.3')
        ->and($text)->not->toContain('ADV-1')
        ->and($text)->not->toContain('ADV-2');
});

it('summarizes findings below the reporting threshold in the footer', function () {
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
        ->and($text)->toContain('1 lower-severity advisory omitted');
});

it('shows unknown severity in an unclassified section when alone', function () {
    $unknown = SampleFinding::make(rule: 'UNKNOWN-1', severity: Severity::Unknown, package: 'orphan/pkg');
    $low = SampleFinding::make(rule: 'LOW-1', severity: Severity::Low, package: 'hidden/pkg');
    $report = textReport(
        [$unknown, $low],
        [textCheck('security.composer', ReportState::Fresh)],
        new ReportSummary(1, 1, 0, 0, 0),
    );

    $text = renderReport($report);

    expect($text)->toContain('UNCLASSIFIED SEVERITY')
        ->and($text)->toContain('orphan/pkg')
        ->and($text)->toContain('1 unknown')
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
        ->and($quiet)->not->toContain('✓ Composer scan');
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

it('shows cache age and coverage failures on scan lines', function () {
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

    expect($text)->toContain('Composer scan')
        ->and($text)->toContain('Cached · 4h ago')
        ->and($text)->toContain('coverage incomplete')
        ->and($text)->toContain('Coverage is incomplete.')
        ->and($text)->not->toContain('partial_response')
        ->and(renderReport($report, verbose: true))->toContain('partial_response: Coverage is incomplete.');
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

    expect($quiet)->toContain('Unavailable')
        ->and($quiet)->toContain('Composer audit output did not match a supported result.')
        ->and($quiet)->not->toContain('composer_output_invalid');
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

    expect($text)->toContain('REQUIRES ATTENTION')
        ->and($text)->toContain($abandoned->title)
        ->and($text)->toContain($abandoned->resource->name)
        ->and($text)->toContain('Use --transitive or --verbose for details.');
});

it('shows lifecycle status without treating local discovery as provider verification', function () {
    $absent = textReport(
        [],
        [textCheck('lifecycle.models', ReportState::Fresh, diagnostics: [
            new Diagnostic('ai_sdk_absent', 'No recognized AI SDK was found. Manifest discovery did not contact a provider.'),
        ])],
        new ReportSummary(1, 1, 0, 0, 0),
    );
    $unconfigured = textReport(
        [],
        [textCheck('lifecycle.models', ReportState::Cached, diagnostics: [
            new Diagnostic('model_unconfigured', 'Set OPENAI_MODEL before monitoring can start.'),
        ])],
        new ReportSummary(1, 0, 1, 0, 0),
    );
    $credentials = textReport(
        [],
        [textCheck('lifecycle.models', ReportState::Fresh, diagnostics: [
            new Diagnostic('credentials_missing', 'OpenAI lifecycle data was not requested because no credential is configured.'),
        ])],
        new ReportSummary(1, 1, 0, 0, 0),
    );
    $disabled = textReport(
        [],
        [textCheck('lifecycle.models', ReportState::Skipped, diagnostics: [
            new Diagnostic('disabled', 'This check is disabled.'),
        ])],
        new ReportSummary(1, 0, 0, 0, 0),
    );

    $absentText = renderReport($absent);
    $unconfiguredText = renderReport($unconfigured);
    $credentialsText = renderReport($credentials);
    $disabledText = renderReport($disabled);

    expect($absentText)->toContain('AI lifecycle')
        ->and($absentText)->toContain('No AI SDK · Fresh')
        ->and($absentText)->toContain('AI INTEGRATIONS')
        ->and($absentText)->toContain('did not contact a provider')
        ->and($absentText)->not->toContain('✓ AI lifecycle')
        ->and($absentText)->not->toContain('ai_sdk_absent')
        ->and($unconfiguredText)->toContain('Unconfigured · Cached')
        ->and($credentialsText)->toContain('Credentials missing · Fresh')
        ->and($credentialsText)->toContain('no credential is configured')
        ->and($credentialsText)->not->toContain('credentials_missing')
        ->and($disabledText)->toContain('Disabled')
        ->and($disabledText)->not->toContain('✓ AI lifecycle');
});

it('shortens routine lifecycle coverage and hides the diagnostic code', function () {
    $report = textReport(
        [],
        [
            textCheck('lifecycle.models', ReportState::Fresh, diagnostics: [
                new Diagnostic(
                    'lifecycle_coverage_limited',
                    'The OpenAI model list contains currently available models only. A missing model is not retirement, and a missing shutdown date is not proof the model is active. Replacements are not included.',
                ),
            ]),
        ],
        new ReportSummary(1, 1, 0, 0, 0),
    );

    $text = renderReport($report);
    $verbose = renderReport($report, verbose: true);

    expect($text)->toContain('Coverage is the current OpenAI model list.')
        ->and($text)->not->toContain('lifecycle_coverage_limited')
        ->and($text)->not->toContain('Replacements are not included.')
        ->and($text)->toContain('1 scan executed')
        ->and($text)->not->toContain('Use --transitive')
        ->and($verbose)->toContain('lifecycle_coverage_limited: The OpenAI model list contains currently available models only.');
});
