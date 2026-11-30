<?php

declare(strict_types=1);

namespace StackScout\Configuration;

enum IncompleteHandling: string
{
    case Warn = 'warn';
    case Fail = 'fail';
}
