<?php

declare(strict_types=1);

namespace StackScout\Composer;

use InvalidArgumentException;

final class ComposerScanFailure extends InvalidArgumentException
{
    public function __construct(
        public readonly string $diagnosticCode,
        string $message,
        public readonly ?string $detail = null,
    ) {
        parent::__construct($message);
    }
}
