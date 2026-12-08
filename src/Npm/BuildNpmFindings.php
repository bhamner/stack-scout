<?php

declare(strict_types=1);

namespace StackScout\Npm;

use StackScout\Engine\CheckContext;
use StackScout\Engine\CheckResult;
use StackScout\Engine\Completeness;
use StackScout\Engine\Coverage;
use StackScout\Engine\Diagnostic;
use StackScout\Engine\Scope;
use StackScout\Findings\Category;
use StackScout\Findings\Evidence;
use StackScout\Findings\Finding;
use StackScout\Findings\Remediation;
use StackScout\Findings\ReportState;
use StackScout\Findings\Resource;
use StackScout\Findings\ResourceType;
use StackScout\Findings\Severity;
use StackScout\Findings\Source;

final class BuildNpmFindings
{
    public function __construct(private readonly SelectNpmFix $fixes = new SelectNpmFix) {}

    public function build(CheckContext $context, NpmAuditOptions $options, NpmInventory $inventory, NpmAuditDocument $document): CheckResult
    {
        $limitations = [];
        $unresolved = false;
        $seen = [];
        $advisoryPackages = [];

        foreach ($document->advisories as $advisory) {
            $advisoryPackages[$advisory->package] = true;
        }

        foreach ($document->chains as $chain) {
            if (! isset($advisoryPackages[$chain->through])) {
                $unresolved = true;
            }
        }

        foreach ($document->advisories as $advisory) {
            foreach ($this->targets($inventory, $advisory, $unresolved) as $target) {
                if (! $this->included($options, $target, $unresolved)) {
                    continue;
                }

                $finding = $this->vulnerability($context, $document, $advisory, $target, $document->chains);
                $seen[$finding->id] ??= $finding;
            }
        }

        foreach ($inventory->packages() as $package) {
            if ($package->deprecated === null || ! $this->included($options, $package, $unresolved)) {
                continue;
            }

            $finding = $this->deprecated($context, $package);
            $seen[$finding->id] ??= $finding;
        }

        if ($unresolved) {
            $limitations[] = new Diagnostic('scope_unresolved', 'At least one npm advisory could not be matched to a locked package version and requested scope.');
        }

        $findings = array_values($seen);
        usort($findings, fn (Finding $left, Finding $right): int => $left->id <=> $right->id);

        return $this->result($options, $findings, $limitations);
    }

    /**
     * @return list<LockedNpmPackage>
     */
    private function targets(NpmInventory $inventory, RawNpmAdvisory $advisory, bool &$unresolved): array
    {
        $matched = [];

        foreach ($advisory->nodes as $node) {
            $located = $inventory->locate($node);

            if ($located === null || $located->name !== $advisory->package) {
                $unresolved = true;

                continue;
            }

            $matched[$located->version] = $located;
        }

        if ($matched === []) {
            $unresolved = true;

            return [];
        }

        if (count($matched) > 1 && $advisory->affectedVersions !== null) {
            $affected = [];
            $unknown = false;

            foreach ($matched as $package) {
                $isAffected = $this->fixes->isAffected($advisory->affectedVersions, $package->version);

                if ($isAffected === null) {
                    $unknown = true;
                    break;
                }

                if ($isAffected) {
                    $affected[$package->version] = $package;
                }
            }

            if ($unknown || $affected === []) {
                $unresolved = true;
            } else {
                $matched = $affected;
            }
        }

        return array_values($matched);
    }

    private function included(NpmAuditOptions $options, LockedNpmPackage $package, bool &$unresolved): bool
    {
        if ($options->scope === Scope::Direct && $package->direct === false) {
            return false;
        }

        if (! $options->includeDev && $package->dev) {
            return false;
        }

        if ($options->scope === Scope::Direct && $package->direct === null) {
            $unresolved = true;
        }

        return true;
    }

