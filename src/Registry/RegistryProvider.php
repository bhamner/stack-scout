<?php

declare(strict_types=1);

namespace StackScout\Registry;

final readonly class RegistryProvider
{
    /**
     * @param  list<string>  $modelVariables
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $modelVariables,
        public string $modelExample,
    ) {}
}
