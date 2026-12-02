<?php

declare(strict_types=1);

use StackScout\Configuration\InitializeProject;
use StackScout\Configuration\InvalidConfiguration;
use StackScout\Configuration\ParseProjectConfiguration;
use StackScout\Engine\Applicability;
use StackScout\Engine\ProviderRegistry;
use Tests\Support\RegisteredCheckTemplate;
use Tests\Support\SampleFinding;
use Tests\Support\SyntheticProvider;

function initializationRoot(): string
{
    $root = sys_get_temp_dir().'/stack-scout-'.bin2hex(random_bytes(4));
    mkdir($root);

    return $root;
}

function removeInitializationRoot(string $root): void
{
    foreach (scandir($root) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }

        $path = $root.'/'.$name;

        if (is_link($path) || is_file($path)) {
            unlink($path);
        }
    }

    rmdir($root);
}

it('writes valid configuration without enabling an unregistered provider', function () {
    $root = initializationRoot();
    file_put_contents($root.'/composer.json', "{}\n");
    file_put_contents($root.'/package-lock.json', "{}\n");

    try {
        $result = (new InitializeProject(new ProviderRegistry([]), [new RegisteredCheckTemplate]))->execute($root);
        $parsed = (new ParseProjectConfiguration)->parse((string) file_get_contents($root.'/stack-scout.yaml'));

        expect($result->manifests)->toBe(['composer.json', 'package-lock.json'])
            ->and($result->enabledChecks)->toBe([])
            ->and($result->message)->toContain('composer.json')
            ->and($result->message)->toContain('package-lock.json')
            ->and($result->message)->toContain('No implemented provider was enabled.')
            ->and($result->message)->toContain('.stack-scout/')
            ->and($parsed->checks)->toBe([])
            ->and(is_dir($root.'/.stack-scout'))->toBeFalse()
            ->and(is_file($root.'/.gitignore'))->toBeFalse();
    } finally {
        removeInitializationRoot($root);
    }
});

it('enables a registered provider when its manifest is present', function () {
    $root = initializationRoot();
    file_put_contents($root.'/composer.json', "{}\n");
    $registry = new ProviderRegistry([
        new SyntheticProvider(SampleFinding::partialWithoutFindings(), Applicability::applicable()),
    ]);

    try {
        $result = (new InitializeProject($registry, [new RegisteredCheckTemplate]))->execute($root);
        $parsed = (new ParseProjectConfiguration)->parseFile($root);
        $check = $parsed->checks['example.synthetic'];

        expect($result->enabledChecks)->toBe(['example.synthetic'])
            ->and($check->provider)->toBe('synthetic')
            ->and($check->enabled)->toBeTrue()
            ->and($check->interval->duration?->seconds)->toBe(86400)
            ->and($check->options)->toBe(['scope' => 'all', 'include_dev' => true])
            ->and($check->invalidateOn)->toBe(['composer.lock']);

        $before = file_get_contents($root.'/stack-scout.yaml');

        expect(fn () => (new InitializeProject($registry, [new RegisteredCheckTemplate]))->execute($root))
            ->toThrow(InvalidConfiguration::class, 'already exists')
            ->and(file_get_contents($root.'/stack-scout.yaml'))->toBe($before);
    } finally {
        removeInitializationRoot($root);
    }
});

it('ignores a manifest symlink that leaves the project root', function () {
    $root = initializationRoot();
    $outside = initializationRoot();
    file_put_contents($outside.'/composer.json', "{}\n");
    symlink($outside.'/composer.json', $root.'/composer.json');

    try {
        $result = (new InitializeProject(new ProviderRegistry([])))->execute($root);

        expect($result->manifests)->toBe([])
            ->and($result->message)->toContain('No Composer or npm manifest was found.');
    } finally {
        removeInitializationRoot($root);
        removeInitializationRoot($outside);
    }
});

it('refuses to replace an existing configuration symlink', function () {
    $root = initializationRoot();
    $outside = initializationRoot();
    file_put_contents($outside.'/other.yaml', "version: 1\n");
    symlink($outside.'/other.yaml', $root.'/stack-scout.yaml');

    try {
        expect(fn () => (new InitializeProject(new ProviderRegistry([])))->execute($root))
            ->toThrow(InvalidConfiguration::class, 'already exists')
            ->and(is_link($root.'/stack-scout.yaml'))->toBeTrue()
            ->and(file_get_contents($outside.'/other.yaml'))->toBe("version: 1\n");
    } finally {
        removeInitializationRoot($root);
        removeInitializationRoot($outside);
    }
});
