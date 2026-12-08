<?php

declare(strict_types=1);

use StackScout\Npm\SelectNpmFix;

it('prefers a compatible npm fix and keeps a breaking upgrade out of the recommendation', function () {
    $fixes = new SelectNpmFix;

    expect($fixes->preferred('1.2.0', ['^1.0.0'], ['>=1.0.0 <1.2.3'], ['1.2.3', '2.0.0', '1.2.3-beta.1'], false))->toBe('1.2.3')
        ->and($fixes->preferred('1.2.0', ['^1.0.0'], ['>=1.0.0 <1.2.3'], ['1.2.3'], true))->toBeNull()
        ->and($fixes->preferred('1.2.0', ['1.2.0'], ['<1.2.3'], ['1.2.3'], false))->toBeNull()
        ->and($fixes->preferred('1.2.0', [], ['<1.2.3'], ['1.2.3'], false))->toBeNull()
        ->and($fixes->preferred('1.2.0', [''], ['<1.2.3'], ['1.2.3'], false))->toBeNull()
        ->and($fixes->outside('>=1.0.0 <1.2.3', ['1.2.3', '2.0.0', '1.2.3-beta.1']))->toBe(['1.2.3', '2.0.0'])
        ->and($fixes->isAffected('>=1.0.0 <1.2.3', '1.2.0'))->toBeTrue()
        ->and($fixes->isAffected('<2.0.0', '2.1.0'))->toBeFalse();
});
