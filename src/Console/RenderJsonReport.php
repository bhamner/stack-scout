<?php

declare(strict_types=1);

namespace StackScout\Console;

use DateTimeImmutable;
use JsonException;
use StackScout\Engine\Diagnostic;
use StackScout\Engine\Report;
use StackScout\Engine\ReportedCheck;
use StackScout\Findings\Finding;
use StackScout\Findings\Observation;
use StackScout\Storage\StorageFailure;

final class RenderJsonReport
{
    public function render(Report $report, bool $verbose = false): string
    {
        $payload = [
            'schema_version' => $report->schemaVersion,
            'generated_at' => $this->date($report->generatedAt),
            'checks' => array_map(fn (ReportedCheck $check): array => $this->check($check, $verbose), $report->checks),
            'findings' => array_map($this->finding(...), $report->findings),
            'summary' => [
                'applicable' => $report->summary->applicable,
                'executed' => $report->summary->executed,
                'cached' => $report->summary->cached,
                'incomplete' => $report->summary->incomplete,
                'blocking' => $report->summary->blocking,
            ],
            'policy' => [
                'fail_on' => $report->policy->failOn,
                'incomplete' => $report->policy->incomplete->value,
                'exit_code' => $report->policy->exitCode,
            ],
        ];

        try {
            $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        } catch (JsonException $exception) {
            throw new StorageFailure('The report could not be encoded.', previous: $exception);
        }

        return $encoded."\n";
    }

    /**
     * @return array<string, mixed>
     */
    private function check(ReportedCheck $check, bool $verbose): array
    {
        return [
            'id' => $check->id,
            'state' => $check->state->value,
            'coverage_complete' => $check->coverageComplete,
            'last_attempt_at' => $this->date($check->lastAttemptAt),
            'last_success_at' => $this->date($check->lastSuccessAt),
            'next_due_at' => $this->date($check->nextDueAt),
            'coverage' => [
                'scope' => $check->coverage->scope->value,
                'include_dev' => $check->coverage->includeDev,
            ],
            'diagnostics' => array_map(fn (Diagnostic $diagnostic): array => $this->diagnostic($diagnostic, $verbose), $check->diagnostics),
            'observations' => array_map($this->observation(...), $check->observations),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function diagnostic(Diagnostic $diagnostic, bool $verbose): array
    {
        $encoded = [
            'code' => $diagnostic->code,
            'message' => $diagnostic->message,
        ];

        if ($verbose && $diagnostic->verboseDetail !== null) {
            $encoded['verbose_detail'] = $diagnostic->verboseDetail;
        }

        return $encoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function finding(Finding $finding): array
    {
        return [
            'id' => $finding->id,
            'check_id' => $finding->checkId,
            'category' => $finding->category->value,
            'severity' => $finding->severity->value,
            'resource' => [
                'type' => $finding->resource->type->value,
                'ecosystem' => $finding->resource->ecosystem,
                'name' => $finding->resource->name,
                'version' => $finding->resource->version,
                'direct' => $finding->resource->direct,
                'dev' => $finding->resource->dev,
            ],
            'title' => $finding->title,
            'evidence' => [
                'advisory_id' => $finding->evidence->advisoryId,
                'aliases' => $finding->evidence->aliases,
                'source_severity' => $finding->evidence->sourceSeverity,
                'score' => $finding->evidence->score,
                'vector' => $finding->evidence->vector,
                'affected_versions' => $finding->evidence->affectedVersions,
                ...($finding->evidence->datePrecision === null ? [] : ['date_precision' => $finding->evidence->datePrecision]),
            ],
            'source' => [
                'name' => $finding->source->name,
                'url' => $finding->source->url,
            ],
            'remediation' => $finding->remediation === null ? null : [
                'summary' => $finding->remediation->summary,
                'fixed_versions' => $finding->remediation->fixedVersions,
                'preferred_version' => $finding->remediation->preferredVersion,
            ],
            'first_seen_at' => $this->date($finding->firstSeenAt),
            'observed_at' => $this->date($finding->observedAt),
            'deadline' => $this->date($finding->deadline),
            'freshness' => $finding->freshness->value,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function observation(Observation $observation): array
    {
        return [
            'kind' => $observation->kind,
            'provider' => $observation->provider,
            'model_id' => $observation->modelId,
            'platform' => $observation->platform,
            'status' => $observation->status,
            'retirement_date' => $observation->retirementDate,
            'date_precision' => $observation->datePrecision,
            'owner' => $observation->owner,
            'listed' => $observation->listed,
            'source' => [
                'name' => $observation->source->name,
                'url' => $observation->source->url,
            ],
            ...($observation->replacement === null ? [] : ['replacement' => $observation->replacement]),
        ];
    }

    private function date(?DateTimeImmutable $instant): ?string
    {
        if ($instant === null) {
            return null;
        }

        return $instant->format('Y-m-d\TH:i:s\Z');
    }
}
