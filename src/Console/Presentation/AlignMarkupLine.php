<?php

declare(strict_types=1);

namespace StackScout\Console\Presentation;

final class AlignMarkupLine
{
    public static function pair(string $left, string $right, int $contentWidth, int $continuationIndent = 2): string
    {
        $rightWidth = ConsoleVisibleWidth::measure($right);
        $leftWidth = ConsoleVisibleWidth::measure($left);
        $gap = $contentWidth - $leftWidth - $rightWidth;

        if ($gap >= 1) {
            return $left.str_repeat(' ', $gap).$right;
        }

        if ($right === '') {
            return $left;
        }

        $pad = max(0, $contentWidth - $rightWidth - $continuationIndent);

        return $left."\n".str_repeat(' ', $continuationIndent + $pad).$right;
    }
}
