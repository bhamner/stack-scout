<?php

declare(strict_types=1);

namespace StackScout\Console\Presentation;

use StackScout\Findings\Finding;

final class ParseFindingIntroducers
{
    public function isDirectDependency(?string $summary): bool
    {
        return $summary !== null && str_starts_with($summary, 'Direct dependency.');
    }

    /**
     * @return list<string>
     */
    public function immediateParents(?string $summary): array
    {
        if ($summary === null) {
            return [];
        }

        if (preg_match('/^Transitive dependency required by ([^.]+)\./', $summary, $matches) !== 1) {
            return [];
        }

        $parents = [];

        foreach (explode(',', $matches[1]) as $parent) {
            $parent = trim($parent);

            if ($parent !== '') {
                $parents[$parent] = $parent;
            }
        }

        return array_values($parents);
    }

    /**
     * @param  iterable<Finding>  $findings
     * @return list<string>
     */
    public function parentsForPackage(string $package, iterable $findings): array
    {
        $parents = [];

        foreach ($findings as $finding) {
            if ($finding->resource->name !== $package) {
                continue;
            }

            foreach ($this->immediateParents($finding->remediation?->summary) as $parent) {
                $parents[$parent] = $parent;
            }
        }

        return array_values($parents);
    }
}
