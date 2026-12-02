<?php

declare(strict_types=1);

it('reports configuration and usage errors before doing any work', function () {
    $root = sys_get_temp_dir().'/stack-scout-'.bin2hex(random_bytes(4));
    mkdir($root);

    try {
        $missing = runStackScout('check', '--project='.$root);
        $quiet = runStackScout('check', '--quiet', '--format=json', '--project='.$root);
        $status = runStackScout('status', '--force', '--project='.$root);
        $help = runStackScout('check', '--help', '--no-ansi');
        $statusHelp = runStackScout('status', '--help', '--no-ansi');

        expect($missing['exit'])->toBe(3)
            ->and($missing['stderr'])->toContain('stack-scout.yaml is missing.')
            ->and(is_dir($root.'/.stack-scout'))->toBeFalse()
            ->and($quiet['exit'])->toBe(3)
            ->and($quiet['stderr'])->toContain('JSON output cannot be combined with quiet.')
            ->and($status['exit'])->toBe(3)
            ->and($status['stderr'])->toContain('--force')
            ->and($help['stdout'])->toContain('--offline')
            ->and($help['stdout'])->toContain('--allow-custom')
            ->and($statusHelp['stdout'])->not->toContain('--force')
            ->and($statusHelp['stdout'])->not->toContain('--offline');
    } finally {
        rmdir($root);
    }
});

it('checks an initialized project without enabling an unimplemented provider', function () {
    $root = sys_get_temp_dir().'/stack-scout-'.bin2hex(random_bytes(4));
    mkdir($root);
    file_put_contents($root.'/composer.json', "{}\n");

    try {
        $init = runStackScout('init', '--project='.$root);
        $check = runStackScout('check', '--project='.$root);
        $status = runStackScout('status', '--project='.$root);

        expect($init['exit'])->toBe(0)
            ->and($check['exit'])->toBe(0)
            ->and($check['stdout'])->toContain('No checks are configured.')
            ->and($check['stderr'])->toBe('')
            ->and($status['exit'])->toBe(0)
            ->and(is_dir($root.'/.stack-scout'))->toBeFalse();
    } finally {
        unlink($root.'/composer.json');
        unlink($root.'/stack-scout.yaml');
        rmdir($root);
    }
});
