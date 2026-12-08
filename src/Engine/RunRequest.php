<?php

declare(strict_types=1);

namespace StackScout\Engine;

final readonly class RunRequest
{
    /**
     * @param  list<string>  $only
     */
    public function __construct(
        public bool $execute,
        public bool $force,
        public bool $offline,
        public bool $ci,
        public bool $allowCustom,
        public array $only,
        public bool $verbose = false,
    ) {}
}
