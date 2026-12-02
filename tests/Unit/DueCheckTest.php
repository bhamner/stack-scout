<?php

declare(strict_types=1);

use StackScout\Configuration\CheckDefinition;
use StackScout\Configuration\Duration;
use StackScout\Configuration\Interval;
use StackScout\Engine\Applicability;
use StackScout\Engine\CheckRecord;
use StackScout\Engine\CheckSnapshot;
use StackScout\Engine\DecideCheckExecution;
use StackScout\Engine\DueReason;
use StackScout\Engine\FailureCooldown;
use StackScout\Findings\ReportState;
use Tests\Support\SampleFinding;
use Tests\Support\SyntheticProvider;

function dueDefinition(string $interval = '24h', bool $enabled = true): CheckDefinition
{
    return new CheckDefinition(
        'example.synthetic',
        'synthetic',
        $enabled,
        Interval::parse($interval),
        Duration::parse('30s'),
        [],
        [],
    );
}

function dueProvider(bool $offline = true, string $revision = 'synthetic-1'): SyntheticProvider
{
    return new SyntheticProvider(
        SampleFinding::partialWithoutFindings(),
        Applicability::applicable(),
        [],
        $revision,
        $offline,
    );
}

function dueRecord(string $fingerprint, string $observed, bool $complete = true, ?string $retryAfter = null, string $revision = 'synthetic-1'): CheckRecord
{
    $at = new DateTimeImmutable($observed);
    $result = $complete ? SampleFinding::completeWith(SampleFinding::make()) : SampleFinding::partialWithoutFindings();
    $record = (new CheckRecord(null, null, null))->recordAttempt(new CheckSnapshot($result, $fingerprint, $revision, $at));

    if ($retryAfter === null) {
        return $record;
    }

    return $record->withRetryAfter(new DateTimeImmutable($retryAfter));
}

it('bounds failure cooldown without sleeping', function () {
    $now = new DateTimeImmutable('2026-01-01T12:00:00Z');

    expect(FailureCooldown::until($now)->format(DateTimeImmutable::ATOM))->toBe('2026-01-01T12:05:00+00:00')
        ->and(FailureCooldown::until($now, $now->modify('+10 minutes'))->format(DateTimeImmutable::ATOM))->toBe('2026-01-01T12:10:00+00:00')
        ->and(FailureCooldown::until($now, $now->modify('+1 minute'))->format(DateTimeImmutable::ATOM))->toBe('2026-01-01T12:05:00+00:00')
        ->and(FailureCooldown::until($now, $now->modify('+48 hours'))->format(DateTimeImmutable::ATOM))->toBe('2026-01-02T12:00:00+00:00');
});

