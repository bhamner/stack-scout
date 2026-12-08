<?php

declare(strict_types=1);

use StackScout\Configuration\IncompleteHandling;
use StackScout\Console\Presentation\BuildDirectDependencyGroups;
use StackScout\Console\Presentation\ParseFindingIntroducers;
use StackScout\Console\Presentation\ResolveDirectIntroducers;
use StackScout\Engine\PolicyResult;
use StackScout\Engine\Report;
use StackScout\Engine\ReportSummary;
use StackScout\Findings\Remediation;
use StackScout\Findings\Severity;
use Tests\Support\SampleFinding;

it('parses introducers from remediation summaries', function () {
    $parser = new ParseFindingIntroducers;

    expect($parser->isDirectDependency('Direct dependency. Affected versions: <1.2.3.'))->toBeTrue()
        ->and($parser->immediateParents('Transitive dependency required by acme/root, acme/tools.'))->toBe(['acme/root', 'acme/tools'])
        ->and($parser->immediateParents('Dependency scope was not established.'))->toBe([]);
});

it('resolves direct introducers across intermediate parents', function () {
    $resolver = new ResolveDirectIntroducers;

    $parents = [
        'lodash' => ['webpack'],
        'webpack' => ['acme/app'],
    ];
    $direct = ['acme/app' => true];

    expect($resolver->resolve('lodash', $parents, $direct))->toBe(['acme/app']);
});

it('attributes transitive findings to a direct introducer and deduplicates advisories', function () {
    $transitive = SampleFinding::make(
        rule: 'CVE-TRANS',
        package: 'vendor/transitive',
        version: '0.1.0',
        severity: Severity::High,
        direct: false,
        remediation: new Remediation('Transitive dependency required by acme/app. Affected versions: *.', [], null),
    );
    $duplicatePath = SampleFinding::make(
        rule: 'CVE-TRANS',
        package: 'vendor/transitive',
        version: '0.1.0',
        severity: Severity::High,
        direct: false,
        remediation: new Remediation('Transitive dependency required by acme/app. Affected versions: *.', [], null),
    );
    $direct = SampleFinding::make(
        rule: 'CVE-DIRECT',
        package: 'acme/app',
        version: '2.0.0',
        severity: Severity::Critical,
        direct: true,
    );

    $report = new Report(1, new DateTimeImmutable('2026-01-01T12:00:00Z'), [], [$transitive, $duplicatePath, $direct], new ReportSummary(1, 1, 0, 0, 1), new PolicyResult('critical', IncompleteHandling::Warn, 1, Severity::Critical));

    $groups = (new BuildDirectDependencyGroups)->build($report);

    expect($groups)->toHaveCount(1)
        ->and($groups[0]->directPackage)->toBe('acme/app')
        ->and($groups[0]->findings)->toHaveCount(2)
        ->and($groups[0]->maxSeverity())->toBe(Severity::Critical)
        ->and($groups[0]->transitivePackages)->toHaveCount(1);
});

it('keeps unattributed transitive findings visible', function () {
    $finding = SampleFinding::make(
        rule: 'CVE-ORPHAN',
        package: 'vendor/orphan',
        severity: Severity::Medium,
        direct: false,
        remediation: new Remediation('Transitive dependency. Affected versions: *.', [], null),
    );

    $groups = (new BuildDirectDependencyGroups)->build(new Report(1, new DateTimeImmutable('2026-01-01T12:00:00Z'), [], [$finding], new ReportSummary(1, 1, 0, 0, 0), new PolicyResult('critical', IncompleteHandling::Warn, 0, Severity::Critical)));

    expect($groups)->toHaveCount(1)
        ->and($groups[0]->unattributed)->toBeTrue()
        ->and($groups[0]->directPackage)->toBe('vendor/orphan');
});

it('separates composer and npm groups by ecosystem label', function () {
    $composer = SampleFinding::make(checkId: 'security.composer', package: 'acme/pkg', ecosystem: 'composer');
    $npm = SampleFinding::make(checkId: 'security.npm', package: '@acme/pkg', ecosystem: 'npm', direct: true);

    $groups = (new BuildDirectDependencyGroups)->build(new Report(
        1,
        new DateTimeImmutable('2026-01-01T12:00:00Z'),
        [],
        [$composer, $npm],
        new ReportSummary(2, 2, 0, 0, 1),
        new PolicyResult('critical', IncompleteHandling::Warn, 1, Severity::Critical),
    ));

    expect(array_map(fn ($group) => $group->ecosystemLabel, $groups))->toEqualCanonicalizing(['[COMPOSER]', '[NPM]']);
});
