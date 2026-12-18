<?php

declare(strict_types=1);

use StackScout\Findings\Observation;
use StackScout\Findings\Severity;
use StackScout\Findings\Source;
use StackScout\Lifecycle\BuildModelRetirementFindings;
use StackScout\Lifecycle\ConfiguredModel;
use StackScout\Lifecycle\LifecycleSeverityThresholds;
use StackScout\Lifecycle\ModelConfiguration;

function retirementConfiguration(ConfiguredModel ...$models): ModelConfiguration
{
    return new ModelConfiguration(array_values($models), [], [], [], null);
}

/**
 * @return list<Observation>
 */
function precisionObservations(): array
{
    $contents = file_get_contents(dirname(__DIR__).'/Fixtures/lifecycle/precisions.json');
    $rows = json_decode((string) $contents, true);
    $observations = [];

    foreach (is_array($rows) ? $rows : [] as $row) {
        if (! is_array($row)) {
            continue;
        }

        $observations[] = new Observation(
            'model_lifecycle',
            'openai',
            is_string($row['model_id'] ?? null) ? $row['model_id'] : '',
            'openai-api',
            is_string($row['status'] ?? null) ? $row['status'] : '',
            is_string($row['retirement_date'] ?? null) ? $row['retirement_date'] : null,
            is_string($row['date_precision'] ?? null) ? $row['date_precision'] : '',
            null,
            true,
            new Source('openai-models', 'https://api.openai.com/v1/models'),
            is_string($row['replacement'] ?? null) ? $row['replacement'] : null,
        );
    }

    return $observations;
}

it('collapses duplicate model ids and records every discovery variable', function () {
    $observation = new Observation(
        'model_lifecycle',
        'openai',
        'gpt-4o',
        'openai-api',
        'deprecated',
        '2026-01-08',
        'confirmed',
        'system',
        true,
        new Source('openai-models', 'https://api.openai.com/v1/models'),
    );
    $findings = (new BuildModelRetirementFindings)->build(
        'lifecycle.models',
        retirementConfiguration(
            new ConfiguredModel('openai', 'gpt-4o', 'OPENAI_MODEL'),
            new ConfiguredModel('openai', 'gpt-4o', 'APP_OPENAI_MODEL'),
            new ConfiguredModel('openai', 'missing-model', 'OPENAI_MODEL'),
        ),
        [$observation],
        new DateTimeImmutable('2026-01-01T12:00:00Z'),
        new LifecycleSeverityThresholds,
    );

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->resource->name)->toBe('gpt-4o')
        ->and($findings[0]->resource->ecosystem)->toBe('openai')
        ->and($findings[0]->evidence->aliases)->toBe(['OPENAI_MODEL', 'APP_OPENAI_MODEL'])
        ->and($findings[0]->severity)->toBe(Severity::Critical)
        ->and($findings[0]->remediation)->toBeNull()
        ->and($findings[0]->source->url)->toBe('https://api.openai.com/v1/models');
});

it('keeps confirmed, tentative, and earliest dates distinct', function () {
    $findings = (new BuildModelRetirementFindings)->build(
        'lifecycle.models',
        retirementConfiguration(
            new ConfiguredModel('openai', 'tentative-soon', 'OPENAI_MODEL'),
            new ConfiguredModel('openai', 'tentative-passed', 'OPENAI_MODEL'),
            new ConfiguredModel('openai', 'earliest-open', 'OPENAI_MODEL'),
            new ConfiguredModel('openai', 'earliest-passed', 'OPENAI_MODEL'),
            new ConfiguredModel('openai', 'earliest-deprecated', 'OPENAI_MODEL'),
            new ConfiguredModel('openai', 'deprecated-undated', 'OPENAI_MODEL'),
            new ConfiguredModel('openai', 'retired-model', 'OPENAI_MODEL'),
            new ConfiguredModel('openai', 'legacy-date', 'OPENAI_MODEL'),
            new ConfiguredModel('openai', 'not-in-catalog', 'OPENAI_MODEL'),
        ),
        precisionObservations(),
        new DateTimeImmutable('2026-01-01T12:00:00Z'),
        new LifecycleSeverityThresholds,
    );
    $byName = [];

    foreach ($findings as $finding) {
        $byName[$finding->resource->name] = $finding;
    }

    expect($byName)->not->toHaveKey('not-in-catalog')
        ->and($byName['tentative-soon']->severity)->toBe(Severity::High)
        ->and($byName['tentative-soon']->title)->toContain('not confirmed')
        ->and($byName['tentative-passed']->severity)->toBe(Severity::High)
        ->and($byName['tentative-passed']->title)->toContain('not a confirmed retirement')
        ->and($byName['earliest-open']->severity)->toBe(Severity::Info)
        ->and($byName['earliest-open']->title)->toContain('Not scheduled to shut down before')
        ->and($byName['earliest-passed']->severity)->toBe(Severity::Low)
        ->and($byName['earliest-deprecated']->severity)->toBe(Severity::Medium)
        ->and($byName['deprecated-undated']->severity)->toBe(Severity::Medium)
        ->and($byName['deprecated-undated']->title)->toBe('Deprecated. No shutdown date was announced.')
        ->and($byName['deprecated-undated']->remediation?->preferredVersion)->toBe('gpt-4.1')
        ->and($byName['retired-model']->severity)->toBe(Severity::Critical)
        ->and($byName['retired-model']->title)->toContain('Confirmed retirement.')
        ->and($byName['legacy-date']->evidence->datePrecision)->toBe('confirmed')
        ->and($byName['legacy-date']->severity)->toBe(Severity::Critical);
});
