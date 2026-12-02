<?php

declare(strict_types=1);

use StackScout\Configuration\CheckDefinition;
use StackScout\Configuration\Duration;
use StackScout\Configuration\Interval;
use StackScout\Engine\Applicability;
use StackScout\Engine\FingerprintCheckInputs;
use StackScout\Engine\FrozenClock;
use Tests\Support\SampleFinding;
use Tests\Support\SyntheticProvider;

function fingerprintRoot(): string
{
    $root = sys_get_temp_dir().'/stack-scout-'.bin2hex(random_bytes(4));
    mkdir($root);

    return $root;
}

function fingerprintDefinition(
    string $interval = '24h',
    bool $enabled = true,
    array $options = ['scope' => 'all'],
    array $invalidateOn = [],
    string $timeout = '30s',
): CheckDefinition {
    return new CheckDefinition(
        'example.synthetic',
        'synthetic',
        $enabled,
        Interval::parse($interval),
        Duration::parse($timeout),
        $invalidateOn,
        $options,
    );
}

it('hashes file content, provider inputs, and revision without schedule or time', function () {
    $root = fingerprintRoot();
    file_put_contents($root.'/composer.lock', "one\n");
    $provider = new SyntheticProvider(SampleFinding::partialWithoutFindings(), Applicability::applicable(), ['composer.lock']);
    $early = new FingerprintCheckInputs(new FrozenClock(new DateTimeImmutable('2026-01-01T12:00:00Z')));
    $later = new FingerprintCheckInputs(new FrozenClock(new DateTimeImmutable('2026-06-01T12:00:00Z')));
    $daily = fingerprintDefinition();
    $hourly = fingerprintDefinition('1h', false, timeout: '2m');

    try {
        $first = $early->hash($root, $daily, $provider);
        $same = $later->hash($root, $hourly, $provider);

        file_put_contents($root.'/composer.lock', "two\n");
        $changed = $early->hash($root, $daily, $provider);
        $revised = $early->hash($root, $daily, new SyntheticProvider(
            SampleFinding::partialWithoutFindings(),
            Applicability::applicable(),
            ['composer.lock'],
            'synthetic-2',
        ));

        expect($first->value)->toBe($same->value)
            ->and($changed->value)->not->toBe($first->value)
            ->and($revised->value)->not->toBe($first->value);
    } finally {
        unlink($root.'/composer.lock');
        rmdir($root);
    }
});

it('includes additional inputs and distinguishes projects with the same files', function () {
    $left = fingerprintRoot();
    $right = fingerprintRoot();
    file_put_contents($left.'/composer.lock', "same\n");
    file_put_contents($right.'/composer.lock', "same\n");
    file_put_contents($left.'/composer.json', "{}\n");
    $provider = new SyntheticProvider(SampleFinding::partialWithoutFindings(), Applicability::applicable(), ['composer.lock']);
    $fingerprints = new FingerprintCheckInputs(new FrozenClock(new DateTimeImmutable('2026-01-01T12:00:00Z')));
    $base = fingerprintDefinition();
    $extra = fingerprintDefinition(invalidateOn: ['composer.json']);

    try {
        $leftHash = $fingerprints->hash($left, $base, $provider);
        $rightHash = $fingerprints->hash($right, $base, $provider);
        $withExtra = $fingerprints->hash($left, $extra, $provider);
        file_put_contents($left.'/composer.json', "{\"name\":\"changed\"}\n");
        $changedExtra = $fingerprints->hash($left, $extra, $provider);

        expect($leftHash->value)->not->toBe($rightHash->value)
            ->and($withExtra->value)->not->toBe($leftHash->value)
            ->and($changedExtra->value)->not->toBe($withExtra->value);
    } finally {
        unlink($left.'/composer.lock');
        unlink($left.'/composer.json');
        unlink($right.'/composer.lock');
        rmdir($left);
        rmdir($right);
    }
});

it('uses a missing sentinel and ignores option key order', function () {
    $root = fingerprintRoot();
    $provider = new SyntheticProvider(SampleFinding::partialWithoutFindings(), Applicability::applicable());
    $fingerprints = new FingerprintCheckInputs(new FrozenClock(new DateTimeImmutable('2026-01-01T12:00:00Z')));

    try {
        $forward = $fingerprints->hash($root, fingerprintDefinition(options: ['include_dev' => true, 'scope' => 'direct']), $provider);
        $reversed = $fingerprints->hash($root, fingerprintDefinition(options: ['scope' => 'direct', 'include_dev' => true]), $provider);
        $different = $fingerprints->hash($root, fingerprintDefinition(options: ['scope' => 'all']), $provider);

        expect($forward->value)->toBe($reversed->value)
            ->and($different->value)->not->toBe($forward->value);
    } finally {
        rmdir($root);
    }
});

it('rejects a fingerprint path that resolves outside the project', function () {
    $root = fingerprintRoot();
    $outside = fingerprintRoot();
    file_put_contents($outside.'/secret.txt', 'secret');
    symlink($outside.'/secret.txt', $root.'/linked.txt');
    $provider = new SyntheticProvider(SampleFinding::partialWithoutFindings(), Applicability::applicable(), ['linked.txt']);
    $fingerprints = new FingerprintCheckInputs(new FrozenClock(new DateTimeImmutable('2026-01-01T12:00:00Z')));

    try {
        expect(fn () => $fingerprints->hash($root, fingerprintDefinition(), $provider))
            ->toThrow(InvalidArgumentException::class, 'inside the project');
    } finally {
        unlink($root.'/linked.txt');
        unlink($outside.'/secret.txt');
        rmdir($root);
        rmdir($outside);
    }
});
