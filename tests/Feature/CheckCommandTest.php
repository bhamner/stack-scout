<?php

declare(strict_types=1);

use StackScout\Application;
use StackScout\Configuration\CheckDefinition;
use StackScout\Configuration\Duration;
use StackScout\Configuration\IncompleteHandling;
use StackScout\Configuration\Interval;
use StackScout\Configuration\Policy;
use StackScout\Configuration\ProjectConfiguration;
use StackScout\Engine\CheckRecord;
use StackScout\Engine\CheckResult;
use StackScout\Engine\CheckSnapshot;
use StackScout\Engine\Completeness;
use StackScout\Engine\Coverage;
use StackScout\Engine\FingerprintCheckInputs;
use StackScout\Engine\FrozenClock;
use StackScout\Engine\ProviderRegistry;
use StackScout\Engine\RunProjectChecks;
use StackScout\Engine\RunRequest;
use StackScout\Engine\Scope;
use StackScout\Findings\Severity;
use StackScout\Findings\Source;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\OpenLock;
use Tests\Support\SampleFinding;
use Tests\Support\SequenceResultStore;
use Tests\Support\TestProvider;

function scoutRoot(): string
{
    $root = sys_get_temp_dir().'/stack-scout-'.bin2hex(random_bytes(4));
    mkdir($root);
    file_put_contents($root.'/composer.lock', "one\n");

    return $root;
}

function scoutConfig(string $interval = '24h', string $failOn = 'critical', string $check = 'example.synthetic', string $provider = 'synthetic'): string
{
    return <<<YAML
version: 1
policy:
  report_on: critical
  fail_on: {$failOn}
  incomplete: warn
  ci_incomplete: fail
checks:
  {$check}:
    provider: {$provider}
    enabled: true
    interval: {$interval}
    timeout: 30s
    invalidate_on: [composer.lock]
    options:
      scope: all
      include_dev: true
YAML;
}

function writeScout(string $root, string $yaml): void
{
    file_put_contents($root.'/stack-scout.yaml', $yaml);
}

/**
 * @param  array<string, mixed>  $options
 * @return array{exit: int, json: array<string, mixed>, raw: string, error: string}
 */
function runScout(Application $application, string $command, string $root, array $options = [], bool $quiet = false): array
{
    $tester = new CommandTester($application->find($command));
    $execute = ['verbosity' => $quiet ? OutputInterface::VERBOSITY_QUIET : OutputInterface::VERBOSITY_NORMAL, 'capture_stderr_separately' => true];
    $exit = $tester->execute(['--project' => $root, ...$options], $execute);
    $raw = $tester->getDisplay();
    $decoded = json_decode($raw, true);

    return [
        'exit' => $exit,
        'json' => is_array($decoded) ? $decoded : [],
        'raw' => $raw,
        'error' => $tester->getErrorOutput(),
    ];
}

function scoutApp(TestProvider $provider, string $instant): Application
{
    return new Application(new ProviderRegistry([$provider]), new FrozenClock(new DateTimeImmutable($instant)), 0);
}

function removeScout(string $root): void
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

        removeScout($path);
    }

    rmdir($root);
}

it('runs a check once and reuses the cached critical finding', function () {
    $root = scoutRoot();
    writeScout($root, scoutConfig());
    $finding = SampleFinding::make();
    $first = new TestProvider(SampleFinding::completeWith($finding));
    $second = new TestProvider(SampleFinding::completeWith(SampleFinding::make(rule: 'EXAMPLE-002')));

    try {
        $created = runScout(scoutApp($first, '2026-01-01T12:00:00Z'), 'check', $root, ['--format' => 'json']);
        $cached = runScout(scoutApp($second, '2026-01-02T11:59:59Z'), 'check', $root, ['--format' => 'json']);

        expect($created['exit'])->toBe(1)
            ->and($first->runs)->toBe(1)
            ->and($created['json']['summary']['executed'])->toBe(1)
            ->and($created['json']['findings'][0]['id'])->toBe($finding->id)
            ->and($cached['exit'])->toBe(1)
            ->and($second->runs)->toBe(0)
            ->and($cached['json']['summary']['cached'])->toBe(1)
            ->and($cached['json']['checks'][0]['state'])->toBe('cached')
            ->and($cached['json']['findings'][0]['id'])->toBe($finding->id);
    } finally {
        removeScout($root);
    }
});

