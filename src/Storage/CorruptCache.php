<?php

declare(strict_types=1);

namespace StackScout\Storage;

use RuntimeException;

final class CorruptCache extends RuntimeException
{
    public function __construct(public readonly string $diagnosticCode, string $message)
    {
        parent::__construct($message);
    }
}
