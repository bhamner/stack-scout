<?php

declare(strict_types=1);

namespace StackScout\Composer;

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

final class BuildComposerFindings
{
    public function __construct(private readonly SelectCompatibleFix $fixes = new SelectCompatibleFix) {}

    public function build(
        CheckContext $context,
        ComposerAuditOptions $options,
        ComposerInventory $inventory,
        ComposerAuditDocument $document,
        ComposerAuditPolicy $policy,
    ): CheckResult {
        $limitations = [];
        $notes = [];
        $trusted = $document->vulnerabilitiesReported && $policy->vulnerabilitiesEnabled;

        if (! $trusted) {
            $limitations[] = new Diagnostic('audit_disabled', 'Composer vulnerability auditing is disabled or did not return advisories.');
        }

        if ($policy->vulnerabilitiesEnabled && $policy->vulnerabilityIgnores && ! $document->ignoredListed) {
            $limitations[] = new Diagnostic('audit_ignores_omitted', 'Composer is configured to ignore advisories, and this result did not list the ignored advisories.');
        }

        if ($this->ignored($document)) {
            $notes[] = new Diagnostic('audit_ignores_configured', 'Composer ignored one or more advisories. Those advisories are included in this report.');
        }

        if (! $policy->abandonedReported) {
            $limitations[] = new Diagnostic('abandoned_ignored', 'Composer is configured not to report abandoned packages.');
        } elseif ($policy->abandonedIgnores) {
            $limitations[] = new Diagnostic('abandoned_ignores_configured', 'Composer is configured to ignore some abandoned packages, so abandonment coverage is incomplete.');
        }

        if ($document->unreachable !== []) {
            $limitations[] = new Diagnostic('advisory_source_unreachable', 'Composer could not reach every advisory source, so this scan is incomplete.');
        }

        $unresolved = false;
        $platform = false;
        $findings = [];
        $seen = [];

        foreach ($document->advisories as $advisory) {
            if (ComposerPackageName::isPlatform($advisory->package)) {
                $platform = true;

                continue;
            }

            foreach ($this->targets($inventory, $advisory, $unresolved) as $target) {
                if (! $this->included($options, $target, $unresolved)) {
                    continue;
                }

                $finding = $this->vulnerability($context, $inventory, $document, $advisory, $target);
                $seen[$finding->id] = $finding;
            }
        }

        if ($policy->abandonedReported) {
            foreach ($this->abandonedPackages($document, $inventory, $notes) as $abandoned) {
                if (ComposerPackageName::isPlatform($abandoned['package'])) {
                    $platform = true;

                    continue;
                }

                $target = $this->abandonedTarget($inventory, $abandoned['package'], $abandoned['version'], $unresolved);

                if (! $this->included($options, $target, $unresolved)) {
                    continue;
                }

                $finding = $this->abandonedFinding($context, $abandoned['package'], $target, $abandoned['replacement']);
                $seen[$finding->id] = $finding;
            }
        }

        if ($platform) {
            $limitations[] = new Diagnostic('platform_package_ignored', 'Platform packages were omitted from package findings.');
        }

        if ($unresolved) {
            $limitations[] = new Diagnostic('scope_unresolved', 'At least one advisory could not be matched to a locked package and requested scope.');
        }

        $findings = array_values($seen);
        usort($findings, fn (Finding $left, Finding $right): int => $left->id <=> $right->id);

        return $this->result($options, $findings, $limitations, $notes);
    }

    /**
     * @param  array{version: ?string, direct: ?bool, dev: ?bool}  $target
     */
    private function included(ComposerAuditOptions $options, array $target, bool &$unresolved): bool
    {
        if ($options->scope === Scope::Direct && $target['direct'] === false) {
            return false;
        }

        if (! $options->includeDev && $target['dev'] === true) {
            return false;
        }

        if (($options->scope === Scope::Direct && $target['direct'] === null) || (! $options->includeDev && $target['dev'] === null)) {
            $unresolved = true;
        }

        return true;
    }

    /**
     * @return list<array{version: ?string, direct: ?bool, dev: ?bool}>
     */
    private function targets(ComposerInventory $inventory, RawAdvisory $advisory, bool &$unresolved): array
    {
        $versions = $inventory->versions($advisory->package);

        if ($versions === []) {
            $unresolved = true;

            return [['version' => null, 'direct' => null, 'dev' => null]];
        }

        if (count($versions) > 1 && $advisory->affectedVersions !== null) {
            $affected = [];
            $unknown = false;

            foreach ($versions as $package) {
                $isAffected = $this->fixes->isAffected($advisory->affectedVersions, $package->version);

                if ($isAffected === null) {
                    $unknown = true;
                    break;
                }

                if ($isAffected) {
                    $affected[] = $package;
                }
            }

            if ($unknown || $affected === []) {
                $unresolved = true;
            } else {
                $versions = $affected;
            }
        }

        $direct = $inventory->isDirect($advisory->package);
        $targets = [];

        foreach ($versions as $package) {
            $targets[] = ['version' => $package->version, 'direct' => $direct, 'dev' => $package->dev];
        }

        return $targets;
    }

