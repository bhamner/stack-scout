<?php

declare(strict_types=1);

use StackScout\Application;
use StackScout\Engine\FrozenClock;
use StackScout\Engine\ProviderRegistry;
use StackScout\Http\HttpExchange;
use StackScout\Lifecycle\ModelLifecycleProvider;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\MapEnvironment;
use Tests\Support\ScriptedHttpTransport;

function lifecycleRoot(): string
{
    $root = sys_get_temp_dir().'/stack-scout-life-'.bin2hex(random_bytes(4));
    mkdir($root);

    return $root;
}

function lifecycleConfig(string $options = ''): string
{
    $options = trim($options) === '' ? '{}' : $options;

    return <<<YAML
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
    options: {$options}
YAML;
}

/**
 * @param  array<string, string>  $environment
 */
function lifecycleApp(ScriptedHttpTransport $http, array $environment = [], string $now = '2026-01-01T12:00:00Z'): Application
{
    return new Application(
        new ProviderRegistry([new ModelLifecycleProvider($http, new MapEnvironment($environment))]),
        new FrozenClock(new DateTimeImmutable($now)),
        0,
    );
}

function lifecycleBody(string $name): string
{
    $contents = file_get_contents(dirname(__DIR__).'/Fixtures/openai/'.$name);

    return is_string($contents) ? $contents : '';
}

/**
 * @param  array<string, mixed>  $report
 */
function lifecycleCodes(array $report): array
{
    $codes = [];

    foreach ($report['checks'][0]['diagnostics'] ?? [] as $diagnostic) {
        if (is_array($diagnostic) && is_string($diagnostic['code'] ?? null)) {
            $codes[] = $diagnostic['code'];
        }
    }

    return $codes;
}

it('records local discovery when no recognized AI SDK is present', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode(['require' => ['laravel/framework' => '^13.0']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig());
    $http = new ScriptedHttpTransport([new HttpExchange(200, lifecycleBody('models-valid.json'))]);
    $application = lifecycleApp($http);

    try {
        $result = runScout($application, 'check', $root, ['--format' => 'json']);
        $cached = runScout($application, 'check', $root, ['--format' => 'json']);
        $text = runScout($application, 'check', $root);

        expect($result['exit'])->toBe(0)
            ->and($result['json']['checks'][0]['state'])->toBe('fresh')
            ->and($result['json']['summary']['executed'])->toBe(1)
            ->and($result['json']['findings'])->toBe([])
            ->and(lifecycleCodes($result['json']))->toContain('ai_sdk_absent')
            ->and($cached['json']['checks'][0]['state'])->toBe('cached')
            ->and($cached['json']['summary']['executed'])->toBe(0)
            ->and($text['raw'])->toContain('AI INTEGRATIONS')
            ->and($text['raw'])->toContain('No AI SDK')
            ->and($text['raw'])->toContain('No recognized AI SDK was found. Manifest discovery did not contact a provider.')
            ->and($text['raw'])->not->toContain('✓ AI lifecycle')
            ->and($http->requests)->toBe([]);
    } finally {
        removeScout($root);
    }
});

it('runs lifecycle discovery for an older configuration that never declared the check', function () {
    $root = lifecycleRoot();
    $yaml = <<<'YAML'
version: 1
policy:
  report_on: critical
  fail_on: critical
  incomplete: warn
  ci_incomplete: fail
checks: {}
YAML;
    file_put_contents($root.'/composer.json', "{}\n");
    file_put_contents($root.'/stack-scout.yaml', $yaml);
    $http = new ScriptedHttpTransport([new HttpExchange(200, lifecycleBody('models-valid.json'))]);

    try {
        $result = runScout(lifecycleApp($http), 'check', $root, ['--format' => 'json']);

        expect($result['exit'])->toBe(0)
            ->and($result['json']['checks'][0]['id'])->toBe('lifecycle.models')
            ->and(lifecycleCodes($result['json']))->toContain('ai_sdk_absent')
            ->and(file_get_contents($root.'/stack-scout.yaml'))->toBe($yaml)
            ->and($http->requests)->toBe([]);
    } finally {
        removeScout($root);
    }
});

it('leaves an explicitly disabled lifecycle check disabled', function () {
    $root = lifecycleRoot();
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
    enabled: false
    interval: 24h
    timeout: 15s
YAML);
    $http = new ScriptedHttpTransport([new HttpExchange(200, lifecycleBody('models-valid.json'))]);

    try {
        $result = runScout(lifecycleApp($http, [
            'OPENAI_API_KEY' => 'sk-test-stack-scout-secret',
            'OPENAI_MODEL' => 'gpt-4o',
        ]), 'check', $root);
        $json = runScout(lifecycleApp($http, [
            'OPENAI_API_KEY' => 'sk-test-stack-scout-secret',
            'OPENAI_MODEL' => 'gpt-4o',
        ]), 'check', $root, ['--format' => 'json']);

        expect($result['raw'])->toContain('Disabled')
            ->and($json['json']['checks'][0]['state'])->toBe('skipped')
            ->and($json['json']['summary']['executed'])->toBe(0)
            ->and($http->requests)->toBe([]);
    } finally {
        removeScout($root);
    }
});

