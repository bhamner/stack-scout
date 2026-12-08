<?php

declare(strict_types=1);

use StackScout\Configuration\CheckDefinition;
use StackScout\Configuration\Duration;
use StackScout\Configuration\Interval;
use StackScout\Engine\CheckContext;
use StackScout\Engine\Completeness;
use StackScout\Engine\FrozenClock;
use StackScout\Findings\Category;
use StackScout\Findings\Severity;
use StackScout\Npm\NpmAuditProvider;
use StackScout\Process\ProcessResult;
use Tests\Support\ScriptedProcessRunner;

/**
 * @param  array<string, mixed>  $options
 */
function npmContext(string $root, array $options = ['scope' => 'all', 'include_dev' => true]): CheckContext
{
    return CheckContext::open($root, new CheckDefinition(
        'security.npm',
        'npm-audit',
        true,
        Interval::parse('24h'),
        Duration::parse('30s'),
        ['package.json', 'package-lock.json', 'npm-shrinkwrap.json'],
        $options,
    ), new FrozenClock(new DateTimeImmutable('2026-01-01T12:00:00Z')), false);
}

function npmTree(string $manifest = 'manifest.json', string $lock = 'lock.json'): string
{
    $root = sys_get_temp_dir().'/stack-scout-'.bin2hex(random_bytes(4));
    mkdir($root);
    file_put_contents($root.'/package.json', npmFixture($manifest));
    file_put_contents($root.'/package-lock.json', npmFixture($lock));

    return $root;
}

/**
 * @return array{provider: NpmAuditProvider, runner: ScriptedProcessRunner}
 */
function npmProvider(string $fixture, int $exitCode = 1, bool $timedOut = false, bool $notFound = false, bool $tooLarge = false): array
{
    $runner = new ScriptedProcessRunner(new ProcessResult($exitCode, npmFixture($fixture), '', $timedOut, $notFound, $tooLarge));

    return ['provider' => new NpmAuditProvider($runner), 'runner' => $runner];
}

it('normalizes an npm findings exit without treating it as a scanner failure', function () {
    $root = npmTree();
    ['provider' => $provider, 'runner' => $runner] = npmProvider('audit-findings.json');
    $before = file_get_contents($root.'/package-lock.json');

    try {
        $result = $provider->run(npmContext($root));
        $ids = array_map(fn ($finding) => $finding->id, $result->findings);
        $critical = $result->findings[0];
        $logger = $result->findings[1];
        $moderate = $result->findings[2];
        $tool = $result->findings[3];
        $scoped = $result->findings[4];
        $deprecated = $result->findings[5];

        expect($result->completeness)->toBe(Completeness::Complete)
            ->and($result->isClean())->toBeFalse()
            ->and($runner->runs)->toBe(1)
            ->and($runner->commands[0])->toBe(['npm', '--ignore-scripts', 'audit', '--json', '--package-lock-only'])
            ->and($runner->directories[0])->toBe(realpath($root))
            ->and($runner->timeouts[0])->toBe(30)
            ->and(file_get_contents($root.'/package-lock.json'))->toBe($before)
            ->and($ids)->toBe([
                'security.npm:1001:example-http:1.2.0',
                'security.npm:1002:example-logger:1.0.0',
                'security.npm:1003:example-http:1.2.0',
                'security.npm:1005:example-tool:3.1.0',
                'security.npm:GHSA-example-scope:@example/scoped:4.0.0',
                'security.npm:deprecated:example-tool:3.1.0',
            ])
            ->and($critical->severity)->toBe(Severity::Critical)
            ->and($critical->evidence->sourceSeverity)->toBe('critical')
            ->and($critical->evidence->affectedVersions)->toBe('>=1.0.0 <1.2.3')
            ->and($critical->evidence->aliases)->toBe(['CVE-2024-0001', 'GHSA-example-http'])
            ->and($critical->evidence->score)->toBe('9.8')
            ->and($critical->source->url)->toBe('https://github.com/advisories/GHSA-example-http')
            ->and($critical->resource->direct)->toBeTrue()
            ->and($critical->resource->dev)->toBeFalse()
            ->and($critical->remediation?->summary)->toContain('No fix is available.')
            ->and($logger->severity)->toBe(Severity::High)
            ->and($logger->resource->direct)->toBeFalse()
            ->and($logger->resource->version)->toBe('1.0.0')
            ->and($logger->remediation?->summary)->toContain('example-http')
            ->and($moderate->severity)->toBe(Severity::Medium)
            ->and($moderate->evidence->sourceSeverity)->toBe('moderate')
            ->and($tool->severity)->toBe(Severity::Low)
            ->and($tool->resource->dev)->toBeTrue()
            ->and($tool->remediation?->summary)->toContain('A compatible fixed version was not verified.')
            ->and($scoped->resource->direct)->toBeFalse()
            ->and($scoped->remediation?->summary)->toContain('example-logger')
            ->and($deprecated->category)->toBe(Category::AbandonedDependency)
            ->and($deprecated->severity)->toBe(Severity::Info)
            ->and($deprecated->remediation?->summary)->toContain('example-tool is no longer maintained');
    } finally {
        removeScout($root);
    }
});

