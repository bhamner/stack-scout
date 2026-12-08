<?php

declare(strict_types=1);

use StackScout\Composer\ComposerAuditProvider;
use StackScout\Configuration\CheckDefinition;
use StackScout\Configuration\Duration;
use StackScout\Configuration\Interval;
use StackScout\Engine\CheckContext;
use StackScout\Engine\Completeness;
use StackScout\Engine\FingerprintCheckInputs;
use StackScout\Engine\FrozenClock;
use StackScout\Engine\Scope;
use StackScout\Findings\Category;
use StackScout\Findings\Severity;
use StackScout\Process\ProcessResult;
use Tests\Support\ScriptedProcessRunner;

/**
 * @param  array<string, mixed>  $options
 */
function composerContext(string $root, array $options = ['scope' => 'all', 'include_dev' => true], bool $verbose = false): CheckContext
{
    return CheckContext::open($root, new CheckDefinition(
        'security.composer',
        'composer-audit',
        true,
        Interval::parse('24h'),
        Duration::parse('30s'),
        ['composer.json', 'composer.lock'],
        $options,
    ), new FrozenClock(new DateTimeImmutable('2026-01-01T12:00:00Z')), false, $verbose);
}

function composerTree(string $manifest = 'manifest.json', string $lock = 'lock.json'): string
{
    $root = sys_get_temp_dir().'/stack-scout-'.bin2hex(random_bytes(4));
    mkdir($root);
    file_put_contents($root.'/composer.json', composerFixture($manifest));
    file_put_contents($root.'/composer.lock', composerFixture($lock));

    return $root;
}

/**
 * @return array{provider: ComposerAuditProvider, runner: ScriptedProcessRunner}
 */
function composerProvider(string $fixture, int $exitCode = 1, bool $timedOut = false, bool $notFound = false): array
{
    $runner = new ScriptedProcessRunner(new ProcessResult($exitCode, composerFixture($fixture), '', $timedOut, $notFound));

    return [
        'provider' => new ComposerAuditProvider($runner, ['COMPOSER_POLICY' => null, 'COMPOSER_AUDIT_ABANDONED' => null]),
        'runner' => $runner,
    ];
}

it('normalizes a composer 2.4 findings exit without treating it as a scanner failure', function () {
    $root = composerTree();
    ['provider' => $provider, 'runner' => $runner] = composerProvider('audit-2.4-findings.json', 4);
    $before = file_get_contents($root.'/composer.lock');

    try {
        $result = $provider->run(composerContext($root));
        $ids = array_map(fn ($finding) => $finding->id, $result->findings);
        $client = $result->findings[0];
        $logger = $result->findings[1];
        $abandoned = $result->findings[2];

        expect($result->completeness)->toBe(Completeness::Complete)
            ->and($result->isClean())->toBeFalse()
            ->and($runner->runs)->toBe(1)
            ->and($runner->commands[0])->toBe([
                'composer', '--no-interaction', '--no-plugins', '--no-scripts', '--no-ansi', '--working-dir='.realpath($root), 'audit', '--locked', '--format=json',
            ])
            ->and($runner->environments[0]['COMPOSER'] ?? null)->toBe(realpath($root).DIRECTORY_SEPARATOR.'composer.json')
            ->and($runner->directories[0])->toBe(realpath($root))
            ->and($runner->timeouts[0])->toBe(30)
            ->and($ids)->toBe([
                'security.composer:PKSA-example-0001:example/http-client:1.2.0',
                'security.composer:PKSA-example-0002:example/logger:1.0.0',
                'security.composer:abandoned:example/legacy:0.9.0',
            ])
            ->and($client->severity)->toBe(Severity::Unknown)
            ->and($client->evidence->sourceSeverity)->toBeNull()
            ->and($client->evidence->affectedVersions)->toBe('>=1.0.0,<1.2.3')
            ->and($client->evidence->aliases)->toBe(['CVE-2024-0001', 'GHSA-example-0001'])
            ->and($client->source->url)->toBe('https://github.com/advisories/GHSA-example-0001')
            ->and($client->resource->direct)->toBeTrue()
            ->and($client->resource->dev)->toBeFalse()
            ->and($client->remediation?->preferredVersion)->toBeNull()
            ->and($client->remediation?->summary)->toContain('A compatible fixed version was not verified.')
            ->and($logger->severity)->toBe(Severity::Critical)
            ->and($logger->evidence->sourceSeverity)->toBe('critical')
            ->and($logger->resource->direct)->toBeFalse()
            ->and($logger->remediation?->summary)->toContain('example/support')
            ->and($abandoned->category)->toBe(Category::AbandonedDependency)
            ->and($abandoned->severity)->toBe(Severity::Info)
            ->and($abandoned->remediation?->summary)->toContain('example/from-lock')
            ->and(file_get_contents($root.'/composer.lock'))->toBe($before);
    } finally {
        removeScout($root);
    }
});

