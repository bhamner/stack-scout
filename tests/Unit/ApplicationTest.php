<?php

declare(strict_types=1);

use StackScout\Application;

it('reports a development version and no health-check commands', function () {
    $application = new Application;

    $commands = array_keys($application->all());

    expect($application->getName())->toBe('Stack Scout')
        ->and($application->getVersion())->toBe('0.0.1-dev')
        ->and($commands)->not->toContain('init')
        ->and($commands)->not->toContain('check')
        ->and($commands)->not->toContain('status');
});
