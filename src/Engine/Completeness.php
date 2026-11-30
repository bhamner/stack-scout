<?php

declare(strict_types=1);

namespace StackScout\Engine;

enum Completeness: string
{
    case Complete = 'complete';
    case Partial = 'partial';
    case Unavailable = 'unavailable';
}
