<?php

declare(strict_types=1);

namespace StackScout;

use Symfony\Component\Console\Application as ConsoleApplication;

final class Application extends ConsoleApplication
{
    public const VERSION = '0.0.1-dev';

    public function __construct()
    {
        parent::__construct('Stack Scout', self::VERSION);
    }
}
