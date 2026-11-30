<?php

declare(strict_types=1);

use StackScout\Engine\CheckRecord;
use StackScout\Engine\CheckSnapshot;
use StackScout\Findings\Severity;
use Tests\Support\SampleFinding;

it('preserves the last complete critical when a later attempt is partial', function () {
    $critical = SampleFinding::make();
    $complete = new CheckSnapshot(
        SampleFinding::completeWith($critical),
        'fingerprint-a',
        'synthetic-1',
        new DateTimeImmutable('2026-01-01T12:00:00Z'),
    );
    $partial = new CheckSnapshot(
        SampleFinding::partialWithoutFindings(),
        'fingerprint-a',
        'synthetic-1',
        new DateTimeImmutable('2026-01-01T13:00:00Z'),
    );

    $record = (new CheckRecord(null, null, null))
        ->recordAttempt($complete)
        ->recordAttempt($partial);

    expect($record->lastComplete?->result->findings[0]->id)->toBe($critical->id)
        ->and($record->lastComplete?->result->findings[0]->severity)->toBe(Severity::Critical)
        ->and($record->lastAttempt)->toBe($partial)
        ->and($record->lastComplete)->not->toBe($partial);
});
