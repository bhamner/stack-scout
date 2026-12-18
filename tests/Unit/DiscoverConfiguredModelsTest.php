<?php

declare(strict_types=1);

use StackScout\Lifecycle\AiDiscovery;
use StackScout\Lifecycle\AiIntegration;
use StackScout\Lifecycle\AiPackageKind;
use StackScout\Lifecycle\AiPackageOrigin;
use StackScout\Lifecycle\DiscoverConfiguredModels;
use StackScout\Lifecycle\ModelLifecycleOptions;
use Tests\Support\MapEnvironment;

function configuredIntegration(string $package, AiPackageKind $kind, array $providers): AiIntegration
{
    return new AiIntegration(
        'composer',
        $package,
        $kind,
        AiPackageOrigin::Official,
        $providers,
        false,
        false,
        $kind === AiPackageKind::MultiProvider,
        'https://example.test/'.$package,
        false,
    );
}

it('reads recognized model variables and ignores empty values', function () {
    $root = aiRoot();
    file_put_contents($root.'/.env', "OPENAI_MODEL=\nANTHROPIC_MODEL=\"claude-sonnet-4-5\"\nUNRELATED_TOKEN=do-not-leak-this-value\n");
    $discovery = AiDiscovery::found([
        configuredIntegration('openai-php/client', AiPackageKind::Provider, ['openai']),
        configuredIntegration('anthropic-ai/sdk', AiPackageKind::Provider, ['anthropic']),
    ]);

    try {
        $configuration = (new DiscoverConfiguredModels(new MapEnvironment([
            'OPENAI_MODEL' => '   ',
        ])))->discover($root, $discovery, ModelLifecycleOptions::from([]));

        expect($configuration->modelIds('openai'))->toBe([])
            ->and($configuration->modelIds('anthropic'))->toBe(['claude-sonnet-4-5'])
            ->and($configuration->unconfiguredProviders)->toBe(['openai'])
            ->and(json_encode($configuration))->not->toContain('do-not-leak-this-value');
    } finally {
        removeAiRoot($root);
    }
});

it('lets a process value replace .env and accepts several models in one variable', function () {
    $root = aiRoot();
    file_put_contents($root.'/.env', "OPENAI_MODEL=gpt-4o-mini\n");
    $discovery = AiDiscovery::found([
        configuredIntegration('openai-php/client', AiPackageKind::Provider, ['openai']),
    ]);

    try {
        $configuration = (new DiscoverConfiguredModels(new MapEnvironment([
            'OPENAI_MODEL' => 'gpt-4o, gpt-4o-mini',
        ])))->discover($root, $discovery, ModelLifecycleOptions::from([]));

        expect($configuration->modelIds('openai'))->toBe(['gpt-4o', 'gpt-4o-mini'])
            ->and($configuration->unconfiguredProviders)->toBe([]);
    } finally {
        removeAiRoot($root);
    }
});

it('uses a custom variable list and does not assume every multi-provider target is used', function () {
    $root = aiRoot();
    $discovery = AiDiscovery::found([
        configuredIntegration('laravel/ai', AiPackageKind::MultiProvider, ['openai', 'anthropic', 'gemini']),
    ]);
    $options = ModelLifecycleOptions::from([
        'models' => ['openai' => ['env:APP_OPENAI_MODEL']],
    ]);

    try {
        $configuration = (new DiscoverConfiguredModels(new MapEnvironment([
            'OPENAI_MODEL' => 'gpt-4o',
            'APP_OPENAI_MODEL' => 'gpt-4o-mini',
            'ANTHROPIC_MODEL' => '',
            'GEMINI_MODEL' => '',
        ])))->discover($root, $discovery, $options);

        expect($configuration->monitoredProviders())->toBe(['openai'])
            ->and($configuration->modelIds('openai'))->toBe(['gpt-4o', 'gpt-4o-mini'])
            ->and($configuration->modelIds('anthropic'))->toBe([])
            ->and($configuration->unconfiguredProviders)->toBe([])
            ->and($configuration->multiWithoutModel)->toBe([]);
    } finally {
        removeAiRoot($root);
    }
});
