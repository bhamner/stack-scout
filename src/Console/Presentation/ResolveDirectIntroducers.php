<?php

declare(strict_types=1);

namespace StackScout\Console\Presentation;

final class ResolveDirectIntroducers
{
    /**
     * @param  array<string, list<string>>  $parentsOf
     * @param  array<string, true>  $directPackages
     * @return list<string>
     */
    public function resolve(string $package, array $parentsOf, array $directPackages): array
    {
        /** @var array<string, list<string>> $memo */
        $memo = [];
        /** @var array<string, true> $visiting */
        $visiting = [];

        return $this->walk($package, $parentsOf, $directPackages, $memo, $visiting);
    }

    /**
     * @param  array<string, list<string>>  $parentsOf
     * @param  array<string, true>  $directPackages
     * @param  array<string, list<string>>  $memo
     * @param  array<string, true>  $visiting
     * @return list<string>
     */
    private function walk(
        string $package,
        array $parentsOf,
        array $directPackages,
        array &$memo,
        array &$visiting,
    ): array {
        if (array_key_exists($package, $memo)) {
            return $memo[$package];
        }

        if (isset($visiting[$package])) {
            return [];
        }

        if (isset($directPackages[$package])) {
            return $memo[$package] = [$package];
        }

        if (! isset($parentsOf[$package])) {
            return $memo[$package] = [];
        }

        $visiting[$package] = true;
        $introducers = [];

        foreach ($parentsOf[$package] as $parent) {
            foreach ($this->walk($parent, $parentsOf, $directPackages, $memo, $visiting) as $direct) {
                $introducers[$direct] = $direct;
            }
        }

        unset($visiting[$package]);

        return $memo[$package] = array_values($introducers);
    }
}