it('refreshes when an input changes or the interval expires and keeps the first-seen time', function () {
    $root = scoutRoot();
    writeScout($root, scoutConfig());
    $original = SampleFinding::make();
    $later = SampleFinding::make(firstSeenAt: new DateTimeImmutable('2026-02-01T12:00:00Z'));
    $changed = new TestProvider(SampleFinding::completeWith($later));
    $expired = new TestProvider(SampleFinding::completeWith($original));

    try {
        runScout(scoutApp(new TestProvider(SampleFinding::completeWith($original)), '2026-01-01T12:00:00Z'), 'check', $root, ['--format' => 'json']);
        file_put_contents($root.'/composer.lock', "two\n");
        $refreshed = runScout(scoutApp($changed, '2026-01-01T13:00:00Z'), 'check', $root, ['--format' => 'json']);
        file_put_contents($root.'/composer.lock', "two\n");
        $boundary = runScout(scoutApp($expired, '2026-01-02T13:00:00Z'), 'check', $root, ['--format' => 'json']);

        expect($changed->runs)->toBe(1)
            ->and($refreshed['json']['findings'][0]['first_seen_at'])->toBe('2026-01-01T12:00:00Z')
            ->and($expired->runs)->toBe(1)
            ->and($boundary['json']['checks'][0]['state'])->toBe('fresh');
    } finally {
        removeScout($root);
    }
});

it('forces a cached check without overriding offline or a held lock', function () {
    $root = scoutRoot();
    writeScout($root, scoutConfig());
    $finding = SampleFinding::make();
    $forced = new TestProvider(SampleFinding::completeWith($finding));
    $offline = new TestProvider(SampleFinding::completeWith($finding), offline: false);
    $locked = new TestProvider(SampleFinding::completeWith($finding));

    try {
        runScout(scoutApp(new TestProvider(SampleFinding::completeWith($finding)), '2026-01-01T12:00:00Z'), 'check', $root, ['--format' => 'json']);
        $force = runScout(scoutApp($forced, '2026-01-01T13:00:00Z'), 'check', $root, ['--format' => 'json', '--force' => true]);
        $blocked = runScout(scoutApp($offline, '2026-01-01T13:00:00Z'), 'check', $root, ['--format' => 'json', '--offline' => true, '--force' => true]);
        $lock = $root.'/.stack-scout/locks/'.hash('sha256', 'example.synthetic').'.lock';
        $handle = fopen($lock, 'c');
        expect($handle)->toBeResource();
        flock($handle, LOCK_EX);
        file_put_contents($root.'/composer.lock', "three\n");
        $contention = runScout(scoutApp($locked, '2026-01-01T13:00:00Z'), 'check', $root, ['--format' => 'json']);
        flock($handle, LOCK_UN);
        fclose($handle);

        expect($forced->runs)->toBe(1)
            ->and($force['json']['checks'][0]['state'])->toBe('fresh')
            ->and($offline->runs)->toBe(0)
            ->and($blocked['json']['checks'][0]['state'])->toBe('cached')
            ->and($locked->runs)->toBe(0)
            ->and($contention['exit'])->toBe(1)
            ->and($contention['json']['checks'][0]['diagnostics'][0]['code'])->toBe('lock_contention');
    } finally {
        removeScout($root);
    }
});

