<?php

declare(strict_types=1);

use StackScout\Application;
use StackScout\Engine\FrozenClock;
use StackScout\Engine\ProviderRegistry;
use StackScout\Http\HttpExchange;
use StackScout\Lifecycle\DiscoverAiIntegrations;
use StackScout\Lifecycle\ModelLifecycleProvider;
use StackScout\Registry\RegistryLibrary;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\MapEnvironment;
use Tests\Support\ScriptedHttpTransport;

function registryCommandHome(): string
{
    $home = sys_get_temp_dir().'/stack-scout-registry-cmd-'.bin2hex(random_bytes(4));
    mkdir($home);

    return $home;
}

function registryCommandDocument(): string
{
    $contents = file_get_contents(dirname(__DIR__, 2).'/resources/registries/ai-integrations.json');
    $decoded = json_decode(is_string($contents) ? $contents : '', true, 32, JSON_THROW_ON_ERROR);
    $decoded['version'] = '2026.12.18';

    return json_encode($decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

/**
 * @return array{exit: int, json: array<string, mixed>, raw: string, error: string}
 */
function runRegistry(Application $application, string $action, array $options = []): array
{
    $tester = new CommandTester($application->find('registry'));
    $exit = $tester->execute(['action' => $action, ...$options], ['capture_stderr_separately' => true]);
    $raw = $tester->getDisplay();
    $decoded = json_decode($raw, true);

    return [
        'exit' => $exit,
        'json' => is_array($decoded) ? $decoded : [],
        'raw' => $raw,
        'error' => $tester->getErrorOutput(),
    ];
}

it('lists the bundled registry without a network request', function () {
    $home = registryCommandHome();
    $http = new ScriptedHttpTransport([]);
    $application = new Application(
        clock: new FrozenClock(new DateTimeImmutable('2026-01-01T12:00:00Z')),
        lockWaitSeconds: 0,
        registryHome: $home,
        registryHttp: $http,
    );

    try {
        $status = runRegistry($application, 'status', ['--format' => 'json']);
        $list = runRegistry($application, 'list');

        expect($status['exit'])->toBe(0)
            ->and($status['json']['source'])->toBe('bundled')
            ->and($status['json']['version'])->toBe('2026.12.17')
            ->and($status['json']['retrieved_at'])->toBeNull()
            ->and($status['json']['status'])->toBe('current')
            ->and($list['raw'])->toContain('Source: bundled')
            ->and($list['raw'])->toContain('openai-php/client')
            ->and($list['raw'])->toContain('community')
            ->and($list['raw'])->toContain('anthropic-ai/sdk')
            ->and($list['raw'])->toContain('official')
            ->and($http->requests)->toBe([]);
    } finally {
        removeRegistryCommandHome($home);
    }
});

it('updates, reports an unchanged registry, and resets to the bundle', function () {
    $home = registryCommandHome();
    $http = new ScriptedHttpTransport([
        new HttpExchange(200, registryCommandDocument(), headers: ['etag' => '"registry-1"']),
        new HttpExchange(304, '', headers: ['etag' => '"registry-1"']),
    ]);
    $application = new Application(
        clock: new FrozenClock(new DateTimeImmutable('2026-01-01T12:00:00Z')),
        lockWaitSeconds: 0,
        registryHome: $home,
        registryHttp: $http,
    );

    try {
        $offline = runRegistry($application, 'update', ['--offline' => true, '--format' => 'json']);
        $updated = runRegistry($application, 'update', ['--format' => 'json']);
        $unchanged = runRegistry($application, 'update', ['--format' => 'json']);
        $reset = runRegistry($application, 'reset');

        expect($offline['exit'])->toBe(0)
            ->and($offline['json']['status'])->toBe('offline')
            ->and($updated['exit'])->toBe(0)
            ->and($updated['json']['status'])->toBe('downloaded')
            ->and($updated['json']['source'])->toBe('downloaded')
            ->and($updated['json']['version'])->toBe('2026.12.18')
            ->and($updated['json']['retrieved_at'])->toBe('2026-01-01T12:00:00+00:00')
            ->and($unchanged['json']['status'])->toBe('not_modified')
            ->and($http->requests)->toHaveCount(2)
            ->and($http->requests[1]->headers['If-None-Match'])->toBe('"registry-1"')
            ->and($reset['exit'])->toBe(0)
            ->and($reset['raw'])->toContain('Source: bundled')
            ->and($reset['raw'])->toContain('Status: reset');
    } finally {
        removeRegistryCommandHome($home);
    }
});

it('keeps the previous registry when an update is rejected', function () {
    $home = registryCommandHome();
    $http = new ScriptedHttpTransport([
        new HttpExchange(200, registryCommandDocument(), headers: ['etag' => '"registry-1"']),
        new HttpExchange(200, (string) file_get_contents(dirname(__DIR__).'/Fixtures/registries/malformed.json')),
    ]);
    $application = new Application(
        clock: new FrozenClock(new DateTimeImmutable('2026-01-01T12:00:00Z')),
        lockWaitSeconds: 0,
        registryHome: $home,
        registryHttp: $http,
    );

    try {
        runRegistry($application, 'update', ['--format' => 'json']);
        $rejected = runRegistry($application, 'update', ['--format' => 'json']);

        expect($rejected['exit'])->toBe(3)
            ->and($rejected['json']['status'])->toBe('rejected')
            ->and($rejected['json']['version'])->toBe('2026.12.18')
            ->and($rejected['json']['source'])->toBe('downloaded');
    } finally {
        removeRegistryCommandHome($home);
    }
});

it('includes additive project packages and invalidates discovery when the registry changes', function () {
    $home = registryCommandHome();
    $root = sys_get_temp_dir().'/stack-scout-registry-project-'.bin2hex(random_bytes(4));
    mkdir($root);
    file_put_contents($root.'/composer.json', json_encode(['require' => ['acme/openai' => '^1.0']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', <<<'YAML'
version: 1
policy:
  report_on: critical
  fail_on: critical
  incomplete: warn
  ci_incomplete: fail
checks:
  lifecycle.models:
    provider: model-lifecycle
    enabled: true
    interval: 24h
    timeout: 15s
    invalidate_on: [composer.json, package.json]
    options:
      packages:
        - ecosystem: composer
          name: acme/openai
          kind: provider
          origin: community
          providers: [openai]
YAML);
    $registryHttp = new ScriptedHttpTransport([
        new HttpExchange(200, registryCommandDocument(), headers: ['etag' => '"registry-1"']),
    ]);
    $library = new RegistryLibrary($home, $registryHttp);
    $lifecycleHttp = new ScriptedHttpTransport([]);
    $application = new Application(
        new ProviderRegistry([new ModelLifecycleProvider($lifecycleHttp, new MapEnvironment([]), new DiscoverAiIntegrations, $library)]),
        new FrozenClock(new DateTimeImmutable('2026-01-01T12:00:00Z')),
        0,
        $home,
        $registryHttp,
    );

    try {
        $before = runScout($application, 'check', $root, ['--format' => 'json']);
        $listed = runRegistry($application, 'list', ['--project' => $root, '--format' => 'json']);
        runRegistry($application, 'update');
        $after = runScout($application, 'check', $root, ['--format' => 'json']);
        $cached = runScout($application, 'check', $root, ['--format' => 'json']);

        expect($before['json']['checks'][0]['state'])->toBe('fresh')
            ->and($before['json']['findings'][0]['resource']['name'])->toBe('acme/openai')
            ->and($listed['json']['packages'])->not->toBeEmpty()
            ->and(json_encode($listed['json']['packages']))->toContain('acme\/openai')
            ->and($after['json']['checks'][0]['state'])->toBe('fresh')
            ->and($cached['json']['checks'][0]['state'])->toBe('cached')
            ->and($cached['json']['summary']['executed'])->toBe(0)
            ->and($lifecycleHttp->requests)->toBe([])
            ->and($registryHttp->requests)->toHaveCount(1);
    } finally {
        removeScout($root);
        removeRegistryCommandHome($home);
    }
});

it('does not refresh the registry while reading cached check inputs', function () {
    $home = registryCommandHome();
    $root = sys_get_temp_dir().'/stack-scout-registry-factors-'.bin2hex(random_bytes(4));
    mkdir($root);
    file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/client' => '^0.22']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', <<<'YAML'
version: 1
policy:
  report_on: critical
  fail_on: critical
  incomplete: warn
  ci_incomplete: fail
checks:
  lifecycle.models:
    provider: model-lifecycle
    enabled: true
    interval: 24h
    timeout: 15s
    invalidate_on: [composer.json, package.json]
    options: {}
YAML);
    $registryHttp = new ScriptedHttpTransport([
        new HttpExchange(200, registryCommandDocument(), headers: ['etag' => '"registry-1"']),
        new HttpExchange(200, registryCommandDocument(), headers: ['etag' => '"registry-2"']),
    ]);
    $library = new RegistryLibrary($home, $registryHttp);
    $library->refresh(new DateTimeImmutable('2026-01-01T12:00:00Z'), false, true);
    $provider = new ModelLifecycleProvider(new ScriptedHttpTransport([]), new MapEnvironment([]), new DiscoverAiIntegrations, $library);
    $application = new Application(new ProviderRegistry([$provider]), new FrozenClock(new DateTimeImmutable('2026-01-01T12:00:00Z')), 0);

    try {
        $first = runScout($application, 'check', $root, ['--format' => 'json']);
        $second = runScout($application, 'check', $root, ['--format' => 'json']);

        expect($first['json']['checks'][0]['state'])->toBe('fresh')
            ->and($second['json']['checks'][0]['state'])->toBe('cached')
            ->and($registryHttp->requests)->toHaveCount(1);
    } finally {
        removeScout($root);
        removeRegistryCommandHome($home);
    }
});

function removeRegistryCommandHome(string $home): void
{
    if (! is_dir($home)) {
        return;
    }

    $items = scandir($home) ?: [];

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $path = $home.'/'.$item;

        if (is_file($path)) {
            unlink($path);
        }
    }

    rmdir($home);
}