it('recommends a compatible npm release and reports a breaking upgrade without preferring it', function () {
    $fixedRoot = npmTree('manifest.json', 'lock-minimal.json');
    $majorRoot = npmTree('manifest.json', 'lock-minimal.json');
    $parentRoot = npmTree('manifest.json', 'lock-minimal.json');
    ['provider' => $fixedProvider] = npmProvider('audit-fixed.json');
    ['provider' => $majorProvider] = npmProvider('audit-major.json');
    ['provider' => $parentProvider] = npmProvider('audit-parent.json');

    try {
        $fixed = $fixedProvider->run(npmContext($fixedRoot))->findings[0];
        $major = $majorProvider->run(npmContext($majorRoot))->findings[0];
        $parent = $parentProvider->run(npmContext($parentRoot))->findings[0];

        expect($fixed->severity)->toBe(Severity::High)
            ->and($fixed->remediation?->preferredVersion)->toBe('1.2.3')
            ->and($fixed->remediation?->fixedVersions)->toBe(['1.2.3'])
            ->and($fixed->remediation?->summary)->toContain('Verified compatible release: 1.2.3.')
            ->and($major->remediation?->preferredVersion)->toBeNull()
            ->and($major->remediation?->fixedVersions)->toBe(['2.0.0'])
            ->and($major->remediation?->summary)->toContain('npm reports a breaking upgrade to 2.0.0.')
            ->and($parent->remediation?->preferredVersion)->toBeNull()
            ->and($parent->remediation?->fixedVersions)->toBe([])
            ->and($parent->remediation?->summary)->toContain('npm reports updating example-logger to 2.2.0.');
    } finally {
        removeScout($fixedRoot);
        removeScout($majorRoot);
        removeScout($parentRoot);
    }
});

it('filters npm findings by direct scope and development dependencies', function () {
    $root = npmTree();
    ['provider' => $directProvider, 'runner' => $directRunner] = npmProvider('audit-findings.json');
    ['provider' => $prodProvider, 'runner' => $prodRunner] = npmProvider('audit-findings.json');

    try {
        $direct = array_map(fn ($finding) => $finding->id, $directProvider->run(npmContext($root, ['scope' => 'direct', 'include_dev' => true]))->findings);
        $production = $prodProvider->run(npmContext($root, ['scope' => 'all', 'include_dev' => false]));

        expect($direct)->toBe([
            'security.npm:1001:example-http:1.2.0',
            'security.npm:1003:example-http:1.2.0',
            'security.npm:1005:example-tool:3.1.0',
            'security.npm:deprecated:example-tool:3.1.0',
        ])
            ->and($directRunner->commands[0])->not->toContain('--omit=dev')
            ->and(array_map(fn ($finding) => $finding->id, $production->findings))->toBe([
                'security.npm:1001:example-http:1.2.0',
                'security.npm:1002:example-logger:1.0.0',
                'security.npm:1003:example-http:1.2.0',
                'security.npm:GHSA-example-scope:@example/scoped:4.0.0',
            ])
            ->and($prodRunner->commands[0])->toContain('--omit=dev');
    } finally {
        removeScout($root);
    }
});

it('preserves unknown npm severity and accepts lockfile version 2', function () {
    $unknownRoot = npmTree('manifest.json', 'lock-minimal.json');
    $v2Root = npmTree('manifest.json', 'lock-v2.json');
    ['provider' => $unknownProvider] = npmProvider('audit-unknown.json', 0);
    ['provider' => $v2Provider] = npmProvider('audit-fixed.json', 0);

    try {
        $unknown = $unknownProvider->run(npmContext($unknownRoot));
        $v2 = $v2Provider->run(npmContext($v2Root));

        expect($unknown->completeness)->toBe(Completeness::Complete)
            ->and($unknown->findings[0]->severity)->toBe(Severity::Unknown)
            ->and($unknown->findings[0]->evidence->sourceSeverity)->toBe('severe')
            ->and($v2->completeness)->toBe(Completeness::Complete)
            ->and($v2->findings[0]->resource->version)->toBe('1.2.0');
    } finally {
        removeScout($unknownRoot);
        removeScout($v2Root);
    }
});

