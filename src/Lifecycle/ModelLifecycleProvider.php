<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use DateTimeImmutable;
use InvalidArgumentException;
use StackScout\Contracts\CheckProvider;
use StackScout\Engine\Applicability;
use StackScout\Engine\CheckContext;
use StackScout\Engine\CheckResult;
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
use StackScout\Http\EnvironmentReader;
use StackScout\Http\HttpTransport;
use StackScout\Http\SymfonyHttpTransport;
use StackScout\Http\SystemEnvironment;
use StackScout\Registry\RegistryLibrary;
use StackScout\Registry\RegistryRejected;
use StackScout\Storage\StorageFailure;

final class ModelLifecycleProvider implements CheckProvider
{
    public const ID = 'model-lifecycle';

    public const REVISION = 'model-lifecycle-4';

    /**
     * @var list<ModelLifecycleSource>
     */
    private array $sources;

    private readonly DiscoverConfiguredModels $models;

    private readonly BuildLifecycleFindings $findings;

    private readonly BuildModelRetirementFindings $retirements;

    private readonly RegistryLibrary $registries;

    public function __construct(
        private readonly HttpTransport $http = new SymfonyHttpTransport,
        private readonly EnvironmentReader $environment = new SystemEnvironment,
        private readonly DiscoverAiIntegrations $discovery = new DiscoverAiIntegrations,
        ?RegistryLibrary $registries = null,
    ) {
        $this->registries = $registries ?? RegistryLibrary::shared();
        $this->sources = [new OpenAiLifecycleSource($http)];
        $this->models = new DiscoverConfiguredModels($environment);
        $this->findings = new BuildLifecycleFindings;
        $this->retirements = new BuildModelRetirementFindings;
    }

    public function id(): string
    {
        return self::ID;
    }

    public function revision(): string
    {
        return self::REVISION;
    }

    public function worksOffline(): bool
    {
        return false;
    }

    public function applicability(CheckContext $context): Applicability
    {
        return Applicability::applicable();
    }

    public function inputs(CheckContext $context): array
    {
        return ['composer.json', 'package.json'];
    }

    public function factors(CheckContext $context): array
    {
        try {
            $options = ModelLifecycleOptions::from($context->definition->options);
            $registry = $options->apply($this->registries->current()->registry);
        } catch (InvalidArgumentException|RegistryRejected) {
            return [];
        }

        $factors = ['registry' => $registry->contentHash()];
        $discovery = $this->discovery->discover($context->projectRoot, $registry);

        if (! $discovery->readable || $discovery->failure !== null) {
            return $factors;
        }

        $configuration = $this->models->discover($context->projectRoot, $discovery, $options, $registry);

        if ($configuration->failure !== null) {
            return $factors;
        }

        $grouped = [];

        foreach ($configuration->models as $model) {
            $grouped[$model->provider.'.'.$model->variable][] = $model->modelId;
        }

        foreach ($grouped as $key => $ids) {
            $factors[$key] = hash('sha256', implode("\n", $ids));
        }

        foreach ($configuration->monitoredProviders() as $provider) {
            $secret = $this->credential($options, $provider);
            $factors['credential.'.$provider] = is_string($secret) && $secret !== '' ? hash('sha256', $secret) : 'missing';
        }

        ksort($factors);

        return $factors;
    }

    public function validateOptions(array $options): void
    {
        ModelLifecycleOptions::from($options);
    }

