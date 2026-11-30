<?php

declare(strict_types=1);

use StackScout\Findings\Finding;
use StackScout\Findings\Severity;
use Tests\Support\SampleFinding;

it('builds a stable id from the check, rule, resource, and version', function () {
    $finding = SampleFinding::make();

    expect($finding->id)->toBe('security.composer:EXAMPLE-001:example/http-client:1.2.0')
        ->and(SampleFinding::make(version: '1.2.1')->id)->not->toBe($finding->id)
        ->and($finding->severity)->toBe(Severity::Critical);
});

it('keeps an unknown normalized severity when the source text differs', function () {
    $finding = SampleFinding::make(severity: Severity::Unknown, sourceSeverity: 'critical');

    expect($finding->severity)->toBe(Severity::Unknown)
        ->and($finding->evidence->sourceSeverity)->toBe('critical');
});

it('rejects timestamps that are not UTC', function () {
    $local = new DateTimeImmutable('2026-01-01T12:00:00', new DateTimeZone('America/Chicago'));
    $resourceFinding = SampleFinding::make();

    expect(fn () => new Finding(
        $resourceFinding->id,
        $resourceFinding->checkId,
        $resourceFinding->category,
        $resourceFinding->severity,
        $resourceFinding->resource,
        $resourceFinding->title,
        $resourceFinding->evidence,
        $resourceFinding->source,
        $resourceFinding->remediation,
        $local,
        $resourceFinding->observedAt,
        null,
        $resourceFinding->freshness,
    ))->toThrow(InvalidArgumentException::class, 'UTC');
});
