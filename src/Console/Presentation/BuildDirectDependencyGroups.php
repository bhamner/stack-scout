<?php

declare(strict_types=1);

namespace StackScout\Console\Presentation;

use StackScout\Engine\Report;
use StackScout\Findings\Category;
use StackScout\Findings\Finding;

final class BuildDirectDependencyGroups
{
    public function __construct(
        private readonly ParseFindingIntroducers $introducers = new ParseFindingIntroducers,
        private readonly ResolveDirectIntroducers $resolve = new ResolveDirectIntroducers,
        private readonly EcosystemPresentationLabel $labels = new EcosystemPresentationLabel,
    ) {}

    /**
     * @return list<DirectDependencyGroup>
     */
    public function build(Report $report): array
    {
        /** @var array<string, list<Finding>> $byCheck */
        $byCheck = [];

        foreach ($report->findings as $finding) {
            if ($finding->category !== Category::Vulnerability) {
                continue;
            }

            $byCheck[$finding->checkId][] = $finding;
        }

        $groups = [];

        foreach ($byCheck as $checkId => $findings) {
            $groups = [...$groups, ...$this->buildForCheck($checkId, $findings)];
        }

        usort($groups, function (DirectDependencyGroup $left, DirectDependencyGroup $right): int {
            $bySeverity = $right->sortKey() <=> $left->sortKey();

            if ($bySeverity !== 0) {
                return $bySeverity;
            }

            $byPackage = $left->directPackage <=> $right->directPackage;

            return $byPackage !== 0 ? $byPackage : $left->checkId <=> $right->checkId;
        });

        return $groups;
    }

    /**
     * @param  list<Finding>  $findings
     * @return list<DirectDependencyGroup>
     */
    private function buildForCheck(string $checkId, array $findings): array
    {
        $ecosystem = $findings[0]->resource->ecosystem ?? '';
        $label = $this->labels->forCheck($checkId, $ecosystem);
        $directPackages = [];
        $versions = [];

        foreach ($findings as $finding) {
            if ($finding->resource->direct === true) {
                $directPackages[$finding->resource->name] = true;
            }

            if ($finding->resource->version !== null && $finding->resource->version !== '') {
                $versions[$finding->resource->name] ??= $finding->resource->version;
            }
        }

        /** @var array<string, list<string>> $parentsOf */
        $parentsOf = [];

        foreach ($findings as $finding) {
            $package = $finding->resource->name;

            foreach ($this->introducers->parentsForPackage($package, $findings) as $parent) {
                $parentsOf[$package][$parent] = $parent;
            }
        }

        foreach ($parentsOf as $package => $parents) {
            $parentsOf[$package] = array_values($parents);
        }

        /** @var array<string, array<string, Finding>> $bucket */
        $bucket = [];
        /** @var array<string, array<string, Finding>> $unattributed */
        $unattributed = [];

        foreach ($findings as $finding) {
            $anchors = $this->anchors($finding, $parentsOf, $directPackages);

            if ($anchors === []) {
                $key = $finding->resource->name;
                $unattributed[$key][$finding->id] = $finding;

                continue;
            }

            foreach ($anchors as $anchor) {
                $bucket[$anchor][$finding->id] = $finding;
            }
        }

        $groups = [];

        foreach ($bucket as $anchor => $groupFindings) {
            $groupFindings = array_values($groupFindings);
            $transitive = $this->transitivePackages($anchor, $groupFindings, $checkId, $ecosystem);
            $version = $versions[$anchor] ?? $this->versionFor($anchor, $groupFindings);

            $groups[] = new DirectDependencyGroup(
                $checkId,
                $label,
                $anchor,
                $version,
                $groupFindings,
                $transitive,
                false,
            );
        }

        foreach ($unattributed as $package => $packageFindings) {
            $packageFindings = array_values($packageFindings);
            $first = $packageFindings[0];
            $groups[] = new DirectDependencyGroup(
                $checkId,
                $label,
                $package,
                $first->resource->version,
                $packageFindings,
                [],
                true,
            );
        }

        return $groups;
    }

    /**
     * @param  array<string, list<string>>  $parentsOf
     * @param  array<string, true>  $directPackages
     * @return list<string>
     */
    private function anchors(Finding $finding, array $parentsOf, array $directPackages): array
    {
        $package = $finding->resource->name;

        if ($finding->resource->direct === true) {
            return [$package];
        }

        if ($this->introducers->isDirectDependency($finding->remediation?->summary)) {
            return [$package];
        }

        $introducers = $this->resolve->resolve($package, $parentsOf, $directPackages);

        if ($introducers !== []) {
            return $introducers;
        }

        $immediate = $this->introducers->immediateParents($finding->remediation?->summary);

        if ($immediate !== []) {
            return $immediate;
        }

        return [];
    }

    /**
     * @param  list<Finding>  $findings
     */
    private function versionFor(string $package, array $findings): ?string
    {
        foreach ($findings as $finding) {
            if ($finding->resource->name === $package && $finding->resource->version !== null && $finding->resource->version !== '') {
                return $finding->resource->version;
            }
        }

        return null;
    }

    /**
     * @param  list<Finding>  $findings
     * @return list<PackageVulnerabilityGroup>
     */
    private function transitivePackages(string $anchor, array $findings, string $checkId, string $ecosystem): array
    {
        /** @var array<string, list<Finding>> $packages */
        $packages = [];

        foreach ($findings as $finding) {
            if ($finding->resource->name === $anchor && $finding->resource->direct !== false) {
                continue;
            }

            $key = $finding->resource->name."\0".($finding->resource->version ?? '');
            $packages[$key][] = $finding;
        }

        $groups = [];

        foreach ($packages as $groupFindings) {
            $first = $groupFindings[0];
            $groups[] = new PackageVulnerabilityGroup(
                $checkId,
                $first->resource->name,
                $first->resource->version,
                $ecosystem,
                $groupFindings,
            );
        }

        usort($groups, function (PackageVulnerabilityGroup $left, PackageVulnerabilityGroup $right): int {
            return $right->sortKey() <=> $left->sortKey() ?: $left->package <=> $right->package;
        });

        return $groups;
    }
}
