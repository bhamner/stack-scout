<?php

declare(strict_types=1);

it('initializes a project from the command line without overwriting configuration', function () {
    $root = sys_get_temp_dir().'/stack-scout-'.bin2hex(random_bytes(4));
    mkdir($root);

    try {
        $created = runStackScout('init', '--project='.$root);
        $yaml = file_get_contents($root.'/stack-scout.yaml');
        $again = runStackScout('init', '--project='.$root);

        expect($created['exit'])->toBe(0)
            ->and($created['stderr'])->toBe('')
            ->and($created['stdout'])->toContain('Wrote stack-scout.yaml')
            ->and($created['stdout'])->toContain('No Composer or npm manifest was found.')
            ->and($created['stdout'])->toContain('No implemented provider was enabled.')
            ->and($created['stdout'])->not->toContain('check')
            ->and($created['stdout'])->not->toContain('status')
            ->and($yaml)->toBeString()
            ->and($yaml)->toContain('version: 1')
            ->and($yaml)->not->toContain('composer-audit')
            ->and($yaml)->not->toContain('npm-audit')
            ->and($yaml)->not->toContain('model-lifecycle')
            ->and($again['exit'])->toBe(3)
            ->and($again['stderr'])->toContain('already exists')
            ->and(file_get_contents($root.'/stack-scout.yaml'))->toBe($yaml);
    } finally {
        unlink($root.'/stack-scout.yaml');
        rmdir($root);
    }
});

it('enables the composer provider without overwriting an existing configuration', function () {
    $root = sys_get_temp_dir().'/stack-scout-'.bin2hex(random_bytes(4));
    mkdir($root);
    file_put_contents($root.'/composer.json', "{}\n");
    file_put_contents($root.'/composer.lock', "{}\n");

    try {
        $created = runStackScout('init', '--project='.$root);
        $yaml = (string) file_get_contents($root.'/stack-scout.yaml');

        expect($created['exit'])->toBe(0)
            ->and($created['stdout'])->toContain('Enabled security.composer')
            ->and($created['stdout'])->toContain('.stack-scout/')
            ->and($yaml)->toContain('provider: composer-audit')
            ->and($yaml)->toContain('interval: 1d')
            ->and($yaml)->toContain('composer.lock')
            ->and($yaml)->toContain('scope: all')
            ->and($yaml)->toContain('include_dev: true')
            ->and($yaml)->not->toContain('npm-audit')
            ->and($yaml)->toContain('provider: model-lifecycle')
            ->and($created['stdout'])->toContain('lifecycle.models');
    } finally {
        removeScout($root);
    }
});

it('enables the npm provider for an npm project and both providers when both ecosystems are present', function () {
    $npm = sys_get_temp_dir().'/stack-scout-'.bin2hex(random_bytes(4));
    $both = sys_get_temp_dir().'/stack-scout-'.bin2hex(random_bytes(4));
    mkdir($npm);
    mkdir($both);
    file_put_contents($npm.'/package.json', "{}\n");
    file_put_contents($npm.'/package-lock.json', "{}\n");
    file_put_contents($both.'/composer.json', "{}\n");
    file_put_contents($both.'/package.json', "{}\n");

    try {
        $npmInit = runStackScout('init', '--project='.$npm);
        $npmYaml = (string) file_get_contents($npm.'/stack-scout.yaml');
        $bothInit = runStackScout('init', '--project='.$both);
        $bothYaml = (string) file_get_contents($both.'/stack-scout.yaml');

        expect($npmInit['exit'])->toBe(0)
            ->and($npmInit['stdout'])->toContain('Enabled security.npm')
            ->and($npmYaml)->toContain('provider: npm-audit')
            ->and($npmYaml)->toContain('interval: 1d')
            ->and($npmYaml)->toContain('package-lock.json')
            ->and($npmYaml)->toContain('npm-shrinkwrap.json')
            ->and($npmYaml)->toContain('scope: all')
            ->and($npmYaml)->toContain('include_dev: true')
            ->and($npmYaml)->not->toContain('composer-audit')
            ->and($npmYaml)->toContain('provider: model-lifecycle')
            ->and($bothInit['stdout'])->toContain('Enabled security.composer, security.npm')
            ->and($bothYaml)->toContain('provider: model-lifecycle')
            ->and($bothYaml)->toContain('composer-audit')
            ->and($bothYaml)->toContain('npm-audit');
    } finally {
        removeScout($npm);
        removeScout($both);
    }
});
