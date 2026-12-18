<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

enum AiPackageKind: string
{
    case Provider = 'provider';
    case MultiProvider = 'multi_provider';
}