it('uses npm-shrinkwrap.json and workspace declarations without guessing versions', function () {
    $root = npmTree('manifest.json', 'lock-minimal.json');
    file_put_contents($root.'/npm-shrinkwrap.json', npmFixture('shrinkwrap.json'));
    $workspace = npmTree('manifest-workspace.json', 'lock-workspace.json');
    ['provider' => $provider] = npmProvider('audit-fixed.json');
    ['provider' => $workspaceProvider] = npmProvider('audit-fixed.json');

    try {
        $shrinkwrap = $provider->run(npmContext($root))->findings[0];
        $resolved = $workspaceProvider->run(npmContext($workspace))->findings[0];

        expect($shrinkwrap->resource->version)->toBe('9.9.9')
            ->and($resolved->resource->direct)->toBeTrue()
            ->and($resolved->resource->version)->toBe('1.2.0')
            ->and($resolved->remediation?->preferredVersion)->toBe('1.2.3');
    } finally {
        removeScout($root);
        removeScout($workspace);
    }
});

it('distinguishes npm scanner failures from a clean audit', function () {
    $cleanRoot = npmTree('manifest.json', 'lock-minimal.json');
    $failedRoot = npmTree();
    ['provider' => $cleanProvider, 'runner' => $cleanRunner] = npmProvider('audit-clean.json', 0);
    ['provider' => $malformed] = npmProvider('audit-malformed.txt', 1);
    ['provider' => $network] = npmProvider('audit-network.json', 1);
    ['provider' => $unsupported] = npmProvider('audit-v1.json', 1);
    ['provider' => $timedOut] = npmProvider('audit-clean.json', 1, true);
    ['provider' => $missingBinary] = npmProvider('audit-clean.json', 127, false, true);
    ['provider' => $tooLarge] = npmProvider('audit-clean.json', 1, false, false, true);
    ['provider' => $lockProvider, 'runner' => $lockRunner] = npmProvider('audit-malformed.txt');

    try {
        $clean = $cleanProvider->run(npmContext($cleanRoot));
        expect($clean->isClean())->toBeTrue()
            ->and($clean->completeness)->toBe(Completeness::Complete)
            ->and($cleanRunner->runs)->toBe(1)
            ->and($malformed->run(npmContext($failedRoot))->diagnostics[0]->code)->toBe('npm_failed')
            ->and($network->run(npmContext($failedRoot))->diagnostics[0]->code)->toBe('npm_network')
            ->and($network->run(npmContext($failedRoot))->isClean())->toBeFalse()
            ->and($unsupported->run(npmContext($failedRoot))->diagnostics[0]->code)->toBe('npm_output_unsupported')
            ->and($timedOut->run(npmContext($failedRoot))->diagnostics[0]->code)->toBe('npm_timeout')
            ->and($missingBinary->run(npmContext($failedRoot))->diagnostics[0]->code)->toBe('npm_missing')
            ->and($tooLarge->run(npmContext($failedRoot))->diagnostics[0]->code)->toBe('npm_output_too_large');

        unlink($failedRoot.'/package-lock.json');
        file_put_contents($failedRoot.'/package-lock.json', npmFixture('lock-invalid.json'));
        expect($lockProvider->run(npmContext($failedRoot))->diagnostics[0]->code)->toBe('npm_lock_invalid')
            ->and($lockRunner->runs)->toBe(0);
        file_put_contents($failedRoot.'/package-lock.json', npmFixture('lock-v1.json'));
        expect($lockProvider->run(npmContext($failedRoot))->diagnostics[0]->code)->toBe('npm_lock_unsupported');
        file_put_contents($failedRoot.'/package.json', npmFixture('manifest-invalid.json'));
        file_put_contents($failedRoot.'/package-lock.json', npmFixture('lock-minimal.json'));
        expect($lockProvider->run(npmContext($failedRoot))->diagnostics[0]->code)->toBe('npm_manifest_invalid')
            ->and($lockRunner->runs)->toBe(0);
    } finally {
        removeScout($cleanRoot);
        removeScout($failedRoot);
    }
});

it('describes the npm provider contract', function () {
    $root = sys_get_temp_dir().'/stack-scout-'.bin2hex(random_bytes(4));
    mkdir($root);
    $provider = new NpmAuditProvider(new ScriptedProcessRunner(new ProcessResult(0, '', '', false, false)));

    try {
        expect($provider->applicability(npmContext($root))->status->value)->toBe('inapplicable')
            ->and($provider->inputs(npmContext($root)))->toBe(['package.json', 'package-lock.json', 'npm-shrinkwrap.json'])
            ->and($provider->worksOffline())->toBeFalse()
            ->and($provider->revision())->toBe('npm-audit-1')
            ->and(fn () => $provider->validateOptions(['token' => true]))->toThrow(InvalidArgumentException::class, 'Unknown option');
        file_put_contents($root.'/package.json', "{}\n");
        expect($provider->applicability(npmContext($root))->status->value)->toBe('applicable');
    } finally {
        removeScout($root);
    }
});