it('reports composer and npm integrations without a retirement finding when credentials are missing', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode([
        'require' => ['openai-php/client' => '^0.22'],
        'require-dev' => ['prism-php/prism' => '^0.103'],
    ], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/package.json', json_encode([
        'dependencies' => ['@anthropic-ai/sdk' => '^1.0.0'],
    ], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig());
    $http = new ScriptedHttpTransport([new HttpExchange(200, lifecycleBody('models-valid.json'))]);
    $application = lifecycleApp($http, ['OPENAI_API_KEY' => 'sk-test-stack-scout-secret']);

    try {
        $result = runScout($application, 'check', $root, ['--format' => 'json']);
        $text = runScout($application, 'check', $root);

        expect($result['exit'])->toBe(0)
            ->and($result['json']['summary']['blocking'])->toBe(0)
            ->and($result['json']['checks'][0]['state'])->toBe('fresh')
            ->and(lifecycleCodes($result['json']))->toContain('model_unconfigured')
            ->and(lifecycleCodes($result['json']))->not->toContain('credentials_missing')
            ->and($result['json']['findings'])->toHaveCount(2)
            ->and($result['json']['findings'][0]['severity'])->toBe('info')
            ->and($result['json']['findings'][0]['evidence']['source_severity'])->toBe('unconfigured')
            ->and($http->requests)->toBe([])
            ->and($text['raw'])->toContain('UNCONFIGURED')
            ->and($text['raw'])->toContain('openai-php/client')
            ->and($text['raw'])->toContain('@anthropic-ai/sdk')
            ->and($text['raw'])->toContain('OPENAI_MODEL=gpt-4o')
            ->and($text['raw'])->toContain('ANTHROPIC_MODEL=claude-sonnet-4-5')
            ->and($text['raw'])->toContain('Model lifecycle monitoring is not currently possible')
            ->and($text['raw'])->toContain('Reference OPENAI_MODEL')
            ->and($text['raw'])->not->toContain('GEMINI_MODEL');
    } finally {
        removeScout($root);
    }
});

it('caches a successful OpenAI catalog and refreshes when the manifest changes', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/client' => '^0.22']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig("\n        credentials:\n          openai: env:PROJECT_OPENAI_TOKEN"));
    $secret = 'sk-test-stack-scout-secret';
    $http = new ScriptedHttpTransport([
        new HttpExchange(200, lifecycleBody('models-valid.json')),
        new HttpExchange(200, lifecycleBody('models-valid.json')),
    ]);
    $application = lifecycleApp($http, ['PROJECT_OPENAI_TOKEN' => $secret, 'OPENAI_MODEL' => 'gpt-4o']);

    try {
        $first = runScout($application, 'check', $root, ['--format' => 'json']);
        $started = hrtime(true);
        $cached = runScout($application, 'check', $root, ['--format' => 'json']);
        $elapsedMs = (hrtime(true) - $started) / 1_000_000;
        $status = runScout($application, 'status', $root, ['--format' => 'json']);
        file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/laravel' => '^0.22']], JSON_THROW_ON_ERROR));
        $changed = runScout($application, 'check', $root, ['--format' => 'json']);
        $observations = $first['json']['checks'][0]['observations'];
        $blob = $first['raw'].$cached['raw'].$status['raw'].$changed['raw'].cacheBlob($root);

        expect($first['json']['checks'][0]['state'])->toBe('fresh')
            ->and($first['json']['summary']['executed'])->toBe(1)
            ->and($observations[0]['model_id'])->toBe('gpt-4o')
            ->and($observations[0]['status'])->toBe('deprecated')
            ->and($observations[0]['retirement_date'])->toBe('2027-01-14')
            ->and($observations[0]['platform'])->toBe('openai-api')
            ->and($observations)->toHaveCount(1)
            ->and($first['json']['findings'][0]['category'])->toBe('model_lifecycle')
            ->and($first['json']['findings'][0]['severity'])->toBe('low')
            ->and($first['json']['findings'][0]['evidence']['source_severity'])->toBe('deprecated')
            ->and($first['json']['findings'][0]['evidence']['date_precision'])->toBe('confirmed')
            ->and($first['json']['findings'][0]['title'])->toBe('Shuts down 2027-01-14 · 378 days remaining.')
            ->and($cached['json']['checks'][0]['state'])->toBe('cached')
            ->and($cached['json']['summary']['executed'])->toBe(0)
            ->and($cached['json']['summary']['cached'])->toBe(1)
            ->and($status['json']['checks'][0]['state'])->toBe('cached')
            ->and($changed['json']['checks'][0]['state'])->toBe('fresh')
            ->and($http->requests)->toHaveCount(1)
            ->and($http->requests[0]->method)->toBe('GET')
            ->and($http->requests[0]->url)->toBe('https://api.openai.com/v1/models')
            ->and($http->requests[0]->headers['Authorization'])->toBe('Bearer '.$secret)
            ->and($elapsedMs)->toBeLessThan(2000)
            ->and($blob)->not->toContain($secret);
    } finally {
        removeScout($root);
    }
});

