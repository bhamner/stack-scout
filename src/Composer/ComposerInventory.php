<?php

declare(strict_types=1);

namespace StackScout\Composer;

final readonly class ComposerInventory
{
    /**
     * @var array<string, list<LockedPackage>>
     */
    public array $byName;

    /**
     * @param  list<LockedPackage>  $packages
     * @param  list<string>  $direct
     * @param  array<string, list<string>>  $parents
     * @param  array<string, list<string>>  $parentConstraints
     * @param  array<string, string>  $rootConstraints
     */
    public function __construct(
        public array $packages,
        public array $direct,
        public array $parents,
        public array $parentConstraints,
        public array $rootConstraints,
    ) {
        $byName = [];

        foreach ($packages as $package) {
            $byName[$package->name][] = $package;
        }

        $this->byName = $byName;
    }

    /**
     * @return list<LockedPackage>
     */
    public function versions(string $name): array
    {
        return $this->byName[$name] ?? [];
    }

    public function isDirect(string $name): ?bool
    {
        if ($this->versions($name) === []) {
            return null;
        }

        return in_array($name, $this->direct, true);
    }
}
