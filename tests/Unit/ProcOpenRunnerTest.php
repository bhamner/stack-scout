<?php

declare(strict_types=1);

use StackScout\Process\ProcOpenRunner;

it('runs a command without a shell and reports a missing executable', function () {
    $runner = new ProcOpenRunner;
    $root = sys_get_temp_dir();
    $result = $runner->run([PHP_BINARY, '-r', 'fwrite(STDOUT, "ok"); fwrite(STDERR, "err");'], $root, 5);
    $missing = $runner->run(['/nonexistent/stack-scout-composer'], $root, 5);

    expect($result->exitCode)->toBe(0)
        ->and($result->stdout)->toBe('ok')
        ->and($result->stderr)->toBe('err')
        ->and($result->timedOut)->toBeFalse()
        ->and($result->notFound)->toBeFalse()
        ->and($missing->notFound)->toBeTrue();
});

it('stops a command that exceeds its deadline', function () {
    $result = (new ProcOpenRunner)->run([PHP_BINARY, '-r', 'sleep(30);'], sys_get_temp_dir(), 1);

    expect($result->timedOut)->toBeTrue();
});