it('uses live abandonment from composer 2.11 instead of the lock snapshot', function () {
    $root = composerTree();
    ['provider' => $provider] = composerProvider('audit-2.11-abandoned.json', 1);

    try {
        $result = $provider->run(composerContext($root));
        $abandoned = $result->findings[2];

        expect($result->completeness)->toBe(Completeness::Complete)
            ->and($abandoned->remediation?->summary)->toContain('example/modern')
            ->and($result->diagnostics)->toBe([]);
    } finally {
        removeScout($root);
    }
});

it('recommends a fixed release only when the advisory names a compatible version', function () {
    $root = composerTree();
    ['provider' => $provider] = composerProvider('audit-fixed.json', 1);

    try {
        $result = $provider->run(composerContext($root));
        $finding = $result->findings[0];

        expect($finding->severity)->toBe(Severity::High)
            ->and($finding->remediation?->preferredVersion)->toBe('1.2.3')
            ->and($finding->remediation?->fixedVersions)->toBe(['1.2.3', '2.0.0'])
            ->and($finding->remediation?->summary)->toContain('Verified compatible release: 1.2.3');
    } finally {
        removeScout($root);
    }
});

it('filters to direct dependencies and can exclude development packages', function () {
    $root = composerTree();
    $direct = composerProvider('audit-2.4-findings.json', 4);
    $production = composerProvider('audit-2.4-findings.json', 4);

    try {
        $directResult = $direct['provider']->run(composerContext($root, ['scope' => 'direct', 'include_dev' => true]));
        $productionResult = $production['provider']->run(composerContext($root, ['scope' => 'all', 'include_dev' => false]));
        $directIds = array_map(fn ($finding) => $finding->id, $directResult->findings);
        $productionIds = array_map(fn ($finding) => $finding->id, $productionResult->findings);

        expect($directResult->coverage->scope)->toBe(Scope::Direct)
            ->and($directIds)->toBe([
                'security.composer:PKSA-example-0001:example/http-client:1.2.0',
                'security.composer:abandoned:example/legacy:0.9.0',
            ])
            ->and($production['runner']->commands[0])->toContain('--no-dev')
            ->and($productionIds)->toBe([
                'security.composer:PKSA-example-0001:example/http-client:1.2.0',
                'security.composer:PKSA-example-0002:example/logger:1.0.0',
            ]);
    } finally {
        removeScout($root);
    }
});

it('keeps ignored advisories visible and refuses a disabled audit as a clean result', function () {
    $root = composerTree();
    $ignored = composerProvider('audit-2.11-ignored.json', 0);
    $disabled = composerProvider('audit-disabled.json', 0);
    $policy = composerTree('manifest-policy-disabled.json');
    $policyRun = composerProvider('audit-2.4-findings.json', 1);

    try {
        $ignoredResult = $ignored['provider']->run(composerContext($root));
        $disabledResult = $disabled['provider']->run(composerContext($root));
        $policyResult = $policyRun['provider']->run(composerContext($policy));
        $codes = array_map(fn ($diagnostic) => $diagnostic->code, $ignoredResult->diagnostics);

        expect($ignoredResult->completeness)->toBe(Completeness::Partial)
            ->and($ignoredResult->findings[0]->id)->toBe('security.composer:PKSA-example-0003:example/http-client:1.2.0')
            ->and($ignoredResult->findings[0]->severity)->toBe(Severity::Low)
            ->and($codes)->toContain('audit_ignores_configured')
            ->and($codes)->toContain('advisory_source_unreachable')
            ->and($disabledResult->completeness)->toBe(Completeness::Unavailable)
            ->and($disabledResult->isClean())->toBeFalse()
            ->and($disabledResult->diagnostics[0]->code)->toBe('audit_disabled')
            ->and($policyResult->diagnostics[0]->code)->toBe('audit_disabled')
            ->and($policyRun['runner']->runs)->toBe(0);
    } finally {
        removeScout($root);
        removeScout($policy);
    }
});

