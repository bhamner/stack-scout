<?php

declare(strict_types=1);

namespace StackScout\Npm;

use InvalidArgumentException;

final class NpmScanFailure extends InvalidArgumentException
{
    public function __construct(public readonly string $diagnosticCode, string $message)
    {
        parent::__construct($message);
    }
}
