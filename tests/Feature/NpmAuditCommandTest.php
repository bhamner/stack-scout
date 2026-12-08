<?php

declare(strict_types=1);

use StackScout\Application;
use StackScout\Composer\ComposerAuditProvider;
use StackScout\Engine\FrozenClock;
use StackScout\Engine\ProviderRegistry;
use StackScout\Npm\NpmAuditProvider;
use StackScout\Process\ProcessResult;
use Tests\Support\ScriptedProcessRunner;

function npmApplication(ScriptedProcessRunner $runner): Application
{
    return new Application(
        new ProviderRegistry([new NpmAuditProvider($runner)]),
        new FrozenClock(new DateTimeImmutable('2026-01-01T12:00:00Z')),
        0,
    );
}

function npmConfig(string $failOn = 'critical', string $scope = 'all', bool $includeDev = true): string
{
    $include = $includeDev ? 'true' : 'false';

    return <<<YAML
version: 1
policy:
  report_on: critical
  fail_on: {$failOn}
  incomplete: warn
  ci_incomplete: fail
checks:
  security.npm:
    provider: npm-audit
    enabled: true
    interval: 24h
    timeout: 30s
    invalidate_on: [package.json, package-lock.json, npm-shrinkwrap.json]
    options:
      scope: {$scope}
      include_dev: {$include}
YAML;
}

it('reuses an npm result until the lockfile changes', function () {
    $root = npmTree();
    file_put_contents($root.'/stack-scout.yaml', npmConfig());
    $runner = new ScriptedProcessRunner(new ProcessResult(1, npmFixture('audit-findings.json'), '', false, false));
    $application = npmApplication($runner);

    try {
        $first = runScout($application, 'check', $root, ['--format' => 'json']);
        $cached = runScout($application, 'check', $root, ['--format' => 'json']);
        $status = runScout($application, 'status', $root, ['--format' => 'json']);
        file_put_contents($root.'/package-lock.json', npmFixture('lock.json')."\n");
        $changed = runScout($application, 'check', $root, ['--format' => 'json']);

        expect($first['exit'])->toBe(1)
            ->and($first['json']['checks'][0]['state'])->toBe('fresh')
            ->and($first['json']['summary']['executed'])->toBe(1)
            ->and($first['json']['findings'][0]['evidence']['affected_versions'])->toBe('>=1.0.0 <1.2.3')
            ->and($cached['exit'])->toBe(1)
            ->and($cached['json']['checks'][0]['state'])->toBe('cached')
            ->and($cached['json']['summary']['executed'])->toBe(0)
            ->and($cached['json']['summary']['cached'])->toBe(1)
            ->and($status['json']['checks'][0]['state'])->toBe('cached')
            ->and($changed['json']['checks'][0]['state'])->toBe('fresh')
            ->and($runner->runs)->toBe(2);
    } finally {
        removeScout($root);
    }
});

it('hides low npm findings from a critical report and still fails on a low gate', function () {
    $root = npmTree();
    file_put_contents($root.'/stack-scout.yaml', npmConfig());
    $runner = new ScriptedProcessRunner(new ProcessResult(1, npmFixture('audit-low.json'), '', false, false));
    $application = npmApplication($runner);

    try {
        $critical = runScout($application, 'check', $root);
        $json = runScout($application, 'check', $root, ['--format' => 'json']);
        file_put_contents($root.'/stack-scout.yaml', npmConfig('low'));
        $low = runScout($application, 'check', $root, ['--format' => 'json']);

        expect($critical['exit'])->toBe(0)
            ->and($critical['raw'])->toContain('Deprecated package example-tool')
            ->and($critical['raw'])->not->toContain('Low development tooling leak')
            ->and($json['json']['findings'])->toHaveCount(2)
            ->and($low['exit'])->toBe(1)
            ->and($low['json']['checks'][0]['state'])->toBe('cached');
    } finally {
        removeScout($root);
    }
});

it('does not start npm offline or without a lockfile', function () {
    $root = npmTree();
    file_put_contents($root.'/stack-scout.yaml', npmConfig());
    unlink($root.'/package-lock.json');
    $runner = new ScriptedProcessRunner(new ProcessResult(1, npmFixture('audit-findings.json'), '', false, false));
    $application = npmApplication($runner);

    try {
        $missing = runScout($application, 'check', $root, ['--ci' => true, '--format' => 'json']);
        file_put_contents($root.'/package-lock.json', npmFixture('lock.json'));
        $offline = runScout($application, 'check', $root, ['--offline' => true, '--format' => 'json']);

        expect($missing['exit'])->toBe(2)
            ->and($missing['raw'])->toContain('npm_lock_missing')
            ->and($offline['json']['checks'][0]['diagnostics'][0]['code'])->toBe('offline')
            ->and($runner->runs)->toBe(0);
    } finally {
        removeScout($root);
    }
});

