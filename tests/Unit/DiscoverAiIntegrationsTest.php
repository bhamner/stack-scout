<?php

declare(strict_types=1);

use StackScout\Lifecycle\AiPackageKind;
use StackScout\Lifecycle\AiPackageOrigin;
use StackScout\Lifecycle\AiPackageRegistry;
use StackScout\Lifecycle\DiscoverAiIntegrations;

function aiRoot(): string
{
    $root = sys_get_temp_dir().'/stack-scout-ai-'.bin2hex(random_bytes(4));
    mkdir($root);

    return $root;
}

function removeAiRoot(string $root): void
{
    if (! is_dir($root)) {
        return;
    }

    $items = scandir($root) ?: [];

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $path = $root.'/'.$item;

        if (is_link($path) || is_file($path)) {
            unlink($path);

            continue;
        }

        removeAiRoot($path);
    }

    rmdir($root);
}

it('discovers official and community packages in a composer project', function () {
    $root = aiRoot();
    file_put_contents($root.'/composer.json', json_encode([
        'require' => [
            'php' => '^8.3',
            'openai-php/client' => '^0.22',
            'anthropic-ai/sdk' => '^1.22',
        ],
        'require-dev' => [
            'openai-php/client' => '^0.22',
            'google-gemini-php/client' => '^2.8',
        ],
    ], JSON_THROW_ON_ERROR));

    try {
        $discovery = (new DiscoverAiIntegrations)->discover($root);
        $byName = [];

        foreach ($discovery->integrations as $integration) {
            $byName[$integration->package] = $integration;
        }

        expect($discovery->readable)->toBeTrue()
            ->and(array_keys($byName))->toBe(['anthropic-ai/sdk', 'google-gemini-php/client', 'openai-php/client'])
            ->and($byName['openai-php/client']->origin)->toBe(AiPackageOrigin::Community)
            ->and($byName['openai-php/client']->kind)->toBe(AiPackageKind::Provider)
            ->and($byName['openai-php/client']->dev)->toBeFalse()
            ->and($byName['anthropic-ai/sdk']->origin)->toBe(AiPackageOrigin::Official)
            ->and($byName['google-gemini-php/client']->dev)->toBeTrue()
            ->and($discovery->providers)->toBe(['openai', 'anthropic', 'gemini'])
            ->and($discovery->contactableProviders)->toBe(['openai', 'anthropic', 'gemini']);
    } finally {
        removeAiRoot($root);
    }
});

it('discovers npm packages including optional dependencies and ignores peers', function () {
    $root = aiRoot();
    file_put_contents($root.'/package.json', json_encode([
        'dependencies' => ['openai' => '^4.0.0'],
        'devDependencies' => ['@ai-sdk/anthropic' => '^4.0.0'],
        'optionalDependencies' => ['@google/generative-ai' => '^0.24.0'],
        'peerDependencies' => ['ai' => '^7.0.0'],
    ], JSON_THROW_ON_ERROR));

    try {
        $discovery = (new DiscoverAiIntegrations)->discover($root);
        $byName = [];

        foreach ($discovery->integrations as $integration) {
            $byName[$integration->package] = $integration;
        }

        expect(array_keys($byName))->toBe(['@ai-sdk/anthropic', '@google/generative-ai', 'openai'])
            ->and($byName['openai']->origin)->toBe(AiPackageOrigin::Official)
            ->and($byName['openai']->dev)->toBeFalse()
            ->and($byName['@ai-sdk/anthropic']->dev)->toBeTrue()
            ->and($byName['@google/generative-ai']->optional)->toBeTrue()
            ->and($byName['@google/generative-ai']->legacy)->toBeTrue()
            ->and($discovery->contactableProviders)->toBe(['openai', 'anthropic', 'gemini']);
    } finally {
        removeAiRoot($root);
    }
});

it('discovers mixed projects and treats multi-provider packages as potential providers only', function () {
    $root = aiRoot();
    file_put_contents($root.'/composer.json', json_encode([
        'require' => ['laravel/ai' => '^1.6', 'laravel/framework' => '^13.0'],
    ], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/package.json', json_encode([
        'dependencies' => ['ai' => '^7.0.0', '@ai-sdk/openai' => '^4.0.0'],
    ], JSON_THROW_ON_ERROR));

    try {
        $discovery = (new DiscoverAiIntegrations)->discover($root);

        expect($discovery->providers)->toBe(['openai', 'anthropic', 'gemini'])
            ->and($discovery->contactableProviders)->toBe(['openai'])
            ->and($discovery->integrations[0]->package)->toBe('laravel/ai')
            ->and($discovery->integrations[0]->kind)->toBe(AiPackageKind::MultiProvider)
            ->and($discovery->integrations[0]->additionalProvidersUnmonitored)->toBeTrue();
    } finally {
        removeAiRoot($root);
    }
});

it('finds nothing when a project has no recognized AI package', function () {
    $root = aiRoot();
    file_put_contents($root.'/composer.json', json_encode([
        'require' => ['laravel/framework' => '^13.0'],
    ], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/package.json', json_encode([
        'dependencies' => ['left-pad' => '1.0.0', 'not-openai' => '1.0.0'],
    ], JSON_THROW_ON_ERROR));

    try {
        $discovery = (new DiscoverAiIntegrations)->discover($root);

        expect($discovery->readable)->toBeTrue()
            ->and($discovery->integrations)->toBe([])
            ->and($discovery->providers)->toBe([])
            ->and($discovery->contactableProviders)->toBe([]);
    } finally {
        removeAiRoot($root);
    }
});

it('does not treat an invalid manifest as an empty integration list', function () {
    $root = aiRoot();
    file_put_contents($root.'/composer.json', '{');

    try {
        $discovery = (new DiscoverAiIntegrations)->discover($root);

        expect($discovery->readable)->toBeFalse()
            ->and($discovery->failure?->code)->toBe('composer_manifest_invalid');
    } finally {
        removeAiRoot($root);
    }
});

it('matches registry entries exactly', function () {
    $registry = new AiPackageRegistry;

    expect($registry->match('composer', 'OpenAI-PHP/Client')?->name)->toBe('openai-php/client')
        ->and($registry->match('composer', 'openai-php/client-extra'))->toBeNull()
        ->and($registry->match('npm', 'ai')?->kind)->toBe(AiPackageKind::MultiProvider)
        ->and($registry->match('npm', 'ai-sdk'))->toBeNull()
        ->and($registry->match('npm', '@ai-sdk/openai')?->providers)->toBe(['openai'])
        ->and($registry->match('composer', 'prism-php/prism')?->origin)->toBe(AiPackageOrigin::Community)
        ->and($registry->match('composer', 'laravel/ai')?->origin)->toBe(AiPackageOrigin::Official);
});
