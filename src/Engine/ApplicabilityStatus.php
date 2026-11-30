<?php

declare(strict_types=1);

namespace StackScout\Engine;

enum ApplicabilityStatus: string
{
    case Applicable = 'applicable';
    case Inapplicable = 'inapplicable';
}
