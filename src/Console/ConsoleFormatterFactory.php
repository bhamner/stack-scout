<?php

declare(strict_types=1);

namespace StackScout\Console;

use Symfony\Component\Console\Formatter\OutputFormatter;

final class ConsoleFormatterFactory
{
    public static function create(bool $decorated): OutputFormatter
    {
        $formatter = new OutputFormatter($decorated);
        RegisterConsoleStyles::apply($formatter);

        return $formatter;
    }
}