it('reads status without calling the provider or writing the cache', function () {
    $root = scoutRoot();
    writeScout($root, scoutConfig());
    $provider = new TestProvider(SampleFinding::partialWithoutFindings());

    try {
        runScout(scoutApp(new TestProvider(SampleFinding::completeWith(SampleFinding::make())), '2026-01-01T12:00:00Z'), 'check', $root, ['--format' => 'json']);
        $cache = $root.'/.stack-scout/cache/v1/'.hash('sha256', 'example.synthetic').'.json';
        $before = file_get_contents($cache);
        $status = runScout(scoutApp($provider, '2026-01-02T12:00:00Z'), 'status', $root, ['--format' => 'json']);

        expect($provider->runs)->toBe(0)
            ->and(file_get_contents($cache))->toBe($before)
            ->and($status['json']['checks'][0]['state'])->toBe('stale')
            ->and($status['json']['summary']['executed'])->toBe(0)
            ->and($status['exit'])->toBe(1);
    } finally {
        removeScout($root);
    }
});

it('preserves an unresolved critical when a later attempt fails or is partial', function () {
    $root = scoutRoot();
    writeScout($root, scoutConfig());
    $critical = SampleFinding::make();
    $other = SampleFinding::make(rule: 'EXAMPLE-002');
    $failed = new TestProvider(SampleFinding::completeWith($other), fail: true);
    $partial = new TestProvider(SampleFinding::partialWith([$other]));

    try {
        runScout(scoutApp(new TestProvider(SampleFinding::completeWith($critical)), '2026-01-01T12:00:00Z'), 'check', $root, ['--format' => 'json']);
        file_put_contents($root.'/composer.lock', "two\n");
        $failure = runScout(scoutApp($failed, '2026-01-01T13:00:00Z'), 'check', $root, ['--format' => 'json']);
        file_put_contents($root.'/composer.lock', "three\n");
        $omitted = runScout(scoutApp($partial, '2026-01-01T14:00:00Z'), 'check', $root, ['--format' => 'json']);
        $ids = array_map(fn (array $finding): string => $finding['id'], $omitted['json']['findings']);

        expect($failure['exit'])->toBe(1)
            ->and($failure['json']['checks'][0]['state'])->toBe('stale')
            ->and($failure['json']['findings'][0]['id'])->toBe($critical->id)
            ->and($omitted['exit'])->toBe(1)
            ->and($ids)->toContain($critical->id)
            ->and($ids)->toContain($other->id);
    } finally {
        removeScout($root);
    }
});

it('cools down a failed fingerprint until the retry time', function () {
    $root = scoutRoot();
    writeScout($root, scoutConfig());
    $early = new TestProvider(SampleFinding::partialWithoutFindings(), fail: true);
    $later = new TestProvider(SampleFinding::partialWithoutFindings(), fail: true);

    try {
        $first = runScout(scoutApp(new TestProvider(SampleFinding::partialWithoutFindings(), fail: true), '2026-01-01T12:00:00Z'), 'check', $root, ['--format' => 'json', '--ci' => true]);
        $cooled = runScout(scoutApp($early, '2026-01-01T12:04:00Z'), 'check', $root, ['--format' => 'json', '--ci' => true]);
        $ready = runScout(scoutApp($later, '2026-01-01T12:05:00Z'), 'check', $root, ['--format' => 'json', '--ci' => true]);

        expect($first['exit'])->toBe(2)
            ->and($early->runs)->toBe(0)
            ->and($cooled['exit'])->toBe(2)
            ->and($cooled['json']['checks'][0]['diagnostics'][0]['code'])->toBe('cooldown')
            ->and($later->runs)->toBe(1)
            ->and($ready['exit'])->toBe(2);
    } finally {
        removeScout($root);
    }
});

it('does not treat a corrupt cache or an offline provider as a clean pass', function () {
    $root = scoutRoot();
    writeScout($root, scoutConfig());
    $offline = new TestProvider(SampleFinding::partialWithoutFindings(), offline: false);

    try {
        $miss = runScout(scoutApp($offline, '2026-01-01T12:00:00Z'), 'check', $root, ['--format' => 'json', '--offline' => true, '--ci' => true]);
        $cache = $root.'/.stack-scout/cache/v1';
        mkdir($cache, 0700, true);
        file_put_contents($cache.'/'.hash('sha256', 'example.synthetic').'.json', '{');
        $corrupt = runScout(scoutApp(new TestProvider(SampleFinding::partialWithoutFindings()), '2026-01-01T12:00:00Z'), 'status', $root, ['--format' => 'json']);

        expect($offline->runs)->toBe(0)
            ->and($miss['exit'])->toBe(2)
            ->and($miss['json']['checks'][0]['state'])->toBe('unavailable')
            ->and($corrupt['exit'])->toBe(2)
            ->and($corrupt['json']['checks'][0]['diagnostics'][0]['code'])->toBe('corrupt_cache')
            ->and(is_dir($root.'/.stack-scout/cache/v1'))->toBeTrue();
    } finally {
        removeScout($root);
    }
});