    /**
     * @param  list<Diagnostic>  $notes
     * @return list<array{package: string, replacement: ?string, version: ?string}>
     */
    private function abandonedPackages(ComposerAuditDocument $document, ComposerInventory $inventory, array &$notes): array
    {
        if ($document->abandonedReported) {
            $packages = [];

            foreach ($document->abandoned as $abandoned) {
                $versions = $inventory->versions($abandoned->package);

                if ($versions === []) {
                    $packages[] = [
                        'package' => $abandoned->package,
                        'replacement' => $abandoned->replacement,
                        'version' => null,
                    ];

                    continue;
                }

                foreach ($versions as $version) {
                    $packages[] = [
                        'package' => $abandoned->package,
                        'replacement' => $abandoned->replacement,
                        'version' => $version->version,
                    ];
                }
            }

            return $packages;
        }

        $notes[] = new Diagnostic('abandoned_from_lock', 'This Composer audit result did not include abandonment. Abandoned packages were read from composer.lock.');
        $packages = [];

        foreach ($inventory->packages as $package) {
            if (! $package->abandoned) {
                continue;
            }

            $packages[] = [
                'package' => $package->name,
                'replacement' => $package->replacement,
                'version' => $package->version,
            ];
        }

        return $packages;
    }

    /**
     * @return array{version: ?string, direct: ?bool, dev: ?bool}
     */
    private function abandonedTarget(ComposerInventory $inventory, string $package, ?string $version, bool &$unresolved): array
    {
        $versions = $inventory->versions($package);

        if ($versions === []) {
            $unresolved = true;

            return ['version' => $version, 'direct' => null, 'dev' => null];
        }

        if ($version === null) {
            if (count($versions) > 1) {
                $unresolved = true;
            }

            $version = $versions[0]->version;
        }

        foreach ($versions as $locked) {
            if ($locked->version === $version) {
                return ['version' => $locked->version, 'direct' => $inventory->isDirect($package), 'dev' => $locked->dev];
            }
        }

        $unresolved = true;

        return ['version' => $version, 'direct' => $inventory->isDirect($package), 'dev' => null];
    }

    /**
     * @param  array{version: ?string, direct: ?bool, dev: ?bool}  $target
     */
    private function vulnerability(
        CheckContext $context,
        ComposerInventory $inventory,
        ComposerAuditDocument $document,
        RawAdvisory $advisory,
        array $target,
    ): Finding {
        $related = [];

        foreach ($document->advisories as $candidate) {
            if ($candidate->package === $advisory->package) {
                $related[] = $candidate;
            }
        }

        $ranges = [];
        $named = [];
        $missingRange = false;

        foreach ($related as $candidate) {
            if ($candidate->affectedVersions === null || trim($candidate->affectedVersions) === '') {
                $missingRange = true;
            } else {
                $ranges[] = $candidate->affectedVersions;
            }

            foreach ($candidate->fixedVersions as $version) {
                $named[] = $version;
            }
        }

        $preferred = null;

        if (! $missingRange && $target['version'] !== null) {
            $preferred = $this->fixes->preferred($target['version'], $this->constraints($inventory, $advisory->package, $target['direct']), $ranges, $named);
        }

        [$severity, $sourceSeverity] = $this->severity($advisory->severity);
        $aliases = $this->aliases($advisory);
        $fixed = $this->fixes->outside($advisory->affectedVersions, $advisory->fixedVersions);

        return $this->finding(
            $context,
            Category::Vulnerability,
            $severity,
            $advisory->package,
            $target,
            $advisory->title,
            new Evidence($advisory->advisoryId, $aliases, $sourceSeverity, null, null, $advisory->affectedVersions),
            new Source($advisory->sourceName ?? 'packagist', $this->url($advisory->link) ?? $this->advisoryUrl($advisory->advisoryId)),
            new Remediation($this->summary($target['direct'], $inventory->parents[$advisory->package] ?? [], $advisory->affectedVersions, $preferred), $fixed, $preferred),
            $advisory->advisoryId,
        );
    }

    /**
     * @param  array{version: ?string, direct: ?bool, dev: ?bool}  $target
     */
    private function abandonedFinding(CheckContext $context, string $package, array $target, ?string $replacement): Finding
    {
        $summary = $replacement === null
            ? $package.' is abandoned. Composer did not record a replacement.'
            : $package.' is abandoned. Composer recorded '.$replacement.' as the replacement.';

        return $this->finding(
            $context,
            Category::AbandonedDependency,
            Severity::Info,
            $package,
            $target,
            'Abandoned package '.$package,
            new Evidence,
            new Source('composer', $this->packageUrl($package)),
            new Remediation($summary),
            'abandoned',
        );
    }

