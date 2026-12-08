<?php

declare(strict_types=1);

namespace StackScout\Console\Presentation;

use StackScout\Engine\Report;
use StackScout\Findings\Finding;

final class CountUniqueFindings
{
    /**
     * @param  callable(Finding): bool  $include
     */
    public static function count(Report $report, callable $include): int
    {
        $ids = [];

        foreach ($report->findings as $finding) {
            if (! $include($finding)) {
                continue;
            }

            $ids[$finding->id] = true;
        }

        return count($ids);
    }
}