it('does not call OpenAI for a multi-provider package unless that provider is explicit', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode(['require' => ['laravel/ai' => '^1.6']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/package.json', json_encode(['dependencies' => ['ai' => '^7.0.0']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig());
    $http = new ScriptedHttpTransport([new HttpExchange(200, lifecycleBody('models-valid.json'))]);

    try {
        $result = runScout(lifecycleApp($http, ['OPENAI_API_KEY' => 'sk-test-stack-scout-secret']), 'check', $root, ['--format' => 'json']);

        expect($result['exit'])->toBe(0)
            ->and($result['json']['summary']['blocking'])->toBe(0)
            ->and(lifecycleCodes($result['json']))->toContain('model_unconfigured')
            ->and(lifecycleCodes($result['json']))->not->toContain('lifecycle_not_enabled')
            ->and($result['json']['findings'])->toHaveCount(1)
            ->and($result['json']['findings'][0]['evidence']['aliases'])->toBe([])
            ->and($result['raw'])->toContain('does not treat every provider as used')
            ->and($result['raw'])->toContain('laravel/ai')
            ->and($result['raw'])->toContain('ai can target')
            ->and($result['json']['checks'][0]['observations'])->toBe([])
            ->and($http->requests)->toBe([]);
    } finally {
        removeScout($root);
    }
});

it('calls OpenAI once when the same provider is declared in both ecosystems', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/client' => '^0.22']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/package.json', json_encode(['dependencies' => ['openai' => '^4.0.0', '@ai-sdk/openai' => '^4.0.0']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig("\n        credentials:\n          openai: env:PROJECT_OPENAI_TOKEN"));
    $http = new ScriptedHttpTransport([new HttpExchange(200, lifecycleBody('models-missing-dates.json'))]);

    try {
        $result = runScout(lifecycleApp($http, [
            'PROJECT_OPENAI_TOKEN' => 'sk-test-stack-scout-secret',
            'OPENAI_MODEL' => 'gpt-4.1',
        ]), 'check', $root, ['--format' => 'json']);
        $observation = $result['json']['checks'][0]['observations'][0];

        expect($http->requests)->toHaveCount(1)
            ->and($result['json']['findings'])->toHaveCount(1)
            ->and($result['json']['findings'][0]['category'])->toBe('model_lifecycle')
            ->and($result['json']['findings'][0]['severity'])->toBe('info')
            ->and($result['json']['findings'][0]['title'])->toContain('not proof the model is active')
            ->and($observation['status'])->toBe('unknown')
            ->and($observation['retirement_date'])->toBeNull();
    } finally {
        removeScout($root);
    }
});

it('distinguishes authentication, network, malformed, and incomplete responses', function (HttpExchange $exchange, string $code, int $calls) {
    $root = lifecycleRoot();
    file_put_contents($root.'/package.json', json_encode(['dependencies' => ['openai' => '^4.0.0']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig("\n        credentials:\n          openai: env:PROJECT_OPENAI_TOKEN"));
    $secret = 'sk-test-stack-scout-secret';
    $http = new ScriptedHttpTransport([$exchange, $exchange]);

    try {
        $result = runScout(lifecycleApp($http, [
            'PROJECT_OPENAI_TOKEN' => $secret,
            'OPENAI_MODEL' => 'gpt-4o',
        ]), 'check', $root, ['--format' => 'json']);
        $blob = $result['raw'].$result['error'].cacheBlob($root);

        expect($result['json']['checks'][0]['state'])->toBe('unavailable')
            ->and($result['json']['checks'][0]['coverage_complete'])->toBeFalse()
            ->and(lifecycleCodes($result['json']))->toContain($code)
            ->and($result['json']['checks'][0]['observations'])->toBe([])
            ->and($http->requests)->toHaveCount($calls)
            ->and($blob)->not->toContain($secret);
    } finally {
        removeScout($root);
    }
})->with([
    'authentication' => [new HttpExchange(401, '{"error":{"message":"sk-test-stack-scout-secret"}}'), 'authentication_failed', 1],
    'forbidden' => [new HttpExchange(403, '{"error":{"message":"sk-test-stack-scout-secret"}}'), 'authentication_failed', 1],
    'network' => [new HttpExchange(failed: true), 'lifecycle_network', 2],
    'timeout' => [new HttpExchange(timedOut: true), 'lifecycle_timeout', 2],
    'malformed' => [new HttpExchange(200, '{"object":"list","data":[{"note":"sk-test-stack-scout-secret"}]}'), 'lifecycle_response_invalid', 1],
    'incomplete page' => [new HttpExchange(200, lifecycleBody('models-incomplete.json')), 'lifecycle_coverage_incomplete', 1],
]);

it('does not send a credential that is only whitespace', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/client' => '^0.22']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig("\n        credentials:\n          openai: env:PROJECT_OPENAI_TOKEN"));
    $http = new ScriptedHttpTransport([new HttpExchange(200, lifecycleBody('models-valid.json'))]);

    try {
        $result = runScout(lifecycleApp($http, [
            'PROJECT_OPENAI_TOKEN' => 'sk-test secret',
            'OPENAI_MODEL' => 'gpt-4o',
        ]), 'check', $root, ['--format' => 'json']);

        expect(lifecycleCodes($result['json']))->toContain('credentials_missing')
            ->and($http->requests)->toBe([]);
    } finally {
        removeScout($root);
    }
});

it('does not contact providers that were not detected or explicitly enabled', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/package.json', json_encode(['dependencies' => ['@google/genai' => '^1.0.0']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig("\n        credentials:\n          openai: env:PROJECT_OPENAI_TOKEN\n          gemini: env:GEMINI_TOKEN"));
    $http = new ScriptedHttpTransport([new HttpExchange(200, lifecycleBody('models-valid.json'))]);

    try {
        $result = runScout(lifecycleApp($http, [
            'PROJECT_OPENAI_TOKEN' => 'sk-test-stack-scout-secret',
            'GEMINI_TOKEN' => 'gemini-test-stack-scout-secret',
            'GEMINI_MODEL' => 'gemini-2.5-pro',
        ]), 'check', $root, ['--format' => 'json']);

        expect(lifecycleCodes($result['json']))->toContain('lifecycle_source_unavailable')
            ->and($http->requests)->toBe([])
            ->and($result['raw'])->not->toContain('gemini-test-stack-scout-secret');
    } finally {
        removeScout($root);
    }
});

it('contacts an explicitly enabled provider without a package', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode(['require' => ['laravel/framework' => '^13.0']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig("\n        providers: [openai]\n        credentials:\n          openai: env:PROJECT_OPENAI_TOKEN"));
    $http = new ScriptedHttpTransport([new HttpExchange(200, lifecycleBody('models-empty.json'))]);

    try {
        $result = runScout(lifecycleApp($http, [
            'PROJECT_OPENAI_TOKEN' => 'sk-test-stack-scout-secret',
            'OPENAI_MODEL' => 'gpt-4o',
        ]), 'check', $root, ['--format' => 'json']);

        expect($http->requests)->toHaveCount(1)
            ->and($result['json']['checks'][0]['observations'])->toBe([])
            ->and(lifecycleCodes($result['json']))->toContain('lifecycle_model_unlisted')
            ->and($result['json']['findings'])->toBe([]);
    } finally {
        removeScout($root);
    }
});

it('does not call a provider offline', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/client' => '^0.22']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig("\n        credentials:\n          openai: env:PROJECT_OPENAI_TOKEN"));
    $http = new ScriptedHttpTransport([new HttpExchange(200, lifecycleBody('models-valid.json'))]);

    try {
        $result = runScout(lifecycleApp($http, [
            'PROJECT_OPENAI_TOKEN' => 'sk-test-stack-scout-secret',
            'OPENAI_MODEL' => 'gpt-4o',
        ]), 'check', $root, ['--format' => 'json', '--offline' => true]);

        expect($result['json']['checks'][0]['state'])->toBe('unavailable')
            ->and($http->requests)->toBe([]);
    } finally {
        removeScout($root);
    }
});

