<?php

declare(strict_types=1);

use StackScout\Configuration\CheckDefinition;
use StackScout\Configuration\Duration;
use StackScout\Configuration\IncludeDefaultChecks;
use StackScout\Configuration\IncompleteHandling;
use StackScout\Configuration\Interval;
use StackScout\Configuration\Policy;
use StackScout\Configuration\ProjectConfiguration;
use StackScout\Engine\ProviderRegistry;
use StackScout\Findings\Severity;
use StackScout\Lifecycle\ModelLifecycleProvider;

function defaultCheckConfiguration(array $checks): ProjectConfiguration
{
    return new ProjectConfiguration(1, new Policy(
        Severity::Critical,
        Severity::Critical,
        IncompleteHandling::Warn,
        IncompleteHandling::Fail,
    ), $checks);
}

it('adds lifecycle discovery when an existing configuration does not mention it', function () {
    $configuration = defaultCheckConfiguration([
        'security.composer' => new CheckDefinition(
            'security.composer',
            'composer-audit',
            true,
            Interval::parse('24h'),
            Duration::parse('30s'),
            ['composer.lock'],
            ['scope' => 'all'],
        ),
    ]);

    $updated = (new IncludeDefaultChecks)->apply(
        $configuration,
        new ProviderRegistry([new ModelLifecycleProvider]),
    );
    $check = $updated->checks['lifecycle.models'];

    expect($updated->checks)->toHaveKey('security.composer')
        ->and($check->provider)->toBe('model-lifecycle')
        ->and($check->enabled)->toBeTrue()
        ->and($check->interval->duration?->seconds)->toBe(86400)
        ->and($check->timeout->seconds)->toBe(15)
        ->and($check->invalidateOn)->toBe(['composer.json', 'package.json'])
        ->and($check->options)->toBe([]);
});

it('preserves an explicit lifecycle check, including one that is disabled', function () {
    $disabled = new CheckDefinition(
        'lifecycle.models',
        'model-lifecycle',
        false,
        Interval::parse('7d'),
        Duration::parse('15s'),
        ['composer.json'],
        ['providers' => ['openai']],
    );

    $updated = (new IncludeDefaultChecks)->apply(
        defaultCheckConfiguration(['lifecycle.models' => $disabled]),
        new ProviderRegistry([new ModelLifecycleProvider]),
    );

    expect($updated->checks['lifecycle.models']->enabled)->toBeFalse()
        ->and($updated->checks['lifecycle.models']->interval->duration?->seconds)->toBe(604800)
        ->and($updated->checks['lifecycle.models']->options)->toBe(['providers' => ['openai']]);
});

it('does not add lifecycle discovery when the provider is not registered', function () {
    $configuration = defaultCheckConfiguration([]);

    $updated = (new IncludeDefaultChecks)->apply($configuration, new ProviderRegistry([]));

    expect($updated->checks)->toBe([]);
});
