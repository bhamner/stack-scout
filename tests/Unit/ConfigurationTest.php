<?php

declare(strict_types=1);

use StackScout\Configuration\Duration;
use StackScout\Configuration\Interval;
use StackScout\Configuration\InvalidConfiguration;
use StackScout\Configuration\ParseProjectConfiguration;
use StackScout\Configuration\RelativePath;
use StackScout\Engine\Applicability;
use StackScout\Engine\ProviderRegistry;
use StackScout\Findings\Severity;
use Tests\Support\SampleFinding;
use Tests\Support\SyntheticProvider;

function validConfiguration(): string
{
    return <<<'YAML'
version: 1
policy:
  report_on: critical
  fail_on: none
  incomplete: warn
  ci_incomplete: fail
checks:
  example.synthetic:
    provider: synthetic
    enabled: true
    interval: 24h
    timeout: 30s
    invalidate_on:
      - composer.json
    options:
      scope: direct
      include_dev: false
YAML;
}

it('parses durations, intervals, and relative paths', function () {
    expect(Duration::parse('30s')->seconds)->toBe(30)
        ->and(Duration::parse('24h')->seconds)->toBe(86400)
        ->and(Duration::parse('366d')->seconds)->toBe(366 * 86400)
        ->and(Duration::parse('24h', Duration::MAX_TIMEOUT_SECONDS)->seconds)->toBe(86400)
        ->and(Interval::parse('always')->always)->toBeTrue()
        ->and(Interval::parse('manual')->manual)->toBeTrue()
        ->and(Interval::parse('15m')->duration?->seconds)->toBe(900);

    expect(fn () => Duration::parse('0s'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Interval::parse('24'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Duration::parse('367d'))->toThrow(InvalidArgumentException::class, 'too large')
        ->and(fn () => Duration::parse('999999999999999999999s'))->toThrow(InvalidArgumentException::class, 'too large')
        ->and(fn () => Duration::parse('25h', Duration::MAX_TIMEOUT_SECONDS))->toThrow(InvalidArgumentException::class, 'too large')
        ->and(fn () => RelativePath::parse('../secrets'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RelativePath::parse('/etc/passwd'))->toThrow(InvalidArgumentException::class);
});

it('parses a versioned configuration', function () {
    $configuration = (new ParseProjectConfiguration)->parse(validConfiguration());
    $check = $configuration->checks['example.synthetic'];

    expect($configuration->version)->toBe(1)
        ->and($configuration->policy->reportOn)->toBe(Severity::Critical)
        ->and($configuration->policy->failOn)->toBeNull()
        ->and($check->interval->duration?->seconds)->toBe(86400)
        ->and($check->timeout->seconds)->toBe(30)
        ->and($check->invalidateOn)->toBe(['composer.json'])
        ->and($check->options)->toBe(['scope' => 'direct', 'include_dev' => false]);
});

it('rejects malformed configuration', function (string $yaml, string $message) {
    expect(fn () => (new ParseProjectConfiguration)->parse($yaml))
        ->toThrow(InvalidConfiguration::class, $message);
})->with([
    'unknown key' => ["version: 1\nextra: true\n", 'Unknown key'],
    'schema version' => ["version: 2\npolicy: {}\nchecks: {}\n", 'Schema version'],
    'string version' => ["version: \"1\"\npolicy: {}\nchecks: {}\n", 'Schema version'],
    'duplicate check' => ["version: 1\npolicy: {}\nchecks:\n  example.synthetic: {}\n  example.synthetic: {}\n", 'Duplicate key'],
    'unsafe tag' => ["version: 1\npayload: !!php/object 'O:8:\"stdClass\":0:{}'\n", 'unsupported built-in tag'],
    'custom tag' => ["version: 1\nfoo: !custom bar\n", 'Tags support is not enabled'],
    'enabled string' => [str_replace('enabled: true', 'enabled: yes', validConfiguration()), 'boolean'],
    'bad interval' => [str_replace('interval: 24h', 'interval: 0s', validConfiguration()), 'Duration'],
    'huge interval' => [str_replace('interval: 24h', 'interval: 367d', validConfiguration()), 'too large'],
    'huge timeout' => [str_replace('timeout: 30s', 'timeout: 25h', validConfiguration()), 'too large'],
    'escaped path' => [str_replace('composer.json', '../composer.json', validConfiguration()), 'project-relative'],
    'secret option' => [str_replace('scope: direct', "scope: direct\n      token: hidden", validConfiguration()), 'secrets'],
    'singular credential option' => [str_replace('scope: direct', "scope: direct\n      credential: hidden", validConfiguration()), 'secrets'],
    'unknown severity' => [str_replace('report_on: critical', 'report_on: unknown', validConfiguration()), 'report_on'],
    'report none' => [str_replace('report_on: critical', 'report_on: none', validConfiguration()), 'report_on'],
]);

it('rejects a configuration file that escapes the project root', function () {
    $root = sys_get_temp_dir().'/stack-scout-'.bin2hex(random_bytes(4));
    $outside = sys_get_temp_dir().'/stack-scout-'.bin2hex(random_bytes(4));
    mkdir($root);
    mkdir($outside);
    file_put_contents($outside.'/secret.yaml', validConfiguration());
    symlink($outside.'/secret.yaml', $root.'/stack-scout.yaml');

    try {
        expect(fn () => (new ParseProjectConfiguration)->parseFile($root))
            ->toThrow(InvalidConfiguration::class, 'escapes');
    } finally {
        unlink($root.'/stack-scout.yaml');
        unlink($outside.'/secret.yaml');
        rmdir($root);
        rmdir($outside);
    }
});

it('reads a configuration file inside the project root', function () {
    $root = sys_get_temp_dir().'/stack-scout-'.bin2hex(random_bytes(4));
    mkdir($root);
    file_put_contents($root.'/stack-scout.yaml', validConfiguration());

    try {
        $configuration = (new ParseProjectConfiguration)->parseFile($root);

        expect($configuration->checks)->toHaveKey('example.synthetic');
    } finally {
        unlink($root.'/stack-scout.yaml');
        rmdir($root);
    }
});

it('keeps an environment credential reference in configuration', function () {
    $yaml = str_replace(
        'scope: direct',
        "scope: direct\n      credentials:\n        openai: env:PROJECT_OPENAI_TOKEN",
        validConfiguration(),
    );
    $check = (new ParseProjectConfiguration)->parse($yaml)->checks['example.synthetic'];

    expect($check->options['credentials'])->toBe(['openai' => 'env:PROJECT_OPENAI_TOKEN']);
});

it('reports a missing configuration file', function () {
    $root = sys_get_temp_dir().'/stack-scout-'.bin2hex(random_bytes(4));
    mkdir($root);

    try {
        expect(fn () => (new ParseProjectConfiguration)->parseFile($root))
            ->toThrow(InvalidConfiguration::class, 'missing');
    } finally {
        rmdir($root);
    }
});

it('asks the registered provider to validate options', function () {
    $parser = new ParseProjectConfiguration;
    $configuration = $parser->parse(str_replace('scope: direct', 'scope: sideways', validConfiguration()));
    $registry = new ProviderRegistry([
        new SyntheticProvider(SampleFinding::completeWith(SampleFinding::make()), Applicability::applicable()),
    ]);

    expect(fn () => $registry->assertConfigured($configuration))
        ->toThrow(InvalidConfiguration::class, 'Scope must be all or direct');

    $valid = $parser->parse(validConfiguration());

    $registry->assertConfigured($valid);

    expect($registry->has('synthetic'))->toBeTrue();
});

it('rejects a check whose provider is not registered', function () {
    $configuration = (new ParseProjectConfiguration)->parse(validConfiguration());

    expect(fn () => (new ProviderRegistry([]))->assertConfigured($configuration))
        ->toThrow(InvalidConfiguration::class, 'Unknown provider [synthetic]');
});
