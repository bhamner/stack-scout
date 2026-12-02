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
        ->and($record->unresolvedFindings()[0]->id)->toBe($critical->id)
        ->and($record->lastAttempt)->toBe($partial)
        ->and($record->lastComplete)->not->toBe($partial);
});

it('keeps partial findings that a later incomplete attempt omits', function () {
    $critical = SampleFinding::make();
    $partialFinding = SampleFinding::make(rule: 'EXAMPLE-002');
    $laterFinding = SampleFinding::make(rule: 'EXAMPLE-003');
    $observed = new DateTimeImmutable('2026-01-01T12:00:00Z');

    $record = (new CheckRecord(null, null, null))
        ->recordAttempt(new CheckSnapshot(SampleFinding::completeWith($critical), 'fingerprint-a', 'synthetic-1', $observed))
        ->recordAttempt(new CheckSnapshot(SampleFinding::partialWith([$partialFinding]), 'fingerprint-a', 'synthetic-1', $observed->modify('+1 hour')))
        ->recordAttempt(new CheckSnapshot(SampleFinding::partialWith([$laterFinding]), 'fingerprint-a', 'synthetic-1', $observed->modify('+2 hours')));

    expect(array_map(fn ($finding) => $finding->id, $record->unresolvedFindings()))->toBe([
        $critical->id,
        $partialFinding->id,
        $laterFinding->id,
    ]);
});

it('lets a complete result resolve findings that partial results omitted', function () {
    $critical = SampleFinding::make();
    $other = SampleFinding::make(rule: 'EXAMPLE-002');
    $observed = new DateTimeImmutable('2026-01-01T12:00:00Z');

    $record = (new CheckRecord(null, null, null))
        ->recordAttempt(new CheckSnapshot(SampleFinding::completeWith($critical), 'fingerprint-a', 'synthetic-1', $observed))
        ->recordAttempt(new CheckSnapshot(SampleFinding::partialWith([$other]), 'fingerprint-a', 'synthetic-1', $observed->modify('+1 hour')))
        ->recordAttempt(new CheckSnapshot(SampleFinding::completeWith($other), 'fingerprint-b', 'synthetic-1', $observed->modify('+2 hours')));

    expect(array_map(fn ($finding) => $finding->id, $record->unresolvedFindings()))->toBe([$other->id]);
});
