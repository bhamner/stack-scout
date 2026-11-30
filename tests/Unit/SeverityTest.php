<?php

declare(strict_types=1);

use StackScout\Findings\Severity;

it('orders known severities and keeps unknown unsorted', function () {
    expect(Severity::Info->rank())->toBe(1)
        ->and(Severity::Low->rank())->toBe(2)
        ->and(Severity::Medium->rank())->toBe(3)
        ->and(Severity::High->rank())->toBe(4)
        ->and(Severity::Critical->rank())->toBe(5)
        ->and(Severity::Unknown->rank())->toBeNull();

    expect(Severity::Critical->isAtLeast(Severity::Critical))->toBeTrue()
        ->and(Severity::High->isAtLeast(Severity::Critical))->toBeFalse()
        ->and(Severity::Unknown->isAtLeast(Severity::Low))->toBeFalse()
        ->and(Severity::Low->isAtLeast(Severity::Unknown))->toBeFalse();
});
