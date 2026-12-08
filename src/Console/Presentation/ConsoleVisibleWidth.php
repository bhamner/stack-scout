<?php

declare(strict_types=1);

namespace StackScout\Console\Presentation;

use Symfony\Component\Console\Helper\Helper;

final class ConsoleVisibleWidth
{
    public static function measure(string $markup): int
    {
        $plain = preg_replace('/<[^>]+>/', '', $markup) ?? $markup;
        $plain = str_replace(['\\<', '\\>'], ['<', '>'], $plain);

        return Helper::width($plain);
    }
}
