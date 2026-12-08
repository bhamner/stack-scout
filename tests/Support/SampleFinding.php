<?php

declare(strict_types=1);

namespace Tests\Support;

use DateTimeImmutable;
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

final class SampleFinding
{
    public static function make(
        string $checkId = 'security.composer',
        string $rule = 'EXAMPLE-001',
        string $version = '1.2.0',
        Severity $severity = Severity::Critical,
        ?string $sourceSeverity = null,
        ?DateTimeImmutable $firstSeenAt = null,
        string $package = 'example/http-client',
        Category $category = Category::Vulnerability,
        ?Remediation $remediation = null,
        ?string $sourceUrl = null,
        ReportState $freshness = ReportState::Fresh,
        ?bool $direct = true,
        string $ecosystem = 'composer',
    ): Finding {
        $resource = new Resource(ResourceType::Package, $package, $ecosystem, $version, $direct, false);
        $remediation ??= new Remediation('Direct dependency. Affected versions were not reported. Verified compatible release: 1.2.3.', ['1.2.3'], '1.2.3');

        return new Finding(
            Finding::identity($checkId, $rule, $resource->name, $resource->version),
            $checkId,
            $category,
            $severity,
            $resource,
            'Example vulnerable dependency',
            new Evidence($rule, [], $sourceSeverity),
            new Source('example-source', $sourceUrl),
            $remediation,
            $firstSeenAt ?? new DateTimeImmutable('2026-01-01T12:00:00Z'),
            new DateTimeImmutable('2026-01-01T12:00:00Z'),
            null,
            $freshness,
        );
    }

    public static function completeWith(Finding $finding): CheckResult
    {
        return new CheckResult(
            Completeness::Complete,
            [$finding],
            new Coverage(Scope::All, true, true),
            [],
            new Source('synthetic'),
        );
    }

    /**
     * @param  list<Finding>  $findings
     */
    public static function partialWith(array $findings): CheckResult
    {
        return new CheckResult(
            Completeness::Partial,
            $findings,
            new Coverage(Scope::All, true, false),
            [new Diagnostic('partial_response', 'Coverage is incomplete.')],
            new Source('synthetic'),
        );
    }

    public static function partialWithoutFindings(): CheckResult
    {
        return new CheckResult(
            Completeness::Partial,
            [],
            new Coverage(Scope::All, true, false),
            [new Diagnostic('source_unavailable', 'The synthetic source did not respond.')],
            new Source('synthetic'),
        );
    }
}
