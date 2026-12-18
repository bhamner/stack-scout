<?php

declare(strict_types=1);

namespace StackScout\Storage;

use DateTimeImmutable;
use Exception;
use StackScout\Engine\CheckRecord;
use StackScout\Engine\CheckResult;
use StackScout\Engine\CheckSnapshot;
use StackScout\Engine\Completeness;
use StackScout\Engine\Coverage;
use StackScout\Engine\Diagnostic;
use StackScout\Engine\Scope;
use StackScout\Findings\Category;
use StackScout\Findings\Evidence;
use StackScout\Findings\Finding;
use StackScout\Findings\Observation;
use StackScout\Findings\Remediation;
use StackScout\Findings\ReportState;
use StackScout\Findings\Resource;
use StackScout\Findings\ResourceType;
use StackScout\Findings\Severity;
use StackScout\Findings\Source;
use StackScout\Findings\UtcInstant;

final class CheckRecordDocument
{
    public function encode(string $checkId, CheckRecord $record): string
    {
        $payload = [
            'schema_version' => 1,
            'check_id' => $checkId,
            'retry_after' => $this->date($record->retryAfter),
            'carried_findings' => array_map($this->finding(...), $record->carriedFindings),
            'last_complete' => $this->snapshot($record->lastComplete),
            'last_attempt' => $this->snapshot($record->lastAttempt),
        ];

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)."\n";
    }

    public function decode(string $checkId, string $payload): CheckRecord
    {
        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (Exception) {
            throw new CorruptCache('corrupt_cache', 'Cached result is not valid JSON.');
        }

        $document = $this->map($decoded, 'cache');

        if (! array_key_exists('schema_version', $document)) {
            throw new CorruptCache('corrupt_cache', 'Cache schema version is missing.');
        }

        if ($document['schema_version'] !== 1) {
            throw new CorruptCache('unsupported_cache', 'Cache schema version is not supported.');
        }

        $this->rejectUnknown($document, ['schema_version', 'check_id', 'retry_after', 'carried_findings', 'last_complete', 'last_attempt'], 'cache');
        $this->requireKeys($document, ['schema_version', 'check_id', 'retry_after', 'carried_findings', 'last_complete', 'last_attempt'], 'cache');

        if ($document['check_id'] !== $checkId) {
            throw new CorruptCache('corrupt_cache', 'Cached result belongs to a different check.');
        }

        try {
            return new CheckRecord(
                $this->readSnapshot($document['last_complete'], true),
                $this->readSnapshot($document['last_attempt'], false),
                $this->instant($document['retry_after'], 'cache.retry_after'),
                $this->findings($document['carried_findings'], 'cache.carried_findings'),
            );
        } catch (CorruptCache $exception) {
            throw $exception;
        } catch (Exception $exception) {
            throw new CorruptCache('corrupt_cache', 'Cached result does not match the cache schema.');
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function snapshot(?CheckSnapshot $snapshot): ?array
    {
        if ($snapshot === null) {
            return null;
        }

        return [
            'fingerprint' => $snapshot->fingerprint,
            'provider_revision' => $snapshot->providerRevision,
            'observed_at' => $this->date($snapshot->observedAt),
            'result' => [
                'completeness' => $snapshot->result->completeness->value,
                'findings' => array_map($this->finding(...), $snapshot->result->findings),
                'coverage' => [
                    'scope' => $snapshot->result->coverage->scope->value,
                    'include_dev' => $snapshot->result->coverage->includeDev,
                    'complete' => $snapshot->result->coverage->complete,
                ],
                'diagnostics' => array_map(function (Diagnostic $diagnostic): array {
                    $encoded = [
                        'code' => $diagnostic->code,
                        'message' => $diagnostic->message,
                    ];

                    if ($diagnostic->verboseDetail !== null) {
                        $encoded['verbose_detail'] = $diagnostic->verboseDetail;
                    }

                    return $encoded;
                }, $snapshot->result->diagnostics),
                'source' => [
                    'name' => $snapshot->result->source->name,
                    'url' => $snapshot->result->source->url,
                ],
                'retry_after' => $this->date($snapshot->result->retryAfter),
                'observations' => array_map($this->observation(...), $snapshot->result->observations),
            ],
        ];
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

    private function readSnapshot(mixed $value, bool $complete): ?CheckSnapshot
    {
        if ($value === null) {
            return null;
        }

        $snapshot = $this->map($value, 'snapshot');
        $this->rejectUnknown($snapshot, ['fingerprint', 'provider_revision', 'observed_at', 'result'], 'snapshot');
        $this->requireKeys($snapshot, ['fingerprint', 'provider_revision', 'observed_at', 'result'], 'snapshot');
        $fingerprint = $this->text($snapshot['fingerprint'], 'snapshot.fingerprint');
        $revision = $this->text($snapshot['provider_revision'], 'snapshot.provider_revision');
        $observedAt = $this->instant($snapshot['observed_at'], 'snapshot.observed_at');

        if ($observedAt === null) {
            throw new CorruptCache('corrupt_cache', 'Snapshot time is missing.');
        }

        $result = $this->readResult($snapshot['result'], $complete);

        return new CheckSnapshot($result, $fingerprint, $revision, $observedAt);
    }

    private function readResult(mixed $value, bool $complete): CheckResult
    {
        $result = $this->map($value, 'result');
        $this->rejectUnknown($result, ['completeness', 'findings', 'coverage', 'diagnostics', 'source', 'retry_after', 'observations'], 'result');
        $this->requireKeys($result, ['completeness', 'findings', 'coverage', 'diagnostics', 'source', 'retry_after'], 'result');
        $completeness = Completeness::tryFrom($this->text($result['completeness'], 'result.completeness'));

        if (! $completeness instanceof Completeness) {
            throw new CorruptCache('corrupt_cache', 'Result completeness is invalid.');
        }

        if ($complete && $completeness !== Completeness::Complete) {
            throw new CorruptCache('corrupt_cache', 'A complete snapshot must contain a complete result.');
        }

        return new CheckResult(
            $completeness,
            $this->findings($result['findings'], 'result.findings'),
            $this->readCoverage($result['coverage']),
            $this->diagnostics($result['diagnostics']),
            $this->readSource($result['source'], 'result.source'),
            $this->instant($result['retry_after'], 'result.retry_after'),
            array_key_exists('observations', $result) ? $this->observations($result['observations']) : [],
        );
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

    /**
     * @return list<Observation>
     */
    private function observations(mixed $value): array
    {
        $items = $this->list($value, 'observations');
        $observations = [];

        foreach ($items as $item) {
            $observations[] = $this->readObservation($item);
        }

        return $observations;
    }

    private function readObservation(mixed $value): Observation
    {
        $observation = $this->map($value, 'observation');
        $this->rejectUnknown($observation, ['kind', 'provider', 'model_id', 'platform', 'status', 'retirement_date', 'date_precision', 'owner', 'listed', 'source', 'replacement'], 'observation');
        $this->requireKeys($observation, ['kind', 'provider', 'model_id', 'platform', 'status', 'retirement_date', 'date_precision', 'owner', 'listed', 'source'], 'observation');

        if (! is_bool($observation['listed'])) {
            throw new CorruptCache('corrupt_cache', 'Observation listed flag is invalid.');
        }

        return new Observation(
            $this->text($observation['kind'], 'observation.kind'),
            $this->text($observation['provider'], 'observation.provider'),
            $this->text($observation['model_id'], 'observation.model_id'),
            $this->text($observation['platform'], 'observation.platform'),
            $this->text($observation['status'], 'observation.status'),
            $this->optionalText($observation['retirement_date'], 'observation.retirement_date'),
            $this->text($observation['date_precision'], 'observation.date_precision'),
            $this->optionalText($observation['owner'], 'observation.owner'),
            $observation['listed'],
            $this->readSource($observation['source'], 'observation.source'),
            array_key_exists('replacement', $observation) ? $this->optionalText($observation['replacement'], 'observation.replacement') : null,
        );
    }

    private function readCoverage(mixed $value): Coverage
    {
        $coverage = $this->map($value, 'coverage');
        $this->rejectUnknown($coverage, ['scope', 'include_dev', 'complete'], 'coverage');
        $this->requireKeys($coverage, ['scope', 'include_dev', 'complete'], 'coverage');
        $scope = Scope::tryFrom($this->text($coverage['scope'], 'coverage.scope'));

        if (! $scope instanceof Scope || ! is_bool($coverage['include_dev']) || ! is_bool($coverage['complete'])) {
            throw new CorruptCache('corrupt_cache', 'Coverage is invalid.');
        }

        return new Coverage($scope, $coverage['include_dev'], $coverage['complete']);
    }

    /**
     * @return list<Diagnostic>
     */
    private function diagnostics(mixed $value): array
    {
        $items = $this->list($value, 'diagnostics');
        $diagnostics = [];

        foreach ($items as $item) {
            $diagnostic = $this->map($item, 'diagnostic');
            $this->rejectUnknown($diagnostic, ['code', 'message', 'verbose_detail'], 'diagnostic');
            $this->requireKeys($diagnostic, ['code', 'message'], 'diagnostic');
            $verboseDetail = array_key_exists('verbose_detail', $diagnostic)
                ? $this->text($diagnostic['verbose_detail'], 'diagnostic.verbose_detail')
                : null;
            $diagnostics[] = new Diagnostic(
                $this->text($diagnostic['code'], 'diagnostic.code'),
                $this->text($diagnostic['message'], 'diagnostic.message'),
                $verboseDetail,
            );
        }

        return $diagnostics;
    }

    /**
     * @return list<Finding>
     */
    private function findings(mixed $value, string $label): array
    {
        $items = $this->list($value, $label);
        $findings = [];

        foreach ($items as $item) {
            $findings[] = $this->readFinding($item);
        }

        return $findings;
    }

    private function readFinding(mixed $value): Finding
    {
        $finding = $this->map($value, 'finding');
        $this->rejectUnknown($finding, ['id', 'check_id', 'category', 'severity', 'resource', 'title', 'evidence', 'source', 'remediation', 'first_seen_at', 'observed_at', 'deadline', 'freshness'], 'finding');
        $this->requireKeys($finding, ['id', 'check_id', 'category', 'severity', 'resource', 'title', 'evidence', 'source', 'remediation', 'first_seen_at', 'observed_at', 'deadline', 'freshness'], 'finding');
        $category = Category::tryFrom($this->text($finding['category'], 'finding.category'));
        $severity = Severity::tryFrom($this->text($finding['severity'], 'finding.severity'));
        $freshness = ReportState::tryFrom($this->text($finding['freshness'], 'finding.freshness'));
        $observedAt = $this->instant($finding['observed_at'], 'finding.observed_at');

        if (! $category instanceof Category || ! $severity instanceof Severity || ! $freshness instanceof ReportState || $observedAt === null) {
            throw new CorruptCache('corrupt_cache', 'Finding is invalid.');
        }

        return new Finding(
            $this->text($finding['id'], 'finding.id'),
            $this->text($finding['check_id'], 'finding.check_id'),
            $category,
            $severity,
            $this->readResource($finding['resource']),
            $this->text($finding['title'], 'finding.title'),
            $this->readEvidence($finding['evidence']),
            $this->readSource($finding['source'], 'finding.source'),
            $this->readRemediation($finding['remediation']),
            $this->instant($finding['first_seen_at'], 'finding.first_seen_at'),
            $observedAt,
            $this->instant($finding['deadline'], 'finding.deadline'),
            $freshness,
        );
    }

    private function readResource(mixed $value): Resource
    {
        $resource = $this->map($value, 'resource');
        $this->rejectUnknown($resource, ['type', 'ecosystem', 'name', 'version', 'direct', 'dev'], 'resource');
        $this->requireKeys($resource, ['type', 'ecosystem', 'name', 'version', 'direct', 'dev'], 'resource');
        $type = ResourceType::tryFrom($this->text($resource['type'], 'resource.type'));

        if (! $type instanceof ResourceType || ! $this->optionalBool($resource['direct']) || ! $this->optionalBool($resource['dev'])) {
            throw new CorruptCache('corrupt_cache', 'Resource is invalid.');
        }

        return new Resource(
            $type,
            $this->text($resource['name'], 'resource.name'),
            $this->optionalText($resource['ecosystem'], 'resource.ecosystem'),
            $this->optionalText($resource['version'], 'resource.version'),
            is_bool($resource['direct']) ? $resource['direct'] : null,
            is_bool($resource['dev']) ? $resource['dev'] : null,
        );
    }

    private function readEvidence(mixed $value): Evidence
    {
        $evidence = $this->map($value, 'evidence');
        $this->rejectUnknown($evidence, ['advisory_id', 'aliases', 'source_severity', 'score', 'vector', 'affected_versions', 'date_precision'], 'evidence');
        $this->requireKeys($evidence, ['advisory_id', 'aliases', 'source_severity', 'score', 'vector'], 'evidence');

        return new Evidence(
            $this->optionalText($evidence['advisory_id'], 'evidence.advisory_id'),
            $this->strings($evidence['aliases'], 'evidence.aliases'),
            $this->optionalText($evidence['source_severity'], 'evidence.source_severity'),
            $this->optionalText($evidence['score'], 'evidence.score'),
            $this->optionalText($evidence['vector'], 'evidence.vector'),
            array_key_exists('affected_versions', $evidence) ? $this->optionalText($evidence['affected_versions'], 'evidence.affected_versions') : null,
            array_key_exists('date_precision', $evidence) ? $this->optionalText($evidence['date_precision'], 'evidence.date_precision') : null,
        );
    }

    private function readSource(mixed $value, string $label): Source
    {
        $source = $this->map($value, $label);
        $this->rejectUnknown($source, ['name', 'url'], $label);
        $this->requireKeys($source, ['name', 'url'], $label);

        return new Source(
            $this->text($source['name'], $label.'.name'),
            $this->optionalText($source['url'], $label.'.url'),
        );
    }

    private function readRemediation(mixed $value): ?Remediation
    {
        if ($value === null) {
            return null;
        }

        $remediation = $this->map($value, 'remediation');
        $this->rejectUnknown($remediation, ['summary', 'fixed_versions', 'preferred_version'], 'remediation');
        $this->requireKeys($remediation, ['summary', 'fixed_versions', 'preferred_version'], 'remediation');

        return new Remediation(
            $this->optionalText($remediation['summary'], 'remediation.summary'),
            $this->strings($remediation['fixed_versions'], 'remediation.fixed_versions'),
            $this->optionalText($remediation['preferred_version'], 'remediation.preferred_version'),
        );
    }

    private function date(?DateTimeImmutable $instant): ?string
    {
        if ($instant === null) {
            return null;
        }

        return UtcInstant::normalize($instant)->format('Y-m-d\TH:i:s\Z');
    }

    private function instant(mixed $value, string $label): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|\+00:00)$/', $value) !== 1) {
            throw new CorruptCache('corrupt_cache', $label.' must be a UTC timestamp.');
        }

        try {
            return UtcInstant::normalize(new DateTimeImmutable($value));
        } catch (Exception) {
            throw new CorruptCache('corrupt_cache', $label.' must be a UTC timestamp.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function map(mixed $value, string $label): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new CorruptCache('corrupt_cache', $label.' must be a mapping.');
        }

        $map = [];

        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                throw new CorruptCache('corrupt_cache', $label.' must use string keys.');
            }

            $map[$key] = $item;
        }

        return $map;
    }

    /**
     * @return list<mixed>
     */
    private function list(mixed $value, string $label): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new CorruptCache('corrupt_cache', $label.' must be a list.');
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    private function strings(mixed $value, string $label): array
    {
        $items = $this->list($value, $label);
        $strings = [];

        foreach ($items as $item) {
            $strings[] = $this->text($item, $label);
        }

        return $strings;
    }

    private function text(mixed $value, string $label): string
    {
        if (! is_string($value) || $value === '') {
            throw new CorruptCache('corrupt_cache', $label.' must be text.');
        }

        return $value;
    }

    private function optionalText(mixed $value, string $label): ?string
    {
        if ($value === null) {
            return null;
        }

        return $this->text($value, $label);
    }

    private function optionalBool(mixed $value): bool
    {
        return $value === null || is_bool($value);
    }

    /**
     * @param  array<string, mixed>  $map
     * @param  list<string>  $allowed
     */
    private function rejectUnknown(array $map, array $allowed, string $label): void
    {
        foreach (array_keys($map) as $key) {
            if (! in_array($key, $allowed, true)) {
                throw new CorruptCache('corrupt_cache', $label.' contains an unknown field.');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $map
     * @param  list<string>  $keys
     */
    private function requireKeys(array $map, array $keys, string $label): void
    {
        foreach ($keys as $key) {
            if (! array_key_exists($key, $map)) {
                throw new CorruptCache('corrupt_cache', $label.' is missing '.$key.'.');
            }
        }
    }
}
