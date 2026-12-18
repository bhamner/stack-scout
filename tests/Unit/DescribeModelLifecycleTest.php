<?php

declare(strict_types=1);

use StackScout\Findings\Category;
use StackScout\Findings\Evidence;
use StackScout\Findings\Finding;
use StackScout\Findings\ReportState;
use StackScout\Findings\Resource;
use StackScout\Findings\ResourceType;
use StackScout\Findings\Severity;
use StackScout\Findings\Source;
use StackScout\Lifecycle\DescribeModelLifecycle;
use StackScout\Lifecycle\LifecycleSeverityThresholds;

function lifecycleFinding(string $status, ?string $date, string $precision): Finding
{
    return new Finding(
        'lifecycle.models:model-retirement:abc',
        'lifecycle.models',
        Category::ModelLifecycle,
        Severity::Info,
        new Resource(ResourceType::Model, 'gpt-4o', 'openai'),
        'Lifecycle',
        new Evidence(null, ['OPENAI_MODEL'], $status, null, null, null, $precision),
        new Source('openai-models', 'https://api.openai.com/v1/models'),
        null,
        null,
        new DateTimeImmutable('2026-01-01T12:00:00Z'),
        $date === null ? null : new DateTimeImmutable($date.'T00:00:00Z'),
        ReportState::Fresh,
    );
}

it('counts shutdown proximity in utc calendar days', function () {
    $describe = new DescribeModelLifecycle;
    $now = new DateTimeImmutable('2026-01-01T12:00:00Z');

    expect($describe->daysUntil('2026-01-01', $now))->toBe(0)
        ->and($describe->daysUntil('2026-01-08', $now))->toBe(7)
        ->and($describe->daysUntil('2026-01-09', $now))->toBe(8)
        ->and($describe->daysUntil('2026-01-31', $now))->toBe(30)
        ->and($describe->daysUntil('2026-02-01', $now))->toBe(31)
        ->and($describe->daysUntil('2026-04-01', $now))->toBe(90)
        ->and($describe->daysUntil('2026-04-02', $now))->toBe(91)
        ->and($describe->daysUntil('2025-12-31', $now))->toBe(-1);
});

it('applies confirmed shutdown thresholds at the exact boundaries', function (int $days, Severity $severity) {
    $severityFor = (new DescribeModelLifecycle)->severity('deprecated', $days, 'confirmed', new LifecycleSeverityThresholds);

    expect($severityFor)->toBe($severity);
})->with([
    'passed' => [-1, Severity::Critical],
    'today' => [0, Severity::Critical],
    '7 days' => [7, Severity::Critical],
    '8 days' => [8, Severity::High],
    '30 days' => [30, Severity::High],
    '31 days' => [31, Severity::Medium],
    '90 days' => [90, Severity::Medium],
    '91 days' => [91, Severity::Low],
]);

it('lowers tentative dates by one severity and does not treat earliest dates as deadlines', function (string $status, ?int $days, string $precision, Severity $severity) {
    $result = (new DescribeModelLifecycle)->severity($status, $days, $precision, new LifecycleSeverityThresholds);

    expect($result)->toBe($severity);
})->with([
    'tentative within 7 days' => ['deprecated', 7, 'tentative', Severity::High],
    'tentative passed' => ['deprecated', -1, 'tentative', Severity::High],
    'tentative far away' => ['deprecated', 91, 'tentative', Severity::Low],
    'earliest still ahead' => ['unknown', 7, 'earliest', Severity::Info],
    'earliest passed' => ['unknown', -1, 'earliest', Severity::Low],
    'earliest and deprecated' => ['deprecated', 7, 'earliest', Severity::Medium],
    'deprecated without a date' => ['deprecated', null, 'unknown', Severity::Medium],
    'unverified' => ['unknown', null, 'unknown', Severity::Info],
    'confirmed retirement' => ['retired', null, 'unknown', Severity::Critical],
]);

it('honors custom threshold boundaries', function () {
    $thresholds = new LifecycleSeverityThresholds(1, 2, 3);
    $describe = new DescribeModelLifecycle;

    expect($describe->severity('deprecated', 1, 'confirmed', $thresholds))->toBe(Severity::Critical)
        ->and($describe->severity('deprecated', 2, 'confirmed', $thresholds))->toBe(Severity::High)
        ->and($describe->severity('deprecated', 3, 'confirmed', $thresholds))->toBe(Severity::Medium)
        ->and($describe->severity('deprecated', 4, 'confirmed', $thresholds))->toBe(Severity::Low);
});

it('rejects a threshold map that does not increase', function () {
    expect(fn () => LifecycleSeverityThresholds::from(['critical_days' => 30, 'high_days' => 7, 'medium_days' => 90]))
        ->toThrow(InvalidArgumentException::class);
});

it('rewrites a cached countdown without keeping the stored severity', function () {
    $describe = new DescribeModelLifecycle;
    $finding = lifecycleFinding('deprecated', '2026-01-09', 'confirmed');
    $first = $describe->present($finding, new DateTimeImmutable('2026-01-01T12:00:00Z'), new LifecycleSeverityThresholds);
    $second = $describe->present($first, new DateTimeImmutable('2026-01-02T11:00:00Z'), new LifecycleSeverityThresholds);

    expect($first->severity)->toBe(Severity::High)
        ->and($first->title)->toBe('Shuts down 2026-01-09 · 8 days remaining.')
        ->and($second->severity)->toBe(Severity::Critical)
        ->and($second->title)->toBe('Shuts down 2026-01-09 · 7 days remaining.')
        ->and($second->deadline?->format('Y-m-d'))->toBe('2026-01-09');
});