it('enables the lifecycle check from a recognized package during init', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/client' => '^0.22']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/package.json', json_encode(['dependencies' => ['left-pad' => '1.0.0']], JSON_THROW_ON_ERROR));

    try {
        $created = runScout(new Application(clock: new FrozenClock(new DateTimeImmutable('2026-01-01T12:00:00Z')), lockWaitSeconds: 0), 'init', $root);
        $yaml = (string) file_get_contents($root.'/stack-scout.yaml');

        expect($created['exit'])->toBe(0)
            ->and($yaml)->toContain('provider: model-lifecycle')
            ->and($yaml)->toContain('interval: 1d')
            ->and($yaml)->toContain('timeout: 15s')
            ->and($yaml)->not->toContain('env:')
            ->and($yaml)->not->toContain('OPENAI');
    } finally {
        removeScout($root);
    }
});

it('reports a missing credential separately after a model is identified', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/client' => '^0.22']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig());
    $http = new ScriptedHttpTransport([new HttpExchange(200, lifecycleBody('models-valid.json'))]);

    try {
        $result = runScout(lifecycleApp($http, ['OPENAI_MODEL' => 'gpt-4o']), 'check', $root, ['--format' => 'json']);

        expect($result['exit'])->toBe(0)
            ->and(lifecycleCodes($result['json']))->toContain('credentials_missing')
            ->and(lifecycleCodes($result['json']))->not->toContain('model_unconfigured')
            ->and($result['json']['findings'][0]['evidence']['source_severity'])->toBe('monitored')
            ->and($result['json']['checks'][0]['observations'])->toBe([])
            ->and($http->requests)->toBe([]);
    } finally {
        removeScout($root);
    }
});

