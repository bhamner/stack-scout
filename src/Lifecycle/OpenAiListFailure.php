<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use RuntimeException;

final class OpenAiListFailure extends RuntimeException
{
    public function __construct(public readonly string $diagnosticCode, string $message)
    {
        parent::__construct($message);
    }
}
