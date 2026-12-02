<?php

declare(strict_types=1);

namespace StackScout\Engine;

final readonly class CacheLoad
{
    /**
     * @param  list<Diagnostic>  $diagnostics
     */
    public function __construct(
        public ?CheckRecord $record,
        public array $diagnostics,
    ) {}
}
