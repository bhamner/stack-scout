<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use StackScout\Engine\Diagnostic;

final readonly class DeclaredDependencySet
{
    /**
     * @param  list<DeclaredDependency>  $dependencies
     */
    public function __construct(
        public array $dependencies,
        public ?Diagnostic $failure,
    ) {}
}