    public function run(CheckContext $context): CheckResult
    {
        try {
            $options = ModelLifecycleOptions::from($context->definition->options);
        } catch (InvalidArgumentException) {
            return $this->unavailable([new Diagnostic('lifecycle_options_invalid', 'AI lifecycle options are invalid.')]);
        }

        try {
            $registry = $options->apply($this->registries->current()->registry);
        } catch (RegistryRejected) {
            return $this->unavailable([new Diagnostic('registry_invalid', 'AI integration registry could not be loaded.')]);
        }

        $discovery = $this->discovery->discover($context->projectRoot, $registry);

        if (! $discovery->readable || $discovery->failure !== null) {
            $failure = $discovery->failure ?? new Diagnostic('project_file_invalid', 'AI manifests could not be read.');

            return $this->unavailable([$failure]);
        }

        $configuration = $this->models->discover($context->projectRoot, $discovery, $options, $registry);

        if ($configuration->failure !== null) {
            return $this->unavailable([$configuration->failure]);
        }

        $findings = $this->findings->build($context->definition->id, $configuration, $options, $context->now, $registry);
        $diagnostics = $this->findings->diagnostics($configuration, $options, $registry);
        $monitored = $configuration->monitoredProviders();

        if ($monitored === []) {
            if ($discovery->integrations === [] && $configuration->unconfiguredProviders === [] && $configuration->multiWithoutModel === []) {
                $diagnostics[] = new Diagnostic(
                    'ai_sdk_absent',
                    'No recognized AI SDK was found. Manifest discovery did not contact a provider.',
                );
            }

            return $this->complete($findings, $this->order($diagnostics), [], null);
        }

        if ($context->offline) {
            return $this->unavailable([new Diagnostic('offline', 'AI lifecycle checks do not run offline.')], $findings);
        }

        try {
            $this->registries->refresh($context->now, false, false, $options->registryRefreshSeconds);
            $refreshed = $options->apply($this->registries->current()->registry);
        } catch (RegistryRejected) {
            return $this->unavailable([new Diagnostic('registry_invalid', 'AI integration registry could not be loaded.')], $findings);
        }

        if ($refreshed->contentHash() !== $registry->contentHash()) {
            $registry = $refreshed;
            $discovery = $this->discovery->discover($context->projectRoot, $registry);

            if (! $discovery->readable || $discovery->failure !== null) {
                $failure = $discovery->failure ?? new Diagnostic('project_file_invalid', 'AI manifests could not be read.');

                return $this->unavailable([$failure]);
            }

            $configuration = $this->models->discover($context->projectRoot, $discovery, $options, $registry);

            if ($configuration->failure !== null) {
                return $this->unavailable([$configuration->failure]);
            }

            $findings = $this->findings->build($context->definition->id, $configuration, $options, $context->now, $registry);
            $diagnostics = $this->findings->diagnostics($configuration, $options, $registry);
            $monitored = $configuration->monitoredProviders();

            if ($monitored === []) {
                return $this->complete($findings, $this->order($diagnostics), [], null);
            }
        }

        $sources = [];

        foreach ($this->sources as $source) {
            $sources[$source->provider()] = $source;
        }

        $observations = [];
        $secret = null;
        $timeout = max(1, $context->deadline->getTimestamp() - $context->now->getTimestamp());
        $metadata = new LifecycleMetadataStore($context->projectRoot);

        foreach ($monitored as $provider) {
            $source = $sources[$provider] ?? null;
            $label = $registry->label($provider);

            if (! $source instanceof ModelLifecycleSource) {
                $diagnostics[] = new Diagnostic('lifecycle_source_unavailable', 'No lifecycle adapter is available for '.$label.'. No request was sent.');

                continue;
            }

            $credential = $this->credential($options, $provider);

            if (is_string($credential)) {
                $secret = $credential;
            }

            $hash = is_string($credential) && $credential !== '' ? hash('sha256', $credential) : null;
            $cached = $this->cachedCatalog($metadata, $provider, $hash);
            $wanted = $configuration->modelIds($provider);

            if ($cached instanceof LifecycleCatalog && $cached->fresh($context->now)) {
                [$matched, $missing, $undated] = $this->matchModels($cached->observations, $wanted);
                $observations = [...$observations, ...$matched];
                $diagnostics = [...$diagnostics, ...$this->catalogDiagnostics($label, $missing, $undated)];

                continue;
            }

            $retrieval = $source->retrieve(new LifecycleQuery($credential, $timeout));

            if ($retrieval->outcome === LifecycleOutcome::Succeeded) {
                if ($hash !== null) {
                    try {
                        $metadata->save($provider, $hash, $context->now, $retrieval->observations);
                    } catch (StorageFailure) {
                        $diagnostics[] = new Diagnostic('lifecycle_metadata_unstored', $label.' lifecycle metadata could not be stored locally.');
                    }
                }

                [$matched, $missing, $undated] = $this->matchModels($retrieval->observations, $wanted);
                $observations = [...$observations, ...$matched];
                $diagnostics = [...$diagnostics, ...$this->catalogDiagnostics($label, $missing, $undated)];

                continue;
            }

            if ($retrieval->outcome === LifecycleOutcome::CredentialsMissing) {
                if ($retrieval->diagnostic instanceof Diagnostic) {
                    $diagnostics[] = $retrieval->diagnostic;
                }

                continue;
            }

            if ($cached instanceof LifecycleCatalog) {
                if ($retrieval->diagnostic instanceof Diagnostic) {
                    $diagnostics[] = $retrieval->diagnostic;
                }

                $diagnostics[] = new Diagnostic(
                    'lifecycle_refresh_failed',
                    $label.' lifecycle catalog retrieved on '.$cached->retrievedAt->format('Y-m-d').' could not be refreshed. The stored catalog is stale. It remains in use and is not proof that a model is active.',
                );
                [$matched, $missing, $undated] = $this->matchModels($cached->observations, $wanted);
                $observations = [...$observations, ...$matched];
                $diagnostics = [...$diagnostics, ...$this->catalogDiagnostics($label, $missing, $undated)];

                continue;
            }

            return $this->unavailable(
                $this->failureDiagnostics($retrieval, $diagnostics),
                $findings,
                $this->retryAt($context, $retrieval->retryAfterSeconds),
                $secret,
            );
        }

        $retirements = $this->retirements->build($context->definition->id, $configuration, $observations, $context->now, $options->thresholds);
        $findings = [...$this->withoutCoveredIntegrations($findings, $retirements), ...$retirements];

        if ($observations !== []) {
            $diagnostics[] = new Diagnostic(
                'lifecycle_coverage_limited',
                'The OpenAI model list contains currently available models only. A missing model is not retirement, and a missing shutdown date is not proof the model is active. Replacements are not included.',
            );
        }

        return $this->complete($findings, $this->order($diagnostics), $observations, $secret);
    }