it('rejects unknown selection and a cache symlink before provider work', function () {
    $root = scoutRoot();
    $outside = scoutRoot();
    writeScout($root, scoutConfig());
    file_put_contents($outside.'/secret.json', '{"clean":true}');
    $provider = new TestProvider(SampleFinding::completeWith(SampleFinding::make()));
    $directory = $root.'/.stack-scout/cache/v1';
    mkdir($directory, 0700, true);
    symlink($outside.'/secret.json', $directory.'/'.hash('sha256', 'example.synthetic').'.json');

    try {
        $unknown = runScout(scoutApp($provider, '2026-01-01T12:00:00Z'), 'check', $root, ['--format' => 'json', '--only' => ['missing.check']]);
        $escaped = runScout(scoutApp(new TestProvider(SampleFinding::completeWith(SampleFinding::make())), '2026-01-01T12:00:00Z'), 'check', $root, ['--format' => 'json']);

        expect($unknown['exit'])->toBe(3)
            ->and($unknown['error'])->toContain('Unknown check')
            ->and($provider->runs)->toBe(0)
            ->and($escaped['exit'])->toBe(3)
            ->and($escaped['error'])->toContain('symlink')
            ->and(file_get_contents($outside.'/secret.json'))->toBe('{"clean":true}');
    } finally {
        removeScout($root);
        removeScout($outside);
    }
});

it('re-evaluates a changed failure threshold without running the provider', function () {
    $root = scoutRoot();
    writeScout($root, scoutConfig(failOn: 'none'));
    $second = new TestProvider(SampleFinding::completeWith(SampleFinding::make()));

    try {
        $allowed = runScout(scoutApp(new TestProvider(SampleFinding::completeWith(SampleFinding::make())), '2026-01-01T12:00:00Z'), 'check', $root, ['--format' => 'json']);
        writeScout($root, scoutConfig());
        $blocking = runScout(scoutApp($second, '2026-01-01T13:00:00Z'), 'check', $root, ['--format' => 'json']);

        expect($allowed['exit'])->toBe(0)
            ->and($second->runs)->toBe(0)
            ->and($blocking['exit'])->toBe(1)
            ->and($blocking['json']['summary']['cached'])->toBe(1);
    } finally {
        removeScout($root);
    }
});

it('skips custom commands unless they are explicitly allowed and online', function () {
    $root = scoutRoot();
    writeScout($root, scoutConfig(check: 'custom.project', provider: 'custom-command'));
    $clean = new CheckResult(Completeness::Complete, [], new Coverage(Scope::All, true, true), [], new Source('custom-command'));
    $blocked = new TestProvider($clean, 'custom-command', false);
    $allowed = new TestProvider($clean, 'custom-command', false);
    $offline = new TestProvider($clean, 'custom-command', false);

    try {
        $skipped = runScout(scoutApp($blocked, '2026-01-01T12:00:00Z'), 'check', $root, ['--format' => 'json', '--ci' => true]);
        $ran = runScout(scoutApp($allowed, '2026-01-01T12:00:00Z'), 'check', $root, ['--format' => 'json', '--allow-custom' => true]);
        file_put_contents($root.'/composer.lock', "two\n");
        $local = runScout(scoutApp($offline, '2026-01-01T13:00:00Z'), 'check', $root, ['--format' => 'json', '--allow-custom' => true, '--offline' => true, '--ci' => true]);

        expect($blocked->runs)->toBe(0)
            ->and($skipped['exit'])->toBe(2)
            ->and($skipped['json']['checks'][0]['diagnostics'][0]['code'])->toBe('custom_command_not_allowed')
            ->and($allowed->runs)->toBe(1)
            ->and($ran['exit'])->toBe(0)
            ->and($offline->runs)->toBe(0)
            ->and($local['exit'])->toBe(2);
    } finally {
        removeScout($root);
    }
});

