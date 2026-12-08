<?php

declare(strict_types=1);

namespace StackScout\Npm;

final class NpmInventory
{
    /**
     * @var array<string, LockedNpmPackage>
     */
    private array $byIdentity = [];

    /**
     * @var array<string, string>
     */
    private array $paths = [];

    /**
     * @param  list<LockedNpmPackage>  $packages
     * @param  array<string, string>  $paths
     */
    public function __construct(array $packages, array $paths)
    {
        foreach ($packages as $package) {
            $this->byIdentity[$package->name."\0".$package->version] = $package;
        }

        $this->paths = $paths;
    }

    /**
     * @return list<LockedNpmPackage>
     */
    public function packages(): array
    {
        $packages = array_values($this->byIdentity);
        usort($packages, function (LockedNpmPackage $left, LockedNpmPackage $right): int {
            $byName = $left->name <=> $right->name;

            return $byName === 0 ? $left->version <=> $right->version : $byName;
        });

        return $packages;
    }

    public function locate(string $path): ?LockedNpmPackage
    {
        $identity = $this->paths[$path] ?? null;

        if ($identity === null) {
            return null;
        }

        return $this->byIdentity[$identity] ?? null;
    }
}
