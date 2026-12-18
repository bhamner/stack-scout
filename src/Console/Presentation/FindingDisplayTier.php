<?php

declare(strict_types=1);

namespace StackScout\Console\Presentation;

enum FindingDisplayTier: string
{
    case Actionable = 'actionable';
    case Prominent = 'prominent';
    case Integration = 'integration';
    case BelowThreshold = 'below_threshold';
}