it('reads a model from the environment and from .env without leaking other values', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/package.json', json_encode(['dependencies' => ['openai' => '^4.0.0']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig("\n        credentials:\n          openai: env:PROJECT_OPENAI_TOKEN"));
    file_put_contents($root.'/.env', "OPENAI_MODEL=gpt-4o-mini\nOPENAI_API_KEY=sk-test-stack-scout-secret\nUNRELATED_TOKEN=do-not-leak-this-value\n");
    $secret = 'sk-test-stack-scout-secret';
    $http = new ScriptedHttpTransport([new HttpExchange(200, lifecycleBody('models-valid.json'))]);

    try {
        $result = runScout(lifecycleApp($http, ['PROJECT_OPENAI_TOKEN' => $secret, 'OPENAI_MODEL' => 'gpt-4o']), 'check', $root, ['--format' => 'json']);
        $blob = $result['raw'].cacheBlob($root);

        expect($http->requests)->toHaveCount(1)
            ->and($result['json']['checks'][0]['observations'][0]['model_id'])->toBe('gpt-4o')
            ->and($blob)->not->toContain($secret)
            ->and($blob)->not->toContain('do-not-leak-this-value')
            ->and($blob)->not->toContain('OPENAI_API_KEY');
    } finally {
        removeScout($root);
    }
});

it('uses a custom model variable and monitors every configured model', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/client' => '^0.22']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig("\n        credentials:\n          openai: env:PROJECT_OPENAI_TOKEN\n        models:\n          openai:\n            - env:APP_OPENAI_MODEL\n            - env:APP_OPENAI_MINI_MODEL"));
    $http = new ScriptedHttpTransport([new HttpExchange(200, lifecycleBody('models-valid.json'))]);

    try {
        $result = runScout(lifecycleApp($http, [
            'PROJECT_OPENAI_TOKEN' => 'sk-test-stack-scout-secret',
            'OPENAI_MODEL' => 'gpt-4.1',
            'APP_OPENAI_MODEL' => 'gpt-4o',
            'APP_OPENAI_MINI_MODEL' => 'gpt-4o-mini',
        ]), 'check', $root, ['--format' => 'json']);
        $ids = array_column($result['json']['checks'][0]['observations'], 'model_id');

        expect($http->requests)->toHaveCount(1)
            ->and($ids)->toBe(['gpt-4o', 'gpt-4o-mini']);
    } finally {
        removeScout($root);
    }
});

it('treats an empty model variable as unconfigured', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/client' => '^0.22']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/.env', "OPENAI_MODEL=\n");
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig());
    $http = new ScriptedHttpTransport([new HttpExchange(200, lifecycleBody('models-valid.json'))]);

    try {
        $result = runScout(lifecycleApp($http, ['OPENAI_MODEL' => '   ']), 'check', $root, ['--format' => 'json']);
        $quiet = runScout(lifecycleApp($http), 'check', $root, [], true);

        expect(lifecycleCodes($result['json']))->toContain('model_unconfigured')
            ->and($http->requests)->toBe([])
            ->and($result['exit'])->toBe(0)
            ->and($quiet['raw'])->toContain('OPENAI_MODEL=gpt-4o')
            ->and($quiet['raw'])->toContain('Reference OPENAI_MODEL');
    } finally {
        removeScout($root);
    }
});

it('warns once when duplicate SDKs map to the same provider', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/client' => '^0.22', 'openai-php/laravel' => '^0.22']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/package.json', json_encode(['dependencies' => ['openai' => '^4.0.0']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig());
    $http = new ScriptedHttpTransport([new HttpExchange(200, lifecycleBody('models-valid.json'))]);

    try {
        $result = runScout(lifecycleApp($http), 'check', $root, ['--format' => 'json']);
        $summary = $result['json']['findings'][0]['remediation']['summary'];

        expect($result['json']['findings'])->toHaveCount(1)
            ->and($summary)->toContain('openai-php/client')
            ->and($summary)->toContain('openai-php/laravel')
            ->and($summary)->toContain('and openai map to OpenAI')
            ->and($http->requests)->toBe([]);
    } finally {
        removeScout($root);
    }
});

