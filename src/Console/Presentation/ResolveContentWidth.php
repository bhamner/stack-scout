<?php

declare(strict_types=1);

namespace StackScout\Console\Presentation;

use Symfony\Component\Console\Terminal;

final class ResolveContentWidth
{
    private const int DEFAULT = 100;

    private const int MINIMUM = 40;

    public static function fromTerminal(?int $terminalWidth = null): int
    {
        $width = $terminalWidth;

        if ($width === null || $width <= 0) {
            $width = (new Terminal)->getWidth();
        }

        if ($width <= 0) {
            return self::DEFAULT;
        }

        return max(self::MINIMUM, min(self::DEFAULT, $width));
    }
}