it('decides whether a check is due', function (DueReason $reason, bool $execute, bool $reusable, ReportState $state, array $arguments) {
    $decision = (new DecideCheckExecution)->decide(...$arguments);

    expect($decision->reason)->toBe($reason)
        ->and($decision->execute)->toBe($execute)
        ->and($decision->reusable)->toBe($reusable)
        ->and($decision->state)->toBe($state);
})->with(function () {
    $now = new DateTimeImmutable('2026-01-02T12:00:00Z');
    $before = new DateTimeImmutable('2026-01-02T11:59:59Z');
    $provider = dueProvider();
    $fresh = dueRecord('fp', '2026-01-01T12:00:00Z');

    return [
        'first execution' => [DueReason::FirstExecution, true, false, ReportState::NotChecked, [dueDefinition(), $provider, Applicability::applicable(), null, 'fp', $now, false, false]],
        'fresh cache' => [DueReason::Fresh, false, true, ReportState::Cached, [dueDefinition(), $provider, Applicability::applicable(), $fresh, 'fp', $before, false, false]],
        'exact expiry' => [DueReason::Expired, true, false, ReportState::Stale, [dueDefinition(), $provider, Applicability::applicable(), $fresh, 'fp', $now, false, false]],
        'changed inputs' => [DueReason::InputsChanged, true, false, ReportState::Stale, [dueDefinition(), $provider, Applicability::applicable(), $fresh, 'fp-new', $before, false, false]],
        'always' => [DueReason::Always, true, false, ReportState::Stale, [dueDefinition('always'), $provider, Applicability::applicable(), $fresh, 'fp', $before, false, false]],
        'manual' => [DueReason::Manual, false, false, ReportState::Skipped, [dueDefinition('manual'), $provider, Applicability::applicable(), $fresh, 'fp', $before, false, false]],
        'forced manual' => [DueReason::Forced, true, false, ReportState::Stale, [dueDefinition('manual'), $provider, Applicability::applicable(), $fresh, 'fp', $before, false, true]],
        'forced fresh' => [DueReason::Forced, true, false, ReportState::Stale, [dueDefinition(), $provider, Applicability::applicable(), $fresh, 'fp', $before, false, true]],
        'disabled force' => [DueReason::Disabled, false, false, ReportState::Skipped, [dueDefinition(enabled: false), $provider, Applicability::applicable(), $fresh, 'fp', $before, false, true]],
        'inapplicable force' => [DueReason::Inapplicable, false, false, ReportState::Skipped, [dueDefinition(), $provider, Applicability::inapplicable('No manifest is present.'), $fresh, 'fp', $before, false, true]],
        'offline cached' => [DueReason::Offline, false, true, ReportState::Cached, [dueDefinition(), dueProvider(false), Applicability::applicable(), $fresh, 'fp', $before, true, true]],
        'offline missing' => [DueReason::Offline, false, false, ReportState::Unavailable, [dueDefinition(), dueProvider(false), Applicability::applicable(), null, 'fp', $now, true, false]],
        'offline local' => [DueReason::FirstExecution, true, false, ReportState::NotChecked, [dueDefinition(), $provider, Applicability::applicable(), null, 'fp', $now, true, false]],
        'clock reversal' => [DueReason::ClockReversal, true, false, ReportState::Stale, [dueDefinition(), $provider, Applicability::applicable(), dueRecord('fp', '2026-01-03T12:00:00Z'), 'fp', $now, false, false]],
        'revision' => [DueReason::InputsChanged, true, false, ReportState::Stale, [dueDefinition(), dueProvider(true, 'synthetic-2'), Applicability::applicable(), $fresh, 'fp', $before, false, false]],
        'cooldown' => [DueReason::Cooldown, false, false, ReportState::Stale, [dueDefinition('1h'), $provider, Applicability::applicable(), cooldownRecord(), 'fp', new DateTimeImmutable('2026-01-02T13:00:00Z'), false, false]],
        'cooldown keeps fresh result' => [DueReason::Fresh, false, true, ReportState::Cached, [dueDefinition(), $provider, Applicability::applicable(), freshDuringCooldown(), 'fp', new DateTimeImmutable('2026-01-02T12:12:00Z'), false, false]],
        'cooldown elapsed' => [DueReason::Expired, true, false, ReportState::Stale, [dueDefinition('1h'), $provider, Applicability::applicable(), cooldownRecord(), 'fp', new DateTimeImmutable('2026-01-02T13:10:00Z'), false, false]],
        'changed inputs bypass cooldown' => [DueReason::InputsChanged, true, false, ReportState::Stale, [dueDefinition('1h'), $provider, Applicability::applicable(), cooldownRecord(), 'fp-new', new DateTimeImmutable('2026-01-02T13:00:00Z'), false, false]],
        'force bypasses cooldown' => [DueReason::Forced, true, false, ReportState::Stale, [dueDefinition('1h'), $provider, Applicability::applicable(), cooldownRecord(), 'fp', new DateTimeImmutable('2026-01-02T13:00:00Z'), false, true]],
    ];
});

function cooldownRecord(): CheckRecord
{
    $complete = new CheckSnapshot(
        SampleFinding::completeWith(SampleFinding::make()),
        'fp',
        'synthetic-1',
        new DateTimeImmutable('2026-01-02T11:00:00Z'),
    );
    $failed = new CheckSnapshot(
        SampleFinding::partialWithoutFindings(),
        'fp',
        'synthetic-1',
        new DateTimeImmutable('2026-01-02T12:50:00Z'),
    );

    return (new CheckRecord(null, null, null))
        ->recordAttempt($complete)
        ->recordAttempt($failed)
        ->withRetryAfter(new DateTimeImmutable('2026-01-02T13:10:00Z'));
}

function freshDuringCooldown(): CheckRecord
{
    $complete = new CheckSnapshot(
        SampleFinding::completeWith(SampleFinding::make()),
        'fp',
        'synthetic-1',
        new DateTimeImmutable('2026-01-02T12:00:00Z'),
    );
    $failed = new CheckSnapshot(
        SampleFinding::partialWithoutFindings(),
        'fp',
        'synthetic-1',
        new DateTimeImmutable('2026-01-02T12:10:00Z'),
    );

    return (new CheckRecord(null, null, null))
        ->recordAttempt($complete)
        ->recordAttempt($failed)
        ->withRetryAfter(new DateTimeImmutable('2026-01-02T12:15:00Z'));
}