it('refreshes lifecycle monitoring when the discovered model changes', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/client' => '^0.22']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/.env', "OPENAI_MODEL=gpt-4o\nOPENAI_API_KEY=sk-test-stack-scout-secret\n");
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig("\n        credentials:\n          openai: env:PROJECT_OPENAI_TOKEN"));
    $secret = 'sk-test-stack-scout-secret';
    $http = new ScriptedHttpTransport([
        new HttpExchange(200, lifecycleBody('models-valid.json')),
        new HttpExchange(200, lifecycleBody('models-valid.json')),
    ]);
    $application = lifecycleApp($http, ['PROJECT_OPENAI_TOKEN' => $secret]);

    try {
        $first = runScout($application, 'check', $root, ['--format' => 'json']);
        $cached = runScout($application, 'check', $root, ['--format' => 'json']);
        file_put_contents($root.'/.env', "OPENAI_MODEL=gpt-4o-mini\nOPENAI_API_KEY=sk-test-stack-scout-secret\n");
        $changed = runScout($application, 'check', $root, ['--format' => 'json']);
        $blob = $first['raw'].$cached['raw'].$changed['raw'].cacheBlob($root);

        expect($first['json']['checks'][0]['observations'][0]['model_id'])->toBe('gpt-4o')
            ->and($cached['json']['checks'][0]['state'])->toBe('cached')
            ->and($changed['json']['checks'][0]['state'])->toBe('fresh')
            ->and($changed['json']['checks'][0]['observations'][0]['model_id'])->toBe('gpt-4o-mini')
            ->and($changed['json']['checks'][0]['observations'][0]['retirement_date'])->toBeNull()
            ->and($http->requests)->toHaveCount(1)
            ->and($blob)->not->toContain($secret);
    } finally {
        removeScout($root);
    }
});

it('does not display a model value that is an API secret', function () {
    $root = lifecycleRoot();
    $secret = 'sk-test-stack-scout-secret';
    file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/client' => '^0.22']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/.env', "OPENAI_MODEL={$secret}\nOPENAI_API_KEY={$secret}\n");
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig());
    $http = new ScriptedHttpTransport([new HttpExchange(200, lifecycleBody('models-valid.json'))]);

    try {
        $result = runScout(lifecycleApp($http, ['OPENAI_MODEL' => $secret]), 'check', $root, ['--format' => 'json']);
        $blob = $result['raw'].$result['error'].cacheBlob($root);

        expect(lifecycleCodes($result['json']))->toContain('model_unconfigured')
            ->and($http->requests)->toBe([])
            ->and($blob)->not->toContain($secret);
    } finally {
        removeScout($root);
    }
});

it('keeps the last lifecycle catalog when a later refresh fails', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/client' => '^0.22']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig("\n        credentials:\n          openai: env:PROJECT_OPENAI_TOKEN"));
    $secret = 'sk-test-stack-scout-secret';
    $http = new ScriptedHttpTransport([
        new HttpExchange(200, lifecycleBody('models-valid.json')),
        new HttpExchange(401, ''),
    ]);

    try {
        $application = lifecycleApp($http, ['PROJECT_OPENAI_TOKEN' => $secret, 'OPENAI_MODEL' => 'gpt-4o']);
        $first = runScout($application, 'check', $root, ['--format' => 'json']);
        $catalog = $root.'/.stack-scout/lifecycle/v1/openai.json';
        $stored = json_decode((string) file_get_contents($catalog), true);
        $stored['retrieved_at'] = '2025-01-01T12:00:00+00:00';
        file_put_contents($catalog, json_encode($stored, JSON_THROW_ON_ERROR));
        file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/laravel' => '^0.22']], JSON_THROW_ON_ERROR));
        $changed = runScout($application, 'check', $root, ['--format' => 'json']);
        $kept = (string) file_get_contents($catalog);

        expect($first['json']['checks'][0]['observations'][0]['model_id'])->toBe('gpt-4o')
            ->and($changed['json']['checks'][0]['state'])->toBe('fresh')
            ->and($changed['json']['checks'][0]['observations'][0]['model_id'])->toBe('gpt-4o')
            ->and(lifecycleCodes($changed['json']))->toContain('authentication_failed')
            ->and(lifecycleCodes($changed['json']))->toContain('lifecycle_refresh_failed')
            ->and($changed['raw'])->toContain('stale')
            ->and($changed['raw'])->toContain('2025-01-01')
            ->and($kept)->toContain('2025-01-01T12:00:00+00:00')
            ->and($kept)->not->toContain($secret)
            ->and($http->requests)->toHaveCount(2);
    } finally {
        removeScout($root);
    }
});

it('reports shutdown boundaries from the openai catalog', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/client' => '^0.22']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig("\n        credentials:\n          openai: env:PROJECT_OPENAI_TOKEN"));
    $http = new ScriptedHttpTransport([new HttpExchange(200, lifecycleBody('models-boundaries.json'))]);
    $models = 'boundary-today,boundary-7,boundary-8,boundary-30,boundary-31,boundary-90,boundary-91,boundary-passed';

    try {
        $result = runScout(lifecycleApp($http, [
            'PROJECT_OPENAI_TOKEN' => 'sk-test-stack-scout-secret',
            'OPENAI_MODEL' => $models,
        ]), 'check', $root, ['--format' => 'json']);
        $byName = [];

        foreach ($result['json']['findings'] as $finding) {
            $byName[$finding['resource']['name']] = $finding;
        }

        expect($result['exit'])->toBe(1)
            ->and($http->requests)->toHaveCount(1)
            ->and($byName['boundary-today']['severity'])->toBe('critical')
            ->and($byName['boundary-today']['title'])->toBe('Shuts down 2026-01-01 · today.')
            ->and($byName['boundary-7']['severity'])->toBe('critical')
            ->and($byName['boundary-7']['title'])->toBe('Shuts down 2026-01-08 · 7 days remaining.')
            ->and($byName['boundary-8']['severity'])->toBe('high')
            ->and($byName['boundary-30']['severity'])->toBe('high')
            ->and($byName['boundary-31']['severity'])->toBe('medium')
            ->and($byName['boundary-90']['severity'])->toBe('medium')
            ->and($byName['boundary-91']['severity'])->toBe('low')
            ->and($byName['boundary-passed']['severity'])->toBe('critical')
            ->and($byName['boundary-passed']['title'])->toContain('not a confirmed retirement')
            ->and($byName['boundary-7']['evidence']['aliases'])->toBe(['OPENAI_MODEL'])
            ->and($byName['boundary-7']['remediation'])->toBeNull()
            ->and($byName['boundary-7']['source']['name'])->toBe('openai-models');
    } finally {
        removeScout($root);
    }
});