    /**
     * @param  list<Finding>  $findings
     * @param  list<Finding>  $retirements
     * @return list<Finding>
     */
    private function withoutCoveredIntegrations(array $findings, array $retirements): array
    {
        $providers = [];

        foreach ($retirements as $finding) {
            if ($finding->resource->ecosystem !== null) {
                $providers[$finding->resource->ecosystem] = true;
            }
        }

        $visible = [];

        foreach ($findings as $finding) {
            if ($finding->evidence->sourceSeverity === 'monitored') {
                $covered = false;

                foreach ($finding->evidence->aliases as $provider) {
                    $covered = $covered || isset($providers[$provider]);
                }

                if ($covered) {
                    continue;
                }
            }

            $visible[] = $finding;
        }

        return $visible;
    }

    private function cachedCatalog(LifecycleMetadataStore $metadata, string $provider, ?string $hash): ?LifecycleCatalog
    {
        if ($hash === null) {
            return null;
        }

        try {
            return $metadata->load($provider, $hash);
        } catch (StorageFailure) {
            return null;
        }
    }

    private function credential(ModelLifecycleOptions $options, string $provider): ?string
    {
        $reference = $options->credentials[$provider] ?? null;

        if (! $reference instanceof CredentialReference) {
            return null;
        }

        return $this->environment->get($reference->variable);
    }

    /**
     * @param  list<Diagnostic>  $existing
     * @return list<Diagnostic>
     */
    private function failureDiagnostics(LifecycleRetrieval $retrieval, array $existing): array
    {
        $diagnostics = [];

        if ($retrieval->diagnostic instanceof Diagnostic) {
            $diagnostics[] = $retrieval->diagnostic;
        }

        foreach ($existing as $diagnostic) {
            $diagnostics[] = $diagnostic;
        }

        return $diagnostics;
    }

    /**
     * @param  list<Observation>  $observations
     * @param  list<string>  $wanted
     * @return array{0: list<Observation>, 1: list<string>, 2: list<string>}
     */
    private function matchModels(array $observations, array $wanted): array
    {
        $byId = [];

        foreach ($observations as $observation) {
            $byId[$observation->modelId] = $observation;
        }

        $matched = [];
        $missing = [];
        $undated = [];

        foreach ($wanted as $modelId) {
            $observation = $byId[$modelId] ?? null;

            if (! $observation instanceof Observation) {
                $missing[] = $modelId;

                continue;
            }

            $matched[] = $observation;

            if ($observation->retirementDate === null) {
                $undated[] = $modelId;
            }
        }

        return [$matched, $missing, $undated];
    }

    /**
     * @param  list<string>  $missing
     * @param  list<string>  $undated
     * @return list<Diagnostic>
     */
    private function catalogDiagnostics(string $label, array $missing, array $undated): array
    {
        $diagnostics = [];

        if ($missing !== []) {
            $diagnostics[] = new Diagnostic(
                'lifecycle_model_unlisted',
                $label.' did not list '.implode(', ', $missing).'. A missing model is not retirement.',
            );
        }

        if ($undated !== []) {
            $diagnostics[] = new Diagnostic(
                'lifecycle_metadata_missing',
                $label.' did not provide a retirement date for '.implode(', ', $undated).'. A missing date is not proof the model is active.',
            );
        }

        return $diagnostics;
    }

    /**
     * @param  list<Diagnostic>  $diagnostics
     * @return list<Diagnostic>
     */
    private function order(array $diagnostics): array
    {
        $rank = [
            'lifecycle_refresh_failed' => 0,
            'model_unconfigured' => 1,
            'credentials_missing' => 1,
            'lifecycle_metadata_missing' => 2,
            'lifecycle_model_unlisted' => 3,
            'lifecycle_source_unavailable' => 4,
            'lifecycle_coverage_limited' => 5,
            'lifecycle_metadata_unstored' => 7,
        ];

        usort($diagnostics, function (Diagnostic $left, Diagnostic $right) use ($rank): int {
            return ($rank[$left->code] ?? 9) <=> ($rank[$right->code] ?? 9);
        });

        return $diagnostics;
    }