    /**
     * @param  array{version: ?string, direct: ?bool, dev: ?bool}  $target
     */
    private function finding(
        CheckContext $context,
        Category $category,
        Severity $severity,
        string $package,
        array $target,
        string $title,
        Evidence $evidence,
        Source $source,
        Remediation $remediation,
        string $rule,
    ): Finding {
        return new Finding(
            Finding::identity($context->definition->id, $rule, $package, $target['version']),
            $context->definition->id,
            $category,
            $severity,
            new Resource(ResourceType::Package, $package, 'composer', $target['version'], $target['direct'], $target['dev']),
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
     * @return list<string>
     */
    private function constraints(ComposerInventory $inventory, string $package, ?bool $direct): array
    {
        $constraints = [];

        if ($direct === true && isset($inventory->rootConstraints[$package])) {
            $constraints[] = $inventory->rootConstraints[$package];
        }

        foreach ($inventory->parentConstraints[$package] ?? [] as $constraint) {
            $constraints[] = $constraint;
        }

        return array_values(array_unique($constraints));
    }

    /**
     * @param  list<string>  $parents
     */
    private function summary(?bool $direct, array $parents, ?string $affected, ?string $preferred): string
    {
        if ($direct === true) {
            $where = 'Direct dependency.';
        } elseif ($direct === false && $parents !== []) {
            $shown = array_slice($parents, 0, 3);
            $where = 'Transitive dependency required by '.implode(', ', $shown).'.';
        } elseif ($direct === false) {
            $where = 'Transitive dependency.';
        } else {
            $where = 'Dependency scope was not established.';
        }

        $range = $affected === null || trim($affected) === ''
            ? 'Affected versions were not reported.'
            : 'Affected versions: '.$affected.'.';
        $fix = $preferred === null
            ? 'A compatible fixed version was not verified.'
            : 'Verified compatible release: '.$preferred.'.';

        return $where.' '.$range.' '.$fix;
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
            'medium' => Severity::Medium,
            'low' => Severity::Low,
            default => Severity::Unknown,
        };

        return [$severity, $source];
    }

    /**
     * @return list<string>
     */
    private function aliases(RawAdvisory $advisory): array
    {
        $aliases = [];

        if ($advisory->cve !== null && $advisory->cve !== $advisory->advisoryId && ! str_contains($advisory->cve, ':')) {
            $aliases[] = $advisory->cve;
        }

        foreach ($advisory->aliases as $alias) {
            if ($alias !== $advisory->advisoryId && $alias !== $advisory->cve && ! str_contains($alias, ':')) {
                $aliases[] = $alias;
            }
        }

        $aliases = array_values(array_unique($aliases));
        sort($aliases);

        return $aliases;
    }

    private function ignored(ComposerAuditDocument $document): bool
    {
        foreach ($document->advisories as $advisory) {
            if ($advisory->ignored) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<Finding>  $findings
     * @param  list<Diagnostic>  $limitations
     * @param  list<Diagnostic>  $notes
     */
    private function result(ComposerAuditOptions $options, array $findings, array $limitations, array $notes): CheckResult
    {
        if ($limitations === []) {
            $completeness = Completeness::Complete;
            $complete = true;
        } elseif ($findings === [] && count($limitations) === 1 && $limitations[0]->code === 'audit_disabled') {
            $completeness = Completeness::Unavailable;
            $complete = false;
        } else {
            $completeness = Completeness::Partial;
            $complete = false;
        }

        return new CheckResult(
            $completeness,
            $findings,
            new Coverage($options->scope, $options->includeDev, $complete),
            $this->diagnostics($limitations, $notes),
            new Source('composer-audit'),
        );
    }

    /**
     * @param  list<Diagnostic>  $limitations
     * @param  list<Diagnostic>  $notes
     * @return list<Diagnostic>
     */
    private function diagnostics(array $limitations, array $notes): array
    {
        $diagnostics = [];

        foreach ([...$limitations, ...$notes] as $diagnostic) {
            $diagnostics[$diagnostic->code] = $diagnostic;
        }

        return array_values($diagnostics);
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
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $advisoryId) !== 1) {
            return null;
        }

        return 'https://packagist.org/security-advisories/'.$advisoryId;
    }

    private function packageUrl(string $package): ?string
    {
        if (! ComposerPackageName::isPackage($package)) {
            return null;
        }

        return 'https://packagist.org/packages/'.$package;
    }
}