    /**
     * @param  list<NpmDependencyChain>  $chains
     */
    private function vulnerability(CheckContext $context, NpmAuditDocument $document, RawNpmAdvisory $advisory, LockedNpmPackage $target, array $chains): Finding
    {
        $ranges = [];
        $named = [];
        $missingRange = false;

        foreach ($document->advisories as $candidate) {
            if ($candidate->package !== $advisory->package) {
                continue;
            }

            if ($candidate->affectedVersions === null || trim($candidate->affectedVersions) === '') {
                $missingRange = true;
            } else {
                $ranges[] = $candidate->affectedVersions;
            }

            if ($candidate->fix->name === $advisory->package && $candidate->fix->version !== null) {
                $named[] = $candidate->fix->version;
            }
        }

        $breaking = $advisory->fix->name === $advisory->package && $advisory->fix->semverMajor === true;
        $preferred = null;

        if ($target->constraintsEstablished && ! $missingRange) {
            $preferred = $this->fixes->preferred($target->version, $target->constraints, $ranges, $named, $breaking);
        }

        [$severity, $sourceSeverity] = $this->severity($advisory->severity);
        $fixed = $advisory->fix->name === $advisory->package
            ? $this->fixes->outside($advisory->affectedVersions, $advisory->fix->version === null ? [] : [$advisory->fix->version])
            : [];

        return $this->finding(
            $context,
            Category::Vulnerability,
            $severity,
            $target,
            $advisory->title,
            new Evidence($advisory->advisoryId, $this->aliases($advisory), $sourceSeverity, $advisory->score, $advisory->vector, $advisory->affectedVersions),
            new Source('npm', $this->url($advisory->url) ?? $this->advisoryUrl($advisory->advisoryId)),
            new Remediation($this->summary($target, $advisory, $preferred, $chains), $fixed, $preferred),
            $advisory->advisoryId,
        );
    }

    private function deprecated(CheckContext $context, LockedNpmPackage $package): Finding
    {
        $message = $package->deprecated ?? '';

        if (strlen($message) > 180) {
            $message = substr($message, 0, 177).'...';
        }

        if (! str_ends_with($message, '.')) {
            $message .= '.';
        }

        return $this->finding(
            $context,
            Category::AbandonedDependency,
            Severity::Info,
            $package,
            'Deprecated package '.$package->name,
            new Evidence,
            new Source('npm', $this->packageUrl($package->name)),
            new Remediation($package->name.' is deprecated. npm recorded: '.$message),
            'deprecated',
        );
    }

    private function finding(
        CheckContext $context,
        Category $category,
        Severity $severity,
        LockedNpmPackage $package,
        string $title,
        Evidence $evidence,
        Source $source,
        Remediation $remediation,
        string $rule,
    ): Finding {
        return new Finding(
            Finding::identity($context->definition->id, $rule, $package->name, $package->version),
            $context->definition->id,
            $category,
            $severity,
            new Resource(ResourceType::Package, $package->name, 'npm', $package->version, $package->direct, $package->dev),
            $title,
            $evidence,
            $source,
            $remediation,
            null,
            $context->now,
            null,
            ReportState::Fresh,
        );
    }

    /**
     * @param  list<NpmDependencyChain>  $chains
     */
    private function summary(LockedNpmPackage $target, RawNpmAdvisory $advisory, ?string $preferred, array $chains): string
    {
        if ($target->direct === true) {
            $where = 'Direct dependency.';
        } elseif ($target->direct === false && $target->parents !== []) {
            $where = 'Transitive dependency required by '.implode(', ', array_slice($target->parents, 0, 3)).'.';
        } elseif ($target->direct === false) {
            $where = 'Transitive dependency.';
        } else {
            $where = 'Dependency scope was not established.';
        }

        $range = $advisory->affectedVersions === null || trim($advisory->affectedVersions) === ''
            ? 'Affected versions were not reported.'
            : 'Affected versions: '.$advisory->affectedVersions.'.';

        $chain = $this->chainSummary($advisory, $chains);

        return $where.' '.$range.' '.$this->fixSummary($advisory, $preferred).'.'.($chain === '' ? '' : ' '.$chain);
    }

    /**
     * @param  list<NpmDependencyChain>  $chains
     */
    private function chainSummary(RawNpmAdvisory $advisory, array $chains): string
    {
        $notes = [];

        foreach ($chains as $chain) {
            if ($chain->through !== $advisory->package) {
                continue;
            }

            $notes[$chain->dependent] = $this->chainNote($chain);
        }

        if ($notes === []) {
            return '';
        }

        ksort($notes);

        return 'Dependency chain: '.implode(' ', array_slice(array_values($notes), 0, 3));
    }

