<?php

declare(strict_types=1);

/**
 * @return array{exit: int, stdout: string, stderr: string}
 */
function runStackScout(string ...$arguments): array
{
    $root = dirname(__DIR__, 2);
    $binary = $root.'/bin/stack-scout';

    $process = proc_open(
        [PHP_BINARY, $binary, ...$arguments],
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes,
        $root,
    );

    expect($process)->toBeResource();

    fclose($pipes[0]);

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);

    fclose($pipes[1]);
    fclose($pipes[2]);

    return [
        'exit' => proc_close($process),
        'stdout' => is_string($stdout) ? $stdout : '',
        'stderr' => is_string($stderr) ? $stderr : '',
    ];
}

it('prints help without advertising health-check commands', function () {
    $result = runStackScout('--no-ansi', '--help');

    expect($result['exit'])->toBe(0)
        ->and($result['stderr'])->toBe('')
        ->and($result['stdout'])->toContain('Usage:')
        ->and($result['stdout'])->toContain('--help')
        ->and($result['stdout'])->not->toContain('init')
        ->and($result['stdout'])->not->toContain('check')
        ->and($result['stdout'])->not->toContain('status');
});

it('identifies itself when invoked without a command', function () {
    $result = runStackScout('--no-ansi');

    expect($result['exit'])->toBe(0)
        ->and($result['stderr'])->toBe('')
        ->and($result['stdout'])->toContain('Stack Scout 0.0.1-dev')
        ->and($result['stdout'])->toContain('Available commands')
        ->and($result['stdout'])->not->toContain('init')
        ->and($result['stdout'])->not->toContain('check')
        ->and($result['stdout'])->not->toContain('status');
});

it('prints the pre-release version', function () {
    $result = runStackScout('--no-ansi', '--version');

    expect($result['exit'])->toBe(0)
        ->and($result['stderr'])->toBe('')
        ->and(trim($result['stdout']))->toBe('Stack Scout 0.0.1-dev');
});