it('shows an openai retirement in the terminal and in quiet output', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/client' => '^0.22']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig("\n        credentials:\n          openai: env:PROJECT_OPENAI_TOKEN"));
    $http = new ScriptedHttpTransport([
        new HttpExchange(200, lifecycleBody('models-boundaries.json')),
        new HttpExchange(200, lifecycleBody('models-boundaries.json')),
    ]);
    $application = lifecycleApp($http, [
        'PROJECT_OPENAI_TOKEN' => 'sk-test-stack-scout-secret',
        'OPENAI_MODEL' => 'boundary-7',
    ]);

    try {
        $text = runScout($application, 'check', $root);
        $quiet = runScout($application, 'check', $root, [], true);
        $verbose = new CommandTester($application->find('check'));
        $verbose->execute(
            ['--project' => $root],
            ['verbosity' => OutputInterface::VERBOSITY_VERBOSE, 'capture_stderr_separately' => true],
        );

        expect($text['raw'])->toContain('[OPENAI]')
            ->and($text['raw'])->toContain('boundary-7')
            ->and($text['raw'])->toContain('CRITICAL')
            ->and($text['raw'])->toContain('Shuts down 2026-01-08 · 7 days remaining.')
            ->and($text['raw'])->toContain('Discovered in OPENAI_MODEL')
            ->and($text['raw'])->not->toContain('Lifecycle monitoring is enabled')
            ->and($quiet['raw'])->toContain('[OPENAI]')
            ->and($quiet['raw'])->toContain('CRITICAL')
            ->and($quiet['raw'])->toContain('7 days remaining')
            ->and($verbose->getDisplay())->toContain('https://developers.openai.com/api/reference/resources/models/methods/list/')
            ->and($http->requests)->toHaveCount(1);
    } finally {
        removeScout($root);
    }
});

it('recalculates a cached shutdown as the clock advances', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/client' => '^0.22']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig("\n        credentials:\n          openai: env:PROJECT_OPENAI_TOKEN"));
    $http = new ScriptedHttpTransport([
        new HttpExchange(200, lifecycleBody('models-shutdown-8.json')),
        new HttpExchange(200, lifecycleBody('models-shutdown-8.json')),
    ]);
    $environment = ['PROJECT_OPENAI_TOKEN' => 'sk-test-stack-scout-secret', 'OPENAI_MODEL' => 'gpt-4o'];

    try {
        $first = runScout(lifecycleApp($http, $environment), 'check', $root, ['--format' => 'json']);
        $later = runScout(lifecycleApp($http, $environment, '2026-01-02T11:00:00Z'), 'check', $root, ['--format' => 'json']);

        expect($first['exit'])->toBe(0)
            ->and($first['json']['findings'][0]['severity'])->toBe('high')
            ->and($first['json']['findings'][0]['title'])->toBe('Shuts down 2026-01-09 · 8 days remaining.')
            ->and($later['json']['checks'][0]['state'])->toBe('cached')
            ->and($later['exit'])->toBe(1)
            ->and($later['json']['findings'][0]['severity'])->toBe('critical')
            ->and($later['json']['findings'][0]['title'])->toBe('Shuts down 2026-01-09 · 7 days remaining.')
            ->and($http->requests)->toHaveCount(1);
    } finally {
        removeScout($root);
    }
});