    private function chainNote(NpmDependencyChain $chain): string
    {
        $note = $chain->dependent.' depends on '.$chain->through.'.';

        if ($chain->fix->name === $chain->dependent && $chain->fix->version !== null) {
            if ($chain->fix->semverMajor === true) {
                return $note.' npm reports a breaking upgrade of '.$chain->dependent.' to '.$chain->fix->version.'.';
            }

            return $note.' npm reports updating '.$chain->dependent.' to '.$chain->fix->version.'.';
        }

        if ($chain->fix->present && ! $chain->fix->available) {
            return $note.' npm does not report a fix for '.$chain->dependent.'.';
        }

        return $note.' A chain remediation was not verified.';
    }

    private function fixSummary(RawNpmAdvisory $advisory, ?string $preferred): string
    {
        if ($preferred !== null) {
            return 'Verified compatible release: '.$preferred;
        }

        if ($advisory->fix->present && ! $advisory->fix->available) {
            return 'No fix is available';
        }

        if ($advisory->fix->semverMajor === true && $advisory->fix->version !== null && $advisory->fix->name === $advisory->package) {
            return 'npm reports a breaking upgrade to '.$advisory->fix->version.'. A compatible fixed version was not verified';
        }

        if ($advisory->fix->name !== null && $advisory->fix->name !== $advisory->package && $advisory->fix->version !== null) {
            $action = $advisory->fix->semverMajor === true
                ? 'npm reports a breaking upgrade of '.$advisory->fix->name.' to '.$advisory->fix->version
                : 'npm reports updating '.$advisory->fix->name.' to '.$advisory->fix->version;

            return $action.'. A compatible fixed version was not verified';
        }

        return 'A compatible fixed version was not verified';
    }

    /**
     * @return array{0: Severity, 1: ?string}
     */
    private function severity(?string $value): array
    {
        if ($value === null || trim($value) === '') {
            return [Severity::Unknown, null];
        }

        $source = trim($value);
        $severity = match (strtolower($source)) {
            'critical' => Severity::Critical,
            'high' => Severity::High,
            'moderate', 'medium' => Severity::Medium,
            'low' => Severity::Low,
            'info' => Severity::Info,
            default => Severity::Unknown,
        };

        return [$severity, $source];
    }

    /**
     * @return list<string>
     */
    private function aliases(RawNpmAdvisory $advisory): array
    {
        $aliases = [];

        foreach ($advisory->aliases as $alias) {
            if ($alias !== $advisory->advisoryId && ! str_contains($alias, ':')) {
                $aliases[] = $alias;
            }
        }

        $aliases = array_values(array_unique($aliases));
        sort($aliases);

        return $aliases;
    }

    /**
     * @param  list<Finding>  $findings
     * @param  list<Diagnostic>  $limitations
     */
    private function result(NpmAuditOptions $options, array $findings, array $limitations): CheckResult
    {
        $complete = $limitations === [];

        return new CheckResult(
            $complete ? Completeness::Complete : Completeness::Partial,
            $findings,
            new Coverage($options->scope, $options->includeDev, $complete),
            $limitations,
            new Source('npm-audit'),
        );
    }

    private function url(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        $url = trim($url);

        if (preg_match('#^https?://#', $url) !== 1 || preg_match('/\s/', $url) === 1) {
            return null;
        }

        return $url;
    }

    private function advisoryUrl(string $advisoryId): ?string
    {
        if (preg_match('/^GHSA-[A-Za-z0-9-]+$/', $advisoryId) === 1) {
            return 'https://github.com/advisories/'.$advisoryId;
        }

        if (preg_match('/^[0-9]+$/', $advisoryId) === 1) {
            return 'https://www.npmjs.com/advisories/'.$advisoryId;
        }

        return null;
    }

    private function packageUrl(string $package): ?string
    {
        if (! NpmPackageName::isPackage($package)) {
            return null;
        }

        return 'https://www.npmjs.com/package/'.$package;
    }
}