    private function retryAt(CheckContext $context, ?int $seconds): ?DateTimeImmutable
    {
        if ($seconds === null) {
            return null;
        }

        return $context->now->modify('+'.$seconds.' seconds');
    }

    /**
     * @param  list<Finding>  $findings
     * @param  list<Diagnostic>  $diagnostics
     * @param  list<Observation>  $observations
     */
    private function complete(array $findings, array $diagnostics, array $observations, ?string $secret): CheckResult
    {
        return new CheckResult(
            Completeness::Complete,
            $this->redactFindings($findings, $secret),
            new Coverage(Scope::All, true, true),
            $this->redactDiagnostics($diagnostics, $secret),
            new Source(self::ID),
            null,
            $this->redactObservations($observations, $secret),
        );
    }

    /**
     * @param  list<Diagnostic>  $diagnostics
     * @param  list<Finding>  $findings
     */
    private function unavailable(array $diagnostics, array $findings = [], ?DateTimeImmutable $retryAfter = null, ?string $secret = null): CheckResult
    {
        return new CheckResult(
            Completeness::Unavailable,
            $this->redactFindings($findings, $secret),
            new Coverage(Scope::All, true, false),
            $this->redactDiagnostics($diagnostics, $secret),
            new Source(self::ID),
            $retryAfter,
        );
    }

    private function redact(?string $secret, string $value): string
    {
        if ($secret === null || strlen($secret) < 8 || ! str_contains($value, $secret)) {
            return $value;
        }

        return str_replace($secret, '[redacted]', $value);
    }

    /**
     * @param  list<Diagnostic>  $diagnostics
     * @return list<Diagnostic>
     */
    private function redactDiagnostics(array $diagnostics, ?string $secret): array
    {
        $clean = [];

        foreach ($diagnostics as $diagnostic) {
            $message = $this->redact($secret, $diagnostic->message);
            $detail = $diagnostic->verboseDetail === null ? null : $this->redact($secret, $diagnostic->verboseDetail);
            $clean[] = new Diagnostic($diagnostic->code, $message === '' ? 'A lifecycle response was redacted.' : $message, $detail === '' ? null : $detail);
        }

        return $clean;
    }

    /**
     * @param  list<Observation>  $observations
     * @return list<Observation>
     */
    private function redactObservations(array $observations, ?string $secret): array
    {
        if ($secret === null || strlen($secret) < 8) {
            return $observations;
        }

        $clean = [];

        foreach ($observations as $observation) {
            $owner = $observation->owner === null ? null : $this->label($this->redact($secret, $observation->owner));
            $clean[] = new Observation(
                $observation->kind,
                $observation->provider,
                $this->label($this->redact($secret, $observation->modelId)),
                $this->label($this->redact($secret, $observation->platform)),
                $observation->status,
                $observation->retirementDate,
                $observation->datePrecision,
                $owner,
                $observation->listed,
                $observation->source,
            );
        }

        return $clean;
    }

    /**
     * @param  list<Finding>  $findings
     * @return list<Finding>
     */
    private function redactFindings(array $findings, ?string $secret): array
    {
        if ($secret === null || strlen($secret) < 8) {
            return $findings;
        }

        $clean = [];

        foreach ($findings as $finding) {
            $summary = $finding->remediation->summary ?? '';
            $blob = $finding->title.$finding->resource->name.$summary.implode('', $finding->evidence->aliases).($finding->source->url ?? '');

            if (! str_contains($blob, $secret)) {
                $clean[] = $finding;

                continue;
            }

            $name = $this->label($this->redact($secret, $finding->resource->name));
            $ecosystem = $finding->resource->ecosystem ?? 'package';
            $aliases = [];

            foreach ($finding->evidence->aliases as $alias) {
                $alias = $this->redact($secret, $alias);

                if (preg_match('/^[a-z0-9_]+$/', $alias) === 1) {
                    $aliases[] = $alias;
                }
            }

            $clean[] = new Finding(
                Finding::identity($finding->checkId, 'integration-'.$ecosystem, $name),
                $finding->checkId,
                Category::AiIntegration,
                Severity::Info,
                new Resource(ResourceType::Package, $name, $finding->resource->ecosystem, null, true, $finding->resource->dev),
                $this->redact($secret, $finding->title),
                new Evidence(null, $aliases),
                $finding->source,
                new Remediation($this->redact($secret, $summary === '' ? 'Package presence is not proof that a provider or model is used.' : $summary)),
                null,
                $finding->observedAt,
                null,
                ReportState::Fresh,
            );
        }

        return $clean;
    }

    private function label(string $value): string
    {
        if (preg_match('/^[^\s[:cntrl:]]{1,256}$/', $value) === 1) {
            return $value;
        }

        return 'redacted';
    }
}
