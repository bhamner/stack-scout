<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use StackScout\Engine\Diagnostic;

final readonly class DotEnvValues
{
    /**
     * @param  array<string, string>  $values
     */
    public function __construct(
        public array $values,
        public ?Diagnostic $failure,
    ) {}
}
