<?php

declare(strict_types=1);

use StackScout\Composer\SelectCompatibleFix;

it('selects one stable same-major release outside every affected range', function () {
    $fix = new SelectCompatibleFix;
    $preferred = $fix->preferred('1.2.0', ['^1.0'], ['>=1.0.0,<1.2.3'], ['2.0.0', '1.2.3', '1.2.3-beta1']);

    expect($preferred)->toBe('1.2.3')
        ->and($fix->outside('>=1.0.0,<1.2.3', ['1.2.3', '2.0.0', '1.2.3-beta1']))->toBe(['1.2.3', '2.0.0']);
});

it('does not recommend a version that breaks the root constraint, another advisory, or the installed major', function () {
    $fix = new SelectCompatibleFix;

    expect($fix->preferred('1.2.0', ['^1.0'], ['>=1.0.0,<1.2.3'], ['2.0.0']))->toBeNull()
        ->and($fix->preferred('1.2.0', ['^1.0'], ['>=1.0.0,<1.2.3', '<1.2.4'], ['1.2.3']))->toBeNull()
        ->and($fix->preferred('0.2.1', ['^0.2'], ['<0.2.2'], ['0.3.0']))->toBeNull()
        ->and($fix->preferred('0.2.1', ['^0.2'], ['<0.2.2'], ['0.2.2']))->toBe('0.2.2')
        ->and($fix->preferred('dev-main', ['^1.0'], ['<1.2.3'], ['1.2.3']))->toBeNull()
        ->and($fix->preferred('1.2.0', ['^1.0'], ['>=1.0.0,<1.2.3'], []))->toBeNull();
});
