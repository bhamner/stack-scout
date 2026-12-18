<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

enum AiPackageOrigin: string
{
    case Official = 'official';
    case Community = 'community';
}
