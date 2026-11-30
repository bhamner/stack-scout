<?php

declare(strict_types=1);

namespace StackScout\Findings;

enum ReportState: string
{
    case Fresh = 'fresh';
    case Cached = 'cached';
    case Stale = 'stale';
    case Unavailable = 'unavailable';
    case NotChecked = 'not_checked';
    case Skipped = 'skipped';
}
