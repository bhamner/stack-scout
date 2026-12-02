<?php

declare(strict_types=1);

use StackScout\Configuration\IncompleteHandling;
use StackScout\Engine\Coverage;
use StackScout\Engine\PolicyResult;
use StackScout\Engine\Report;
use StackScout\Engine\ReportedCheck;
use StackScout\Engine\ReportSummary;
use StackScout\Engine\Scope;
use StackScout\Findings\ReportState;
use StackScout\Findings\Severity;
use Tests\Support\SampleFinding;

it('sorts checks and findings by id and retains unknown severity', function () {
    $unknown = SampleFinding::make(checkId: 'b.check', rule: 'UNKNOWN-1', severity: Severity::Unknown);
    $critical = SampleFinding::make(checkId: 'a.check');
    $coverage = new Coverage(Scope::All, true, true);
    $observed = new DateTimeImmutable('2026-01-01T12:00:00Z');

    $report = new Report(
        1,
        $observed,
        [
            new ReportedCheck('b.check', ReportState::Fresh, true, $observed, $observed, null, $coverage, []),
            new ReportedCheck('a.check', ReportState::Cached, true, $observed, $observed, null, $coverage, []),
        ],
        [$unknown, $critical],
        new ReportSummary(2, 1, 1, 0, 1),
        new PolicyResult('critical', IncompleteHandling::Warn, 1, Severity::Critical),
    );

    expect(array_map(fn ($check) => $check->id, $report->checks))->toBe(['a.check', 'b.check'])
        ->and(array_map(fn ($finding) => $finding->id, $report->findings))->toBe([$critical->id, $unknown->id])
        ->and($report->findings[1]->severity)->toBe(Severity::Unknown)
        ->and($report->policy->exitCode)->toBe(1);
});
