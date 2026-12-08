<?php

declare(strict_types=1);

use StackScout\Configuration\IncompleteHandling;
use StackScout\Console\RenderTextReport;
use StackScout\Engine\Coverage;
use StackScout\Engine\PolicyResult;
use StackScout\Engine\Report;
use StackScout\Engine\ReportedCheck;
use StackScout\Engine\ReportSummary;
use StackScout\Engine\Scope;
use StackScout\Findings\Remediation;
use StackScout\Findings\ReportState;
use StackScout\Findings\Severity;
use Tests\Support\SampleFinding;

function layoutReport(array $findings, array $checks, ReportSummary $summary, int $exit = 1, Severity $reportOn = Severity::Critical): Report
{
    return new Report(
        1,
        new DateTimeImmutable('2026-06-01T12:00:00Z'),
        $checks,
        $findings,
        $summary,
        new PolicyResult('critical', IncompleteHandling::Warn, $exit, $reportOn),
    );
}

function layoutCheck(string $id, ReportState $state): ReportedCheck
{
    $observed = new DateTimeImmutable('2026-06-01T11:25:00Z');

    return new ReportedCheck(
        $id,
        $state,
        true,
        $observed,
        $observed,
        null,
        new Coverage(Scope::All, true, true),
        [],
    );
}

function stripAnsi(string $text): string
{
    return preg_replace('/\x1b\[[0-9;]*m/', '', $text) ?? $text;
}

function illustrativeLayoutReport(): Report
{
    $critical = SampleFinding::make(
        rule: 'CVE-CRIT',
        package: 'laravel/framework',
        version: '13.25.0',
        severity: Severity::Critical,
        remediation: new Remediation('Direct dependency.', ['13.27.0'], '13.27.0'),
    );

    $unknownPackages = [
        SampleFinding::make(rule: 'U1', package: 'aws/aws-sdk-php', version: '3.0.0', severity: Severity::Unknown),
        SampleFinding::make(rule: 'U2', package: 'laravel/roster', version: '1.0.0', severity: Severity::Unknown),
        SampleFinding::make(rule: 'U3', package: 'livewire/livewire', version: '3.0.0', severity: Severity::Unknown),
    ];

    $low = SampleFinding::make(rule: 'LOW', package: 'hidden/pkg', version: '1.0.0', severity: Severity::Low);

    return layoutReport(
        [$critical, ...$unknownPackages, $low],
        [
            layoutCheck('security.composer', ReportState::Cached),
            layoutCheck('security.npm', ReportState::Cached),
        ],
        new ReportSummary(2, 0, 2, 0, 1),
        exit: 1,
        reportOn: Severity::Critical,
    );
}

it('snapshots the redesigned layout at width 100 without ansi', function () {
    $text = (new RenderTextReport(false, 100))->render(illustrativeLayoutReport(), false);

    expect($text)->toBe(<<<'TXT'
STACK SCOUT
────────────────────────────────────────────────────────────────────────────────────────────────────

✓ Composer scan                                                                     Cached · 35m ago
✓ npm scan                                                                          Cached · 35m ago


REQUIRES ATTENTION

[COMPOSER] laravel/framework                                                                CRITICAL
  Installed: 13.25.0
  Critical fix candidate: 13.27.0
  1 critical


────────────────────────────────────────────────────────────────────────────────────────────────────

UNCLASSIFIED SEVERITY

[COMPOSER] aws/aws-sdk-php                                                                 1 unknown
[COMPOSER] laravel/roster                                                                  1 unknown
[COMPOSER] livewire/livewire                                                               1 unknown


────────────────────────────────────────────────────────────────────────────────────────────────────

1 blocking advisory                                                                           EXIT 1
1 lower-severity advisory omitted
2 cached checks · 0 scans executed
Use --transitive or --verbose for details.

TXT);
});

it('snapshots the redesigned layout at width 80 without ansi', function () {
    $text = (new RenderTextReport(false, 80))->render(illustrativeLayoutReport(), false);

    expect($text)->toContain('STACK SCOUT')
        ->and(substr_count($text, '─'))->toBeGreaterThanOrEqual(3)
        ->and($text)->toContain('✓ Composer scan')
        ->and($text)->toContain('REQUIRES ATTENTION')
        ->and($text)->toContain('[COMPOSER] laravel/framework')
        ->and($text)->toContain('CRITICAL')
        ->and($text)->toContain('UNCLASSIFIED SEVERITY')
        ->and($text)->toContain('EXIT 1');
});

it('snapshots the redesigned layout at narrow width 40 without ansi', function () {
    $text = (new RenderTextReport(false, 40))->render(illustrativeLayoutReport(), false);

    $lines = explode("\n", trim($text));
    $wrapped = count(array_filter($lines, fn (string $line): bool => str_contains($line, 'CRITICAL')));

    expect($wrapped)->toBeGreaterThanOrEqual(1)
        ->and($text)->toContain('laravel/framework');
});

it('snapshots decorated output without leaking raw ansi into plain mode', function () {
    $plain = (new RenderTextReport(false, 100))->render(illustrativeLayoutReport(), false);
    $decorated = stripAnsi((new RenderTextReport(true, 100))->render(illustrativeLayoutReport(), false));

    expect($plain)->not->toMatch('/\x1b\[/')
        ->and($decorated)->toBe($plain);
});
