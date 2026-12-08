<?php

declare(strict_types=1);

use StackScout\Console\ConsoleFormatterFactory;
use StackScout\Console\ConsoleMarkup;

it('renders semantic styles when decorated', function () {
    $markup = new ConsoleMarkup(ConsoleFormatterFactory::create(true), true);

    $line = $markup->formatLine($markup->tag('brand', 'Stack Scout'));

    expect($line)->toContain("\033[")
        ->and($line)->toContain('Stack Scout');
});

it('omits ansi escapes in plain text mode', function () {
    $markup = new ConsoleMarkup(ConsoleFormatterFactory::create(false), false);

    $line = $markup->formatLine(
        $markup->ecosystemPrefix('[NPM]').' '.$markup->severityBadge('critical').' '.$markup->tag('package', 'lodash'),
    );

    expect($line)->not->toMatch('/\033\[/')
        ->and($line)->toBe('[NPM] critical lodash');
});

it('escapes untrusted content before styling', function () {
    $markup = new ConsoleMarkup(ConsoleFormatterFactory::create(true), true);

    expect($markup->tag('package', '<inject>'))->toBe('<package>\<inject\></package>');
});

it('registers expected semantic style names', function () {
    $formatter = ConsoleFormatterFactory::create(true);

    foreach ([
        'brand', 'npm', 'composer', 'package',
        'severity-critical', 'severity-high', 'severity-medium',
        'success', 'remediation', 'danger', 'warning', 'muted',
        'check-fresh', 'check-cached', 'check-stale', 'check-failed',
    ] as $name) {
        expect($formatter->hasStyle($name))->toBeTrue();
    }
});