it('marks coverage incomplete when configured ignores or abandoned packages are omitted', function () {
    $ignored = composerTree('manifest-ignore.json');
    $abandoned = composerTree('manifest-abandoned-ignore.json');
    $ignoreRun = composerProvider('audit-2.4-clean.json', 0);
    $abandonedRun = composerProvider('audit-2.11-abandoned.json', 2);

    try {
        $ignoreResult = $ignoreRun['provider']->run(composerContext($ignored));
        $abandonedResult = $abandonedRun['provider']->run(composerContext($abandoned));
        $ignoreCodes = array_map(fn ($diagnostic) => $diagnostic->code, $ignoreResult->diagnostics);
        $abandonedIds = array_map(fn ($finding) => $finding->category, $abandonedResult->findings);

        expect($ignoreResult->completeness)->toBe(Completeness::Partial)
            ->and($ignoreCodes)->toContain('audit_ignores_omitted')
            ->and($abandonedResult->completeness)->toBe(Completeness::Partial)
            ->and($abandonedResult->diagnostics[0]->code)->toBe('abandoned_ignored')
            ->and($abandonedIds)->not->toContain(Category::AbandonedDependency);
    } finally {
        removeScout($ignored);
        removeScout($abandoned);
    }
});

it('distinguishes operational failures from a usable audit document', function () {
    $root = composerTree();
    $malformed = composerProvider('audit-malformed.txt', 1);
    $timeout = new ScriptedProcessRunner(new ProcessResult(1, composerFixture('audit-2.4-clean.json'), '', true, false));
    $missing = new ScriptedProcessRunner(new ProcessResult(127, '', 'not found', false, true));
    $timeoutProvider = new ComposerAuditProvider($timeout, ['COMPOSER_POLICY' => null, 'COMPOSER_AUDIT_ABANDONED' => null]);
    $missingProvider = new ComposerAuditProvider($missing, ['COMPOSER_POLICY' => null, 'COMPOSER_AUDIT_ABANDONED' => null]);

    try {
        $failed = $malformed['provider']->run(composerContext($root));
        $timed = $timeoutProvider->run(composerContext($root));
        $absent = $missingProvider->run(composerContext($root));
        unlink($root.'/composer.lock');
        $unlocked = $malformed['provider']->run(composerContext($root));
        file_put_contents($root.'/composer.lock', composerFixture('lock-invalid.json'));
        $invalid = $malformed['provider']->run(composerContext($root));

        expect($failed->diagnostics[0]->code)->toBe('composer_failed')
            ->and($timed->diagnostics[0]->code)->toBe('composer_timeout')
            ->and($absent->diagnostics[0]->code)->toBe('composer_missing')
            ->and($unlocked->diagnostics[0]->code)->toBe('composer_lock_missing')
            ->and($invalid->diagnostics[0]->code)->toBe('composer_lock_invalid')
            ->and($malformed['runner']->runs)->toBe(1);
    } finally {
        removeScout($root);
    }
});

it('preserves an unrecognized severity string as unknown', function () {
    $root = composerTree();
    $json = str_replace('"severity": "critical"', '"severity": "severe"', composerFixture('audit-2.11-abandoned.json'));
    $runner = new ScriptedProcessRunner(new ProcessResult(1, $json, '', false, false));
    $provider = new ComposerAuditProvider($runner, ['COMPOSER_POLICY' => null, 'COMPOSER_AUDIT_ABANDONED' => null]);

    try {
        $result = $provider->run(composerContext($root));
        $logger = $result->findings[1];

        expect($logger->severity)->toBe(Severity::Unknown)
            ->and($logger->evidence->sourceSeverity)->toBe('severe');
    } finally {
        removeScout($root);
    }
});

it('applies only when a composer manifest is inside the project', function () {
    $root = sys_get_temp_dir().'/stack-scout-'.bin2hex(random_bytes(4));
    mkdir($root);
    $provider = new ComposerAuditProvider;

    try {
        expect($provider->applicability(composerContext($root))->status->value)->toBe('inapplicable')
            ->and($provider->inputs(composerContext($root)))->toBe(['composer.json', 'composer.lock'])
            ->and($provider->worksOffline())->toBeFalse()
            ->and($provider->revision())->toBe('composer-audit-3')
            ->and(fn () => $provider->validateOptions(['scope' => 'all', 'token' => 'secret']))->toThrow(InvalidArgumentException::class, 'Unknown option');

        file_put_contents($root.'/composer.json', "{}\n");

        expect($provider->applicability(composerContext($root))->status->value)->toBe('applicable');
    } finally {
        removeScout($root);
    }
});

it('audits the fingerprinted composer files when COMPOSER points elsewhere', function () {
    $root = composerTree();
    $previous = getenv('COMPOSER');
    putenv('COMPOSER=/tmp/not-this-project/composer.json');
    ['provider' => $provider, 'runner' => $runner] = composerProvider('audit-2.4-clean.json', 0);

    try {
        $provider->run(composerContext($root));
        $environment = $runner->environments[0] ?? [];

        expect($environment['COMPOSER'] ?? null)->toBe(realpath($root).DIRECTORY_SEPARATOR.'composer.json')
            ->and($runner->commands[0])->toContain('--working-dir='.realpath($root))
            ->and($environment)->not->toHaveKey('COMPOSER_POLICY');
    } finally {
        if ($previous === false) {
            putenv('COMPOSER');
        } else {
            putenv('COMPOSER='.$previous);
        }

        removeScout($root);
    }
});

