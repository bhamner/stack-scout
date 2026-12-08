<?php

declare(strict_types=1);

namespace StackScout\Console;

use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Formatter\OutputFormatterStyle;

final class RegisterConsoleStyles
{
    public static function apply(OutputFormatter $formatter): void
    {
        $formatter->setStyle('brand', new OutputFormatterStyle('#38bdf8', null, ['bold']));
        $formatter->setStyle('npm', new OutputFormatterStyle('#38bdf8', null, ['bold']));
        $formatter->setStyle('composer', new OutputFormatterStyle('#c084fc', null, ['bold']));
        $formatter->setStyle('package', new OutputFormatterStyle(null, null, ['bold']));
        $formatter->setStyle('severity-critical', new OutputFormatterStyle('#ffffff', '#f87171', ['bold']));
        $formatter->setStyle('severity-high', new OutputFormatterStyle('#ffffff', '#fb923c', ['bold']));
        $formatter->setStyle('severity-medium', new OutputFormatterStyle('#1f2937', '#facc15', ['bold']));
        $formatter->setStyle('severity-low', new OutputFormatterStyle('#ffffff', '#6b7280', ['bold']));
        $formatter->setStyle('severity-info', new OutputFormatterStyle('#ffffff', '#6b7280', ['bold']));
        $formatter->setStyle('severity-unknown', new OutputFormatterStyle('#ffffff', '#6b7280', ['bold']));
        $formatter->setStyle('success', new OutputFormatterStyle('#4ade80'));
        $formatter->setStyle('remediation', new OutputFormatterStyle('#4ade80', null, ['bold']));
        $formatter->setStyle('danger', new OutputFormatterStyle('#f87171'));
        $formatter->setStyle('warning', new OutputFormatterStyle('#facc15'));
        $formatter->setStyle('muted', new OutputFormatterStyle('#9ca3af'));
        $formatter->setStyle('check-fresh', new OutputFormatterStyle('#4ade80', null, ['bold']));
        $formatter->setStyle('check-cached', new OutputFormatterStyle('#38bdf8'));
        $formatter->setStyle('check-stale', new OutputFormatterStyle('#facc15'));
        $formatter->setStyle('check-failed', new OutputFormatterStyle('#f87171', null, ['bold']));
    }
}
