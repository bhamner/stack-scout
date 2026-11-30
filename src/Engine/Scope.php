<?php

declare(strict_types=1);

namespace StackScout\Engine;

enum Scope: string
{
    case All = 'all';
    case Direct = 'direct';
}
