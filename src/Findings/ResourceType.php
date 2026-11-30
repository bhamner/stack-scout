<?php

declare(strict_types=1);

namespace StackScout\Findings;

enum ResourceType: string
{
    case Package = 'package';
    case Model = 'model';
    case Custom = 'custom';
}
