<?php

declare(strict_types=1);

use StackScout\Configuration\IncompleteHandling;
use StackScout\Console\Presentation\TextPresentationOptions;
use StackScout\Console\RenderTextReport;
use StackScout\Engine\PolicyResult;
use StackScout\Engine\Report;
use StackScout\Engine\ReportSummary;
use StackScout\Findings\Remediation;
use StackScout\Findings\Severity;
use Tests\Support\SampleFinding;

function presentationReport(array $findings, ReportSummary $summary, int $exit = 0, Severity $reportOn = Severity::Critical): Report
{
    return new Report(1, new DateTimeImmutable('2026-01-01T12:00:00Z'), [], $findings, $summary, new PolicyResult('critical', IncompleteHandling::Warn, $exit, $reportOn));
}

function presentationRender(Report $report, TextPresentationOptions $presentation = new TextPresentationOptions): string
{
    return (new RenderTextReport(false))->render($report, false, false, $presentation);
}

it('rolls transitive vulnerabilities under their direct introducer in default output', function () {
    $direct = SampleFinding::make(
        rule: 'CVE-DIRECT',
        package: 'acme/root',
        version: '1.0.0',
        severity: Severity::Low,
        direct: true,
        remediation: new Remediation('Direct dependency. Affected versions: *.', [], null),
    );
    $transitive = SampleFinding::make(
        rule: 'CVE-TRANS',
        package: 'vendor/nested',
        version: '9.9.9',
        severity: Severity::Critical,
        direct: false,
        remediation: new Remediation('Transitive dependency required by acme/root. Affected versions: *.', [], null),
    );

    $text = presentationRender(presentationReport(
        [$direct, $transitive],
        new ReportSummary(1, 1, 0, 0, 1),
        exit: 1,
        reportOn: Severity::Low,
    ));

    expect(substr_count($text, 'vendor/nested'))->toBe(0)
        ->and($text)->toContain('[COMPOSER]')
        ->and($text)->toContain('acme/root')
        ->and($text)->toContain('Installed: 1.0.0')
        ->and($text)->toContain('1 critical')
        ->and($text)->toContain('1 low');
});

it('lists transitive packages when --transitive presentation is enabled', function () {
    $transitive = SampleFinding::make(
        rule: 'CVE-TRANS',
        package: 'vendor/nested',
        version: '9.9.9',
        severity: Severity::Critical,
        direct: false,
        remediation: new Remediation('Transitive dependency required by acme/root. Affected versions: *.', [], null),
    );

    $text = presentationRender(
        presentationReport([$transitive], new ReportSummary(1, 1, 0, 0, 1), exit: 1),
        new TextPresentationOptions(showTransitive: true),
    );

    expect($text)->toContain('↳')
        ->and($text)->toContain('vendor/nested')
        ->and($text)->toContain('Installed: 9.9.9');
});

it('produces shorter default output than per-package grouping for many transitive issues', function () {
    $findings = [
        SampleFinding::make(rule: 'CVE-D', package: 'acme/root', version: '1.0.0', severity: Severity::Low, direct: true, remediation: new Remediation('Direct dependency. Affected versions: *.', [], null)),
    ];

    for ($index = 0; $index < 8; $index++) {
        $findings[] = SampleFinding::make(
            rule: 'CVE-'.$index,
            package: 'vendor/pkg-'.$index,
            version: '1.0.'.$index,
            severity: Severity::High,
            direct: false,
            remediation: new Remediation('Transitive dependency required by acme/root. Affected versions: *.', [], null),
        );
    }

    $rollup = presentationRender(presentationReport($findings, new ReportSummary(1, 1, 0, 0, 1), exit: 1, reportOn: Severity::Low));
    $flatLines = 0;

    foreach ($findings as $finding) {
        if (str_contains($rollup, $finding->resource->name) && ! str_contains($rollup, 'acme/root')) {
            $flatLines++;
        }
    }

    expect(substr_count($rollup, 'vendor/pkg-'))->toBe(0)
        ->and($flatLines)->toBe(0)
        ->and($rollup)->toContain('[COMPOSER]')
        ->and($rollup)->toContain('acme/root')
        ->and($rollup)->toContain('Installed: 1.0.0');
});
