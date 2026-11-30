<?php

declare(strict_types=1);

use StackScout\Engine\CheckResult;
use StackScout\Engine\Completeness;
use StackScout\Engine\Coverage;
use StackScout\Engine\Scope;
use StackScout\Findings\Source;
use Tests\Support\SampleFinding;

it('treats an empty complete result as clean', function () {
    $result = new CheckResult(
        Completeness::Complete,
        [],
        new Coverage(Scope::Direct, false, true),
        [],
        new Source('synthetic'),
    );

    expect($result->isClean())->toBeTrue();
});

it('does not treat a partial result or a finding as clean', function () {
    expect(SampleFinding::partialWithoutFindings()->isClean())->toBeFalse()
        ->and(SampleFinding::completeWith(SampleFinding::make())->isClean())->toBeFalse();
});

it('rejects a complete result whose coverage is incomplete', function () {
    expect(fn () => new CheckResult(
        Completeness::Complete,
        [],
        new Coverage(Scope::All, true, false),
        [],
        new Source('synthetic'),
    ))->toThrow(InvalidArgumentException::class);
});
