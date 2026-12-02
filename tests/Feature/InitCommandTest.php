<?php

declare(strict_types=1);

it('initializes a project from the command line without overwriting configuration', function () {
    $root = sys_get_temp_dir().'/stack-scout-'.bin2hex(random_bytes(4));
    mkdir($root);
    file_put_contents($root.'/composer.json', "{}\n");

    try {
        $created = runStackScout('init', '--project='.$root);
        $yaml = file_get_contents($root.'/stack-scout.yaml');
        $again = runStackScout('init', '--project='.$root);

        expect($created['exit'])->toBe(0)
            ->and($created['stderr'])->toBe('')
            ->and($created['stdout'])->toContain('Wrote stack-scout.yaml')
            ->and($created['stdout'])->toContain('No implemented provider was enabled.')
            ->and($created['stdout'])->not->toContain('check')
            ->and($created['stdout'])->not->toContain('status')
            ->and($yaml)->toBeString()
            ->and($yaml)->toContain('version: 1')
            ->and($yaml)->not->toContain('composer-audit')
            ->and($yaml)->not->toContain('npm-audit')
            ->and($again['exit'])->toBe(3)
            ->and($again['stderr'])->toContain('already exists')
            ->and(file_get_contents($root.'/stack-scout.yaml'))->toBe($yaml);
    } finally {
        unlink($root.'/composer.json');
        unlink($root.'/stack-scout.yaml');
        rmdir($root);
    }
});