it('shows unknown severity and hides a non-actionable finding in text output', function () {
    $root = scoutRoot();
    writeScout($root, scoutConfig(failOn: 'none'));
    $unknown = SampleFinding::make(rule: 'UNKNOWN-1', severity: Severity::Unknown);
    $low = SampleFinding::make(rule: 'LOW-1', severity: Severity::Low, version: '1.0.0', package: 'hidden/pkg');
    $provider = new TestProvider(new CheckResult(
        Completeness::Complete,
        [$unknown, $low],
        new Coverage(Scope::All, true, true),
        [],
        new Source('synthetic'),
    ));

    try {
        $text = runScout(scoutApp($provider, '2026-01-01T12:00:00Z'), 'check', $root);
        $json = runScout(scoutApp(new TestProvider(SampleFinding::completeWith($unknown)), '2026-01-01T12:00:00Z'), 'check', $root, ['--format' => 'json']);
        $ids = array_map(fn (array $finding): string => $finding['id'], $json['json']['findings']);

        expect($text['exit'])->toBe(0)
            ->and($text['raw'])->toContain('unknown')
            ->and($text['raw'])->toContain($unknown->resource->name)
            ->and($text['raw'])->not->toContain($low->resource->name)
            ->and($ids)->toContain($unknown->id)
            ->and($ids)->toContain($low->id);
    } finally {
        removeScout($root);
    }
});

it('omits a clean check from quiet output', function () {
    $root = scoutRoot();
    writeScout($root, scoutConfig(failOn: 'none'));
    $provider = new TestProvider(new CheckResult(
        Completeness::Complete,
        [],
        new Coverage(Scope::All, true, true),
        [],
        new Source('synthetic'),
    ));

    try {
        $quiet = runScout(scoutApp($provider, '2026-01-01T12:00:00Z'), 'check', $root, [], true);

        expect($quiet['exit'])->toBe(0)
            ->and($quiet['raw'])->toContain('OK — no reportable findings')
            ->and($quiet['raw'])->not->toContain('example.synthetic');
    } finally {
        removeScout($root);
    }
});

it('does not run a provider again when another refresh finished first', function () {
    $root = scoutRoot();
    $definition = new CheckDefinition(
        'example.synthetic',
        'synthetic',
        true,
        Interval::parse('24h'),
        Duration::parse('30s'),
        ['composer.lock'],
        ['scope' => 'all'],
    );
    $configuration = new ProjectConfiguration(1, new Policy(
        Severity::Critical,
        Severity::Critical,
        IncompleteHandling::Warn,
        IncompleteHandling::Fail,
    ), ['example.synthetic' => $definition]);
    $provider = new TestProvider(SampleFinding::completeWith(SampleFinding::make()));
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T12:00:00Z'));
    $fingerprint = (new FingerprintCheckInputs($clock))->hash($root, $definition, $provider);
    $record = (new CheckRecord(null, null, null))->recordAttempt(new CheckSnapshot(
        SampleFinding::completeWith(SampleFinding::make()),
        $fingerprint->value,
        'synthetic-1',
        new DateTimeImmutable('2026-01-01T12:00:00Z'),
    ));
    $store = new SequenceResultStore([null, $record]);

    try {
        $report = (new RunProjectChecks(
            new ProviderRegistry([$provider]),
            $store,
            new OpenLock,
            new FingerprintCheckInputs($clock),
            $clock,
        ))->execute($configuration, $root, new RunRequest(true, false, false, false, false, []));

        expect($provider->runs)->toBe(0)
            ->and($store->saved)->toBe([])
            ->and($report->checks[0]->state->value)->toBe('cached')
            ->and($report->policy->exitCode)->toBe(1);
    } finally {
        removeScout($root);
    }
});
