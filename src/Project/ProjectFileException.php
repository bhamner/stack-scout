<?php

declare(strict_types=1);

namespace StackScout\Project;

use RuntimeException;

final class ProjectFileException extends RuntimeException
{
    public function __construct(public readonly string $diagnosticCode, string $message)
    {
        parent::__construct($message);
    }
}
