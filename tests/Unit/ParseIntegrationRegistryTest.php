<?php

declare(strict_types=1);

use StackScout\Lifecycle\ModelLifecycleOptions;
use StackScout\Registry\ParseIntegrationRegistry;
use StackScout\Registry\RegistryRejected;

function registryFixture(string $name): string
{
    $contents = file_get_contents(dirname(__DIR__).'/Fixtures/registries/'.$name);

    return is_string($contents) ? $contents : '';
}

it('loads the bundled registry', function () {
    $contents = file_get_contents(dirname(__DIR__, 2).'/resources/registries/ai-integrations.json');
    $registry = (new ParseIntegrationRegistry)->parse(is_string($contents) ? $contents : '');
    $openai = $registry->match('composer', 'openai-php/client');
    $multi = $registry->match('npm', 'ai');

    expect($registry->schemaVersion)->toBe(1)
        ->and($registry->version)->toBe('2026.12.17')
        ->and($registry->ids())->toBe(['openai', 'anthropic', 'gemini'])
        ->and($registry->label('openai'))->toBe('OpenAI')
        ->and($registry->modelVariables('anthropic'))->toBe(['ANTHROPIC_MODEL'])
        ->and($openai?->origin->value)->toBe('community')
        ->and($openai?->kind->value)->toBe('provider')
        ->and($multi?->origin->value)->toBe('official')
        ->and($multi?->kind->value)->toBe('multi_provider')
        ->and($multi?->additionalProvidersUnmonitored)->toBeTrue()
        ->and($registry->match('npm', '@google/generative-ai')?->legacy)->toBeTrue()
        ->and($registry->contentHash())->toHaveLength(64);
});

it('rejects a malformed registry', function () {
    expect(fn () => (new ParseIntegrationRegistry)->parse(registryFixture('malformed.json')))
        ->toThrow(RegistryRejected::class, 'not JSON');
});

it('rejects an unsupported schema version', function () {
    expect(fn () => (new ParseIntegrationRegistry)->parse(registryFixture('unsupported-schema.json')))
        ->toThrow(RegistryRejected::class, 'unsupported');
});

it('rejects a registry that tries to declare an endpoint', function () {
    expect(fn () => (new ParseIntegrationRegistry)->parse(registryFixture('endpoint.json')))
        ->toThrow(RegistryRejected::class, 'not allowed');
});

it('rejects an oversized registry', function () {
    $body = str_repeat(' ', ParseIntegrationRegistry::MAX_BYTES + 1);

    expect(fn () => (new ParseIntegrationRegistry)->parse($body))
        ->toThrow(RegistryRejected::class, 'too large');
});

it('adds project packages and model variables without replacing a bundled package', function () {
    $contents = file_get_contents(dirname(__DIR__, 2).'/resources/registries/ai-integrations.json');
    $registry = (new ParseIntegrationRegistry)->parse(is_string($contents) ? $contents : '');
    $options = ModelLifecycleOptions::from([
        'models' => ['openai' => ['env:APP_OPENAI_MODEL']],
        'packages' => [[
            'ecosystem' => 'composer',
            'name' => 'acme/openai',
            'kind' => 'provider',
            'origin' => 'community',
            'providers' => ['openai'],
        ]],
    ]);
    $effective = $options->apply($registry);

    expect($effective->modelVariables('openai'))->toBe(['OPENAI_MODEL', 'APP_OPENAI_MODEL'])
        ->and($effective->match('composer', 'acme/openai')?->providers)->toBe(['openai'])
        ->and($effective->match('composer', 'openai-php/client')?->origin->value)->toBe('community');

    $collision = ModelLifecycleOptions::from([
        'packages' => [[
            'ecosystem' => 'composer',
            'name' => 'openai-php/client',
            'kind' => 'provider',
            'origin' => 'official',
            'providers' => ['openai'],
        ]],
    ]);

    expect(fn () => $collision->apply($registry))->toThrow(RegistryRejected::class, 'cannot replace');
});
