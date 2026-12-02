<?php

declare(strict_types=1);

use StackScout\Configuration\CheckDefinition;
use StackScout\Configuration\Duration;
use StackScout\Configuration\Interval;
use StackScout\Engine\Applicability;
use StackScout\Engine\CheckContext;
use StackScout\Engine\FrozenClock;
use StackScout\Engine\SystemClock;
use StackScout\Findings\Severity;
use Tests\Support\SampleFinding;
use Tests\Support\SyntheticProvider;

it('returns a scripted offline result without reading the project', function () {
    $root = sys_get_temp_dir().'/stack-scout-'.bin2hex(random_bytes(4));
    mkdir($root);
    $finding = SampleFinding::make(severity: Severity::Unknown, sourceSeverity: 'critical');
    $provider = new SyntheticProvider(
        SampleFinding::completeWith($finding),
        Applicability::inapplicable('No manifest is present.'),
        ['composer.lock'],
    );
    $definition = new CheckDefinition(
        'example.synthetic',
        SyntheticProvider::ID,
        true,
        Interval::parse('always'),
        Duration::parse('30s'),
        [],
        ['inputs' => ['composer.json']],
    );
    $now = new DateTimeImmutable('2026-01-01T12:00:00Z');
    $context = CheckContext::open($root, $definition, new FrozenClock($now), true);

    try {
        expect($provider->applicability($context)->reason)->toBe('No manifest is present.')
            ->and($provider->inputs($context))->toBe(['composer.json'])
            ->and($provider->revision())->toBe('synthetic-1')
            ->and($provider->worksOffline())->toBeTrue()
            ->and($provider->run($context)->findings[0]->severity)->toBe(Severity::Unknown)
            ->and($context->deadline->format(DateTimeImmutable::ATOM))->toBe('2026-01-01T12:00:30+00:00')
            ->and($context->offline)->toBeTrue()
            ->and($context->projectRoot)->toBe(realpath($root));
    } finally {
        rmdir($root);
    }
});

it('uses a fixed clock and rejects a deadline before the observed time', function () {
    $root = sys_get_temp_dir();
    $definition = new CheckDefinition(
        'example.synthetic',
        'synthetic',
        true,
        Interval::parse('manual'),
        Duration::parse('1s'),
        [],
        [],
    );
    $now = new DateTimeImmutable('2026-01-01T12:00:00Z');
    $clock = new FrozenClock($now);

    expect($clock->now())->toBe($clock->now())
        ->and((new SystemClock)->now()->getOffset())->toBe(0);

    expect(fn () => new CheckContext($root, $definition, $now, $now->modify('-1 second'), false))
        ->toThrow(InvalidArgumentException::class, 'Deadline');
});