it('accepts composer audit exit code 1 with duplicated and object-key advisories', function () {
    $root = composerTree();
    ['provider' => $provider] = composerProvider('audit-2.9-exit-one.json', 1);

    try {
        $result = $provider->run(composerContext($root));

        expect($result->completeness)->toBe(Completeness::Complete)
            ->and($result->findings)->toHaveCount(2);
    } finally {
        removeScout($root);
    }
});

it('returns one critical vulnerability for direct-only reporting', function () {
    $root = composerTree();
    ['provider' => $provider] = composerProvider('audit-2.9-exit-one.json', 1);

    try {
        $criticals = array_values(array_filter(
            $provider->run(composerContext($root, ['scope' => 'direct', 'include_dev' => true]))->findings,
            fn ($finding) => $finding->category === Category::Vulnerability && $finding->severity === Severity::Critical,
        ));

        expect($criticals)->toHaveCount(1)
            ->and($criticals[0]->resource->name)->toBe('example/http-client')
            ->and($criticals[0]->evidence->advisoryId)->toBe('PKSA-example-critical-direct');
    } finally {
        removeScout($root);
    }
});

it('preserves unknown-severity findings from a composer 2.9 audit document', function () {
    $root = composerTree();
    ['provider' => $provider] = composerProvider('audit-2.9-null-fields.json', 1);

    try {
        $finding = $provider->run(composerContext($root))->findings[0];

        expect($finding->severity)->toBe(Severity::Unknown)
            ->and($finding->evidence->sourceSeverity)->toBeNull();
    } finally {
        removeScout($root);
    }
});

it('adds parse diagnostics detail when verbose context is enabled', function () {
    $root = composerTree();
    $runner = new ScriptedProcessRunner(new ProcessResult(1, composerFixture('audit-2.9-malformed-advisory.json'), '', false, false));
    $runner->enqueue(new ProcessResult(0, "Composer version 2.9.2 2024-01-01 00:00:00\n", '', false, false));
    $provider = new ComposerAuditProvider($runner, ['COMPOSER_POLICY' => null, 'COMPOSER_AUDIT_ABANDONED' => null]);

    try {
        $result = $provider->run(composerContext($root, ['scope' => 'all', 'include_dev' => true], verbose: true));
        $detail = $result->diagnostics[0]->verboseDetail ?? '';

        expect($result->diagnostics[0]->code)->toBe('composer_output_invalid')
            ->and($result->diagnostics[0]->message)->toContain('missing advisoryId')
            ->and($detail)->toContain('composer_version=Composer version 2.9.2')
            ->and($detail)->toContain('process_exit_code=1')
            ->and($detail)->toContain('validation=advisory_missing_id');
    } finally {
        removeScout($root);
    }
});

it('changes the composer fingerprint when audit policy environment changes without storing secrets', function () {
    $root = composerTree();
    $fingerprints = new FingerprintCheckInputs(new FrozenClock(new DateTimeImmutable('2026-01-01T12:00:00Z')));
    $definition = composerContext($root)->definition;
    $base = new ComposerAuditProvider(new ScriptedProcessRunner(new ProcessResult(0, '', '', false, false)), ['COMPOSER_POLICY' => null, 'COMPOSER_AUDIT_ABANDONED' => null]);
    $changed = new ComposerAuditProvider(new ScriptedProcessRunner(new ProcessResult(0, '', '', false, false)), ['COMPOSER_POLICY' => 'off', 'COMPOSER_AUDIT_ABANDONED' => 'ignore']);
    $secret = new ComposerAuditProvider(new ScriptedProcessRunner(new ProcessResult(0, '', '', false, false)), ['COMPOSER_POLICY' => 'ghp_secret_token_value', 'COMPOSER_AUDIT_ABANDONED' => null]);
    $otherSecret = new ComposerAuditProvider(new ScriptedProcessRunner(new ProcessResult(0, '', '', false, false)), ['COMPOSER_POLICY' => 'npm_other_secret_token', 'COMPOSER_AUDIT_ABANDONED' => null]);

    try {
        $first = $fingerprints->hash($root, $definition, $base)->value;
        $second = $fingerprints->hash($root, $definition, $changed)->value;

        expect($second)->not->toBe($first)
            ->and($fingerprints->hash($root, $definition, $secret)->value)->toBe($fingerprints->hash($root, $definition, $otherSecret)->value)
            ->and(implode("\n", $secret->factors(composerContext($root))))->not->toContain('ghp_secret_token_value')
            ->and($secret->factors(composerContext($root))['composer_policy'])->toBe('unrecognized');
    } finally {
        removeScout($root);
    }
});
