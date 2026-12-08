<?php

declare(strict_types=1);

namespace StackScout\Npm;

final readonly class LockedNpmPackage
{
    /**
     * @param  list<string>  $parents
     * @param  list<string>  $constraints
     */
    public function __construct(
        public string $name,
        public string $version,
        public bool $dev,
        public ?bool $direct,
        public ?string $deprecated,
        public array $parents,
        public array $constraints,
        public bool $constraintsEstablished,
    ) {}
}
