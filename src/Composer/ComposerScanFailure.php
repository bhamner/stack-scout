<?php

declare(strict_types=1);

namespace StackScout\Composer;

use InvalidArgumentException;

final class ComposerScanFailure extends InvalidArgumentException
{
    public function __construct(public readonly string $diagnosticCode, string $message)
    {
        parent::__construct($message);
    }
}