it('keeps composer and npm failures and cache entries independent', function () {
    $root = npmTree();
    file_put_contents($root.'/composer.json', composerFixture('manifest.json'));
    file_put_contents($root.'/composer.lock', composerFixture('lock.json'));
    file_put_contents($root.'/stack-scout.yaml', <<<'YAML'
version: 1
policy:
  report_on: critical
  fail_on: critical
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
  security.npm:
    provider: npm-audit
    enabled: true
    interval: 24h
    timeout: 30s
    invalidate_on: [package.json, package-lock.json]
    options:
      scope: all
      include_dev: true
YAML);
    $composer = new ScriptedProcessRunner(new ProcessResult(1, 'not-json', '', false, false));
    $npm = new ScriptedProcessRunner(new ProcessResult(1, npmFixture('audit-findings.json'), '', false, false));
    $application = new Application(
        new ProviderRegistry([
            new ComposerAuditProvider($composer, ['COMPOSER_POLICY' => null, 'COMPOSER_AUDIT_ABANDONED' => null]),
            new NpmAuditProvider($npm),
        ]),
        new FrozenClock(new DateTimeImmutable('2026-01-01T12:00:00Z')),
        0,
    );

    try {
        $first = runScout($application, 'check', $root, ['--format' => 'json']);
        $cached = runScout($application, 'check', $root, ['--format' => 'json']);
        file_put_contents($root.'/package-lock.json', npmFixture('lock.json')."\n");
        $npmChanged = runScout($application, 'check', $root, ['--format' => 'json']);
        $composerAfterNpm = $composer->runs;
        $npmAfterNpm = $npm->runs;
        file_put_contents($root.'/composer.lock', composerFixture('lock.json')."\n");
        $composerChanged = runScout($application, 'check', $root, ['--only' => ['security.composer'], '--format' => 'json']);

        expect($first['exit'])->toBe(1)
            ->and($first['json']['summary']['executed'])->toBe(2)
            ->and($first['json']['checks'][0]['diagnostics'][0]['code'])->toBe('composer_failed')
            ->and($first['json']['checks'][1]['state'])->toBe('fresh')
            ->and($first['json']['findings'][0]['check_id'])->toBe('security.npm')
            ->and($cached['json']['summary']['executed'])->toBe(0)
            ->and($cached['json']['summary']['cached'])->toBe(1)
            ->and($npmChanged['json']['checks'][0]['state'])->toBe('unavailable')
            ->and($npmChanged['json']['checks'][1]['state'])->toBe('fresh')
            ->and($composerAfterNpm)->toBe(1)
            ->and($npmAfterNpm)->toBe(2)
            ->and($composerChanged['json']['summary']['executed'])->toBe(1)
            ->and($composer->runs)->toBe(2)
            ->and($npm->runs)->toBe(2);
    } finally {
        removeScout($root);
    }
});

it('refreshes a cached npm result when the registry changes and does not store credentials', function () {
    $root = npmTree();
    mkdir($root.'/bin');
    $token = 'npm_secret_token_do_not_store';
    file_put_contents($root.'/.npmrc', "registry=https://registry.example\n//registry.example/:_authToken={$token}\n");
    file_put_contents($root.'/stack-scout.yaml', npmConfig());
    $runner = new ScriptedProcessRunner(new ProcessResult(1, npmFixture('audit-findings.json'), '', false, false));
    $application = new Application(
        new ProviderRegistry([new NpmAuditProvider($runner, environment: ['HOME' => $root.'/home', 'PATH' => $root.'/bin'])]),
        new FrozenClock(new DateTimeImmutable('2026-01-01T12:00:00Z')),
        0,
    );

    try {
        $first = runScout($application, 'check', $root, ['--format' => 'json']);
        $cache = '';
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/.stack-scout', FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $contents = file_get_contents($file->getPathname());
                $cache .= is_string($contents) ? $contents : '';
            }
        }

        file_put_contents($root.'/.npmrc', "registry=https://registry.example\n//registry.example/:_authToken=npm_rotated_secret_token\n");
        $rotated = runScout($application, 'check', $root, ['--format' => 'json']);
        file_put_contents($root.'/.npmrc', "registry=https://other.example\n");
        $moved = runScout($application, 'check', $root, ['--format' => 'json']);

        expect($first['json']['checks'][0]['state'])->toBe('fresh')
            ->and($cache)->not->toContain($token)
            ->and($rotated['json']['checks'][0]['state'])->toBe('cached')
            ->and($moved['json']['checks'][0]['state'])->toBe('fresh')
            ->and($runner->runs)->toBe(2);
    } finally {
        removeScout($root);
    }
});
