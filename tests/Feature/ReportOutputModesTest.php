<?php

declare(strict_types=1);

use StackScout\Engine\CheckResult;
use StackScout\Engine\Completeness;
use StackScout\Engine\Coverage;
use StackScout\Engine\Scope;
use StackScout\Findings\Source;
use Tests\Support\SampleFinding;
use Tests\Support\TestProvider;

it('keeps the same exit code for text, quiet, and json output', function () {
    $root = scoutRoot();
    writeScout($root, scoutConfig());
    $finding = SampleFinding::make();
    $provider = new TestProvider(SampleFinding::completeWith($finding));
    $app = scoutApp($provider, '2026-01-01T12:00:00Z');

    try {
        $text = runScout($app, 'check', $root);
        $quiet = runScout($app, 'check', $root, [], true);
        $json = runScout($app, 'check', $root, ['--format' => 'json']);

        expect($text['exit'])->toBe(1)
            ->and($quiet['exit'])->toBe(1)
            ->and($json['exit'])->toBe(1)
            ->and($json['json']['findings'])->not->toBeEmpty();
    } finally {
        removeScout($root);
    }
});

it('does not refresh cached results when transitive presentation is enabled', function () {
    $root = scoutRoot();
    writeScout($root, scoutConfig());
    $provider = new TestProvider(new CheckResult(
        Completeness::Complete,
        [],
        new Coverage(Scope::All, true, true),
        [],
        new Source('synthetic'),
    ));
    $app = scoutApp($provider, '2026-01-01T12:00:00Z');

    try {
        runScout($app, 'check', $root);
        runScout($app, 'check', $root, ['--transitive' => true]);

        expect($provider->runs)->toBe(1);
    } finally {
        removeScout($root);
    }
});

it('does not refresh cached results when only the output format changes', function () {
    $root = scoutRoot();
    writeScout($root, scoutConfig());
    $provider = new TestProvider(new CheckResult(
        Completeness::Complete,
        [],
        new Coverage(Scope::All, true, true),
        [],
        new Source('synthetic'),
    ));
    $app = scoutApp($provider, '2026-01-01T12:00:00Z');

    try {
        runScout($app, 'check', $root);
        runScout($app, 'check', $root, ['--format' => 'json']);
        $quiet = runScout($app, 'check', $root, [], true);

        expect($provider->runs)->toBe(1)
            ->and($quiet['exit'])->toBe(0);
    } finally {
        removeScout($root);
    }
});
