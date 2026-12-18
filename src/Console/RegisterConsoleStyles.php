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
        $formatter->setStyle('npm', new OutputFormatterStyle('#38bdf8'));
        $formatter->setStyle('composer', new OutputFormatterStyle('#c084fc'));
        $formatter->setStyle('openai', new OutputFormatterStyle('#34d399'));
        $formatter->setStyle('package', new OutputFormatterStyle(null, null, ['bold']));
        $formatter->setStyle('section', new OutputFormatterStyle('#9ca3af', null, ['bold']));
        $formatter->setStyle('severity-critical', new OutputFormatterStyle('#ffffff', '#f87171', ['bold']));
        $formatter->setStyle('severity-high', new OutputFormatterStyle('#ffffff', '#fb923c', ['bold']));
        $formatter->setStyle('severity-medium', new OutputFormatterStyle('#1f2937', '#facc15', ['bold']));
        $formatter->setStyle('success', new OutputFormatterStyle('#4ade80'));
        $formatter->setStyle('danger', new OutputFormatterStyle('#f87171'));
        $formatter->setStyle('warning', new OutputFormatterStyle('#facc15'));
        $formatter->setStyle('muted', new OutputFormatterStyle('#9ca3af'));
        $formatter->setStyle('check-failed', new OutputFormatterStyle('#f87171', null, ['bold']));
    }
}
