<?php

declare(strict_types=1);

use StackScout\Application;
use StackScout\Composer\ComposerAuditProvider;
use StackScout\Engine\FrozenClock;
use StackScout\Engine\ProviderRegistry;
use StackScout\Lifecycle\ModelLifecycleProvider;
use StackScout\Process\ProcessResult;
use Tests\Support\ScriptedHttpTransport;
use Tests\Support\ScriptedProcessRunner;

function composerApplication(ScriptedProcessRunner $runner): Application
{
    return new Application(
        new ProviderRegistry([new ComposerAuditProvider($runner, ['COMPOSER_POLICY' => null, 'COMPOSER_AUDIT_ABANDONED' => null])]),
        new FrozenClock(new DateTimeImmutable('2026-01-01T12:00:00Z')),
        0,
    );
}

function composerConfig(string $failOn = 'critical'): string
{
    return <<<YAML
version: 1
policy:
  report_on: critical
  fail_on: {$failOn}
  incomplete: warn
  ci_incomplete: fail
checks:
  security.composer:
    provider: composer-audit
    enabled: true
    interval: 24h
    timeout: 30s
    invalidate_on: [composer.json, composer.lock]
    options:
      scope: all
      include_dev: true
YAML;
}

it('reuses a composer result until the lockfile changes', function () {
    $root = composerTree();
    file_put_contents($root.'/stack-scout.yaml', composerConfig());
    $runner = new ScriptedProcessRunner(new ProcessResult(1, composerFixture('audit-2.4-findings.json'), '', false, false));
    $application = composerApplication($runner);

    try {
        $first = runScout($application, 'check', $root, ['--format' => 'json']);
        $cached = runScout($application, 'check', $root, ['--format' => 'json']);
        $status = runScout($application, 'status', $root, ['--format' => 'json']);
        file_put_contents($root.'/stack-scout.yaml', composerConfig('high'));
        $policy = runScout($application, 'check', $root, ['--format' => 'json']);
        file_put_contents($root.'/composer.lock', composerFixture('lock.json')."\n");
        $changed = runScout($application, 'check', $root, ['--format' => 'json']);

        expect($first['exit'])->toBe(1)
            ->and($first['json']['checks'][0]['state'])->toBe('fresh')
            ->and($first['json']['summary']['executed'])->toBe(1)
            ->and($first['json']['findings'][0]['evidence']['affected_versions'])->toBe('>=1.0.0,<1.2.3')
            ->and($cached['exit'])->toBe(1)
            ->and($cached['json']['checks'][0]['state'])->toBe('cached')
            ->and($cached['json']['summary']['executed'])->toBe(0)
            ->and($cached['json']['summary']['cached'])->toBe(1)
            ->and($cached['json']['findings'][1]['id'])->toBe($first['json']['findings'][1]['id'])
            ->and($status['json']['checks'][0]['state'])->toBe('cached')
            ->and($policy['json']['checks'][0]['state'])->toBe('cached')
            ->and($changed['json']['checks'][0]['state'])->toBe('fresh')
            ->and($runner->runs)->toBe(2);
    } finally {
        removeScout($root);
    }
});

it('does not start composer offline or without a lockfile', function () {
    $root = composerTree();
    file_put_contents($root.'/stack-scout.yaml', composerConfig());
    unlink($root.'/composer.lock');
    $runner = new ScriptedProcessRunner(new ProcessResult(1, composerFixture('audit-2.4-findings.json'), '', false, false));
    $application = composerApplication($runner);

    try {
        $missing = runScout($application, 'check', $root, ['--ci' => true, '--format' => 'json']);
        file_put_contents($root.'/composer.lock', composerFixture('lock.json'));
        $offline = runScout($application, 'check', $root, ['--offline' => true, '--format' => 'json']);

        expect($missing['exit'])->toBe(2)
            ->and($missing['raw'])->toContain('composer_lock_missing')
            ->and($offline['json']['checks'][0]['diagnostics'][0]['code'])->toBe('offline')
            ->and($runner->runs)->toBe(0);
    } finally {
        removeScout($root);
    }
});

it('shows an unconfigured OpenAI integration beside a critical composer finding', function () {
    $root = composerTree();
    $secret = 'sk-test-stack-scout-secret';
    file_put_contents($root.'/composer.json', json_encode([
        'require' => [
            'php' => '^8.3',
            'laravel/framework' => '^12.0',
            'openai-php/laravel' => '^0.11.0',
        ],
    ], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/.env', "OPENAI_API_KEY={$secret}\nOPENAI_ORGANIZATION=org-test\n");
    file_put_contents($root.'/stack-scout.yaml', composerConfig());
    $runner = new ScriptedProcessRunner(new ProcessResult(1, composerFixture('audit-2.4-findings.json'), '', false, false));
    $http = new ScriptedHttpTransport([]);
    $application = new Application(
        new ProviderRegistry([
            new ComposerAuditProvider($runner, ['COMPOSER_POLICY' => null, 'COMPOSER_AUDIT_ABANDONED' => null]),
            new ModelLifecycleProvider($http),
        ]),
        new FrozenClock(new DateTimeImmutable('2026-01-01T12:00:00Z')),
        0,
    );

    try {
        $result = runScout($application, 'check', $root);
        $quiet = runScout($application, 'check', $root, [], true);
        $blob = $result['raw'].$quiet['raw'];

        expect($result['exit'])->toBe(1)
            ->and($result['raw'])->toContain('AI lifecycle')
            ->and($result['raw'])->toContain('Unconfigured')
            ->and($result['raw'])->toContain('AI INTEGRATIONS')
            ->and($result['raw'])->toContain('[OPENAI] openai-php/laravel')
            ->and($result['raw'])->toContain('UNCONFIGURED')
            ->and($result['raw'])->toContain('OPENAI_MODEL=gpt-4o')
            ->and($result['raw'])->toContain('CRITICAL')
            ->and($quiet['raw'])->toContain('AI lifecycle')
            ->and($quiet['raw'])->toContain('Unconfigured')
            ->and($quiet['raw'])->toContain('[OPENAI] openai-php/laravel UNCONFIGURED')
            ->and($http->requests)->toBe([])
            ->and($blob)->not->toContain($secret)
            ->and($blob)->not->toContain('org-test')
            ->and($blob)->not->toContain('OPENAI_API_KEY')
            ->and($blob)->not->toContain('OPENAI_ORGANIZATION');
    } finally {
        removeScout($root);
    }
});