it('starts monitoring when a credential appears after a missing-credential check', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/client' => '^0.22']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig("\n        credentials:\n          openai: env:PROJECT_OPENAI_TOKEN"));
    $http = new ScriptedHttpTransport([new HttpExchange(200, lifecycleBody('models-shutdown-8.json'))]);

    try {
        $missing = runScout(lifecycleApp($http, ['OPENAI_MODEL' => 'gpt-4o']), 'check', $root, ['--format' => 'json']);
        $added = runScout(lifecycleApp($http, [
            'PROJECT_OPENAI_TOKEN' => 'sk-test-stack-scout-secret',
            'OPENAI_MODEL' => 'gpt-4o',
        ]), 'check', $root, ['--format' => 'json']);
        $blob = $missing['raw'].$added['raw'].cacheBlob($root);

        expect(lifecycleCodes($missing['json']))->toContain('credentials_missing')
            ->and($missing['json']['findings'][0]['evidence']['source_severity'])->toBe('monitored')
            ->and($added['json']['findings'][0]['category'])->toBe('model_lifecycle')
            ->and($added['json']['findings'][0]['severity'])->toBe('high')
            ->and($http->requests)->toHaveCount(1)
            ->and($blob)->not->toContain('sk-test-stack-scout-secret');
    } finally {
        removeScout($root);
    }
});

it('isolates lifecycle catalogs when the credential changes', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/client' => '^0.22']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig("\n        credentials:\n          openai: env:PROJECT_OPENAI_TOKEN"));
    $firstSecret = 'sk-test-stack-scout-secret';
    $secondSecret = 'sk-other-stack-scout-secret';
    $http = new ScriptedHttpTransport([
        new HttpExchange(200, lifecycleBody('models-shutdown-8.json')),
        new HttpExchange(200, lifecycleBody('models-valid.json')),
    ]);

    try {
        $first = runScout(lifecycleApp($http, [
            'PROJECT_OPENAI_TOKEN' => $firstSecret,
            'OPENAI_MODEL' => 'gpt-4o',
        ]), 'check', $root, ['--format' => 'json']);
        $second = runScout(lifecycleApp($http, [
            'PROJECT_OPENAI_TOKEN' => $secondSecret,
            'OPENAI_MODEL' => 'gpt-4o',
        ]), 'check', $root, ['--format' => 'json']);
        $blob = $first['raw'].$second['raw'].cacheBlob($root);

        expect($first['json']['checks'][0]['state'])->toBe('fresh')
            ->and($second['json']['checks'][0]['state'])->toBe('fresh')
            ->and($second['json']['findings'][0]['title'])->toContain('2027-01-14')
            ->and($http->requests)->toHaveCount(2)
            ->and($http->requests[0]->headers['Authorization'])->toBe('Bearer '.$firstSecret)
            ->and($http->requests[1]->headers['Authorization'])->toBe('Bearer '.$secondSecret)
            ->and($blob)->not->toContain($firstSecret)
            ->and($blob)->not->toContain($secondSecret);
    } finally {
        removeScout($root);
    }
});

it('records both variables when the same model id is configured twice', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/client' => '^0.22']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig("\n        credentials:\n          openai: env:PROJECT_OPENAI_TOKEN\n        models:\n          openai:\n            - env:APP_OPENAI_MODEL"));
    $http = new ScriptedHttpTransport([new HttpExchange(200, lifecycleBody('models-shutdown-8.json'))]);

    try {
        $application = lifecycleApp($http, [
            'PROJECT_OPENAI_TOKEN' => 'sk-test-stack-scout-secret',
            'OPENAI_MODEL' => 'gpt-4o',
            'APP_OPENAI_MODEL' => 'gpt-4o',
        ]);
        $result = runScout($application, 'check', $root, ['--format' => 'json']);
        $text = runScout($application, 'check', $root);

        expect($result['json']['findings'])->toHaveCount(1)
            ->and($result['json']['findings'][0]['evidence']['aliases'])->toBe(['OPENAI_MODEL', 'APP_OPENAI_MODEL'])
            ->and($text['raw'])->toContain('OPENAI_MODEL and APP_OPENAI_MODEL');
    } finally {
        removeScout($root);
    }
});

it('uses configured lifecycle thresholds', function () {
    $root = lifecycleRoot();
    file_put_contents($root.'/composer.json', json_encode(['require' => ['openai-php/client' => '^0.22']], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/stack-scout.yaml', lifecycleConfig("\n        credentials:\n          openai: env:PROJECT_OPENAI_TOKEN\n        thresholds:\n          critical_days: 14\n          high_days: 30\n          medium_days: 90"));
    $http = new ScriptedHttpTransport([new HttpExchange(200, lifecycleBody('models-shutdown-8.json'))]);

    try {
        $result = runScout(lifecycleApp($http, [
            'PROJECT_OPENAI_TOKEN' => 'sk-test-stack-scout-secret',
            'OPENAI_MODEL' => 'gpt-4o',
        ]), 'check', $root, ['--format' => 'json']);

        expect($result['exit'])->toBe(1)
            ->and($result['json']['findings'][0]['severity'])->toBe('critical')
            ->and($result['json']['findings'][0]['title'])->toContain('8 days remaining');
    } finally {
        removeScout($root);
    }
});

function cacheBlob(string $root): string
{
    $cache = $root.'/.stack-scout';

    if (! is_dir($cache)) {
        return '';
    }

    $blob = '';
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cache, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo && $file->isFile()) {
            $contents = file_get_contents($file->getPathname());
            $blob .= is_string($contents) ? $contents : '';
        }
    }

    return $blob;
}
