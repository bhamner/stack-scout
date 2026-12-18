<?php

declare(strict_types=1);

use StackScout\Console\ConsoleFormatterFactory;
use StackScout\Console\ConsoleMarkup;

it('renders semantic styles when decorated', function () {
    $markup = new ConsoleMarkup(ConsoleFormatterFactory::create(true), true);

    $line = $markup->formatLine($markup->heading());

    expect($line)->toContain("\033[")
        ->and($line)->toContain('STACK SCOUT');
});

it('omits ansi escapes in plain text mode', function () {
    $markup = new ConsoleMarkup(ConsoleFormatterFactory::create(false), false);

    $line = $markup->formatLine(
        $markup->ecosystemPrefix('[NPM]').' '.$markup->severityBadge('critical').' '.$markup->tag('package', 'lodash'),
    );

    expect($line)->not->toMatch('/\033\[/')
        ->and($line)->toBe('[NPM] CRITICAL lodash');
});

it('escapes untrusted content before styling', function () {
    $markup = new ConsoleMarkup(ConsoleFormatterFactory::create(true), true);

    expect($markup->tag('package', '<inject>'))->toBe('<package>\<inject\></package>');
});

it('registers expected semantic style names', function () {
    $formatter = ConsoleFormatterFactory::create(true);

    foreach ([
        'brand', 'npm', 'composer', 'openai', 'package', 'section',
        'severity-critical', 'severity-high', 'severity-medium',
        'success', 'danger', 'warning', 'muted', 'check-failed',
    ] as $name) {
        expect($formatter->hasStyle($name))->toBeTrue();
    }
});

it('uses background badges only for critical, high and medium severities', function () {
    $markup = new ConsoleMarkup(ConsoleFormatterFactory::create(true), true);

    expect($markup->severityBadge('critical'))->toContain('severity-critical')
        ->and($markup->severityBadge('low'))->toContain('<muted>')
        ->and($markup->severityBadge('unknown'))->toContain('<muted>');
});
