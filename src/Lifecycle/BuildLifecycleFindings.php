<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use DateTimeImmutable;
use LogicException;
use StackScout\Engine\Diagnostic;
use StackScout\Findings\Category;
use StackScout\Findings\Evidence;
use StackScout\Findings\Finding;
use StackScout\Findings\Remediation;
use StackScout\Findings\ReportState;
use StackScout\Findings\Resource;
use StackScout\Findings\ResourceType;
use StackScout\Findings\Severity;
use StackScout\Findings\Source;
use StackScout\Registry\IntegrationRegistry;

final class BuildLifecycleFindings
{
    private ?IntegrationRegistry $registry = null;

    /**
     * @return list<Finding>
     */
    public function build(string $checkId, ModelConfiguration $configuration, ModelLifecycleOptions $options, DateTimeImmutable $observedAt, IntegrationRegistry $registry): array
    {
        $this->registry = $registry;
        $findings = [];

        foreach ($configuration->unconfiguredProviders as $provider) {
            $findings[] = $this->unconfiguredProvider($checkId, $provider, $configuration, $options, $observedAt);
        }

        if ($configuration->multiWithoutModel !== []) {
            $findings[] = $this->unconfiguredMulti($checkId, $configuration->multiWithoutModel, $options, $observedAt);
        }

        foreach ($this->monitoredIntegrations($configuration) as $integration) {
            $findings[] = $this->monitored($checkId, $integration, $configuration, $observedAt);
        }

        return $findings;
    }

    /**
     * @return list<Diagnostic>
     */
    public function diagnostics(ModelConfiguration $configuration, ModelLifecycleOptions $options, IntegrationRegistry $registry): array
    {
        $this->registry = $registry;
        $diagnostics = [];

        foreach ($configuration->unconfiguredProviders as $provider) {
            $diagnostics[] = new Diagnostic('model_unconfigured', $this->providerWarning($provider, $configuration, $options));
        }

        if ($configuration->multiWithoutModel !== []) {
            $diagnostics[] = new Diagnostic('model_unconfigured', $this->multiWarning($configuration->multiWithoutModel, $options));
        }

        return $diagnostics;
    }

    private function unconfiguredProvider(string $checkId, string $provider, ModelConfiguration $configuration, ModelLifecycleOptions $options, DateTimeImmutable $observedAt): Finding
    {
        $integrations = $this->uniquePackages($configuration->packagesByProvider[$provider] ?? []);
        $package = count($integrations) === 1 ? $integrations[0] : null;
        $name = $package instanceof AiIntegration ? $package->package : $provider;

        return $this->finding(
            $checkId,
            'model-unconfigured',
            $name,
            $package instanceof AiIntegration ? $package->ecosystem : null,
            $package instanceof AiIntegration ? $package->dev : null,
            $this->registry()->label($provider),
            [$provider],
            'unconfigured',
            $this->providerWarning($provider, $configuration, $options),
            $package instanceof AiIntegration ? $package->sourceUrl : null,
            $observedAt,
        );
    }

    /**
     * @param  list<AiIntegration>  $integrations
     */
    private function unconfiguredMulti(string $checkId, array $integrations, ModelLifecycleOptions $options, DateTimeImmutable $observedAt): Finding
    {
        $first = $integrations[0];

        return $this->finding(
            $checkId,
            'model-unconfigured',
            $first->package,
            count($integrations) === 1 ? $first->ecosystem : null,
            count($integrations) === 1 ? $first->dev : null,
            count($integrations) === 1 ? $first->package : 'AI packages',
            [],
            'unconfigured',
            $this->multiWarning($integrations, $options),
            count($integrations) === 1 ? $first->sourceUrl : null,
            $observedAt,
        );
    }

    private function monitored(string $checkId, AiIntegration $integration, ModelConfiguration $configuration, DateTimeImmutable $observedAt): Finding
    {
        $providers = [];
        $ids = [];

        foreach ($integration->providers as $provider) {
            $providerIds = $configuration->modelIds($provider);

            if ($providerIds === []) {
                continue;
            }

            $providers[] = $provider;
            $ids = [...$ids, ...$providerIds];
        }

        $summary = 'Lifecycle monitoring is enabled for '.implode(', ', $ids).'.';

        if ($integration->additionalProvidersUnmonitored) {
            $summary .= ' Other providers this package can target are not monitored unless a model variable identifies them.';
        }

        return $this->finding(
            $checkId,
            'model-monitored',
            $integration->package,
            $integration->ecosystem,
            $integration->dev,
            $this->join(array_map(fn (string $provider): string => $this->registry()->label($provider), $providers)).' · '.implode(', ', $ids),
            $providers,
            'monitored',
            $summary,
            $integration->sourceUrl,
            $observedAt,
        );
    }

    /**
     * @param  list<string>  $providers
     */
    private function finding(
        string $checkId,
        string $rule,
        string $name,
        ?string $ecosystem,
        ?bool $dev,
        string $title,
        array $providers,
        string $status,
        string $summary,
        ?string $sourceUrl,
        DateTimeImmutable $observedAt,
    ): Finding {
        return new Finding(
            Finding::identity($checkId, $rule, $name),
            $checkId,
            Category::AiIntegration,
            Severity::Info,
            new Resource(ResourceType::Package, $name, $ecosystem, null, true, $dev),
            $title,
            new Evidence(null, $providers, $status),
            new Source('ai-package-registry', $sourceUrl),
            new Remediation($summary),
            null,
            $observedAt,
            null,
            ReportState::Fresh,
        );
    }

    private function providerWarning(string $provider, ModelConfiguration $configuration, ModelLifecycleOptions $options): string
    {
        $names = [];

        foreach ($configuration->packagesByProvider[$provider] ?? [] as $integration) {
            $names[$integration->package] = true;
        }

        $label = $this->registry()->label($provider);
        $packages = array_keys($names);
        $prefix = match (count($packages)) {
            0 => $label.' is explicitly enabled. ',
            1 => $packages[0].' maps to '.$label.'. ',
            default => 'Packages '.$this->join($packages).' map to '.$label.'. ',
        };

        return $prefix.$this->instruction($options->modelVariables($provider, $this->registry()), $this->registry()->example($provider));
    }

    /**
     * @param  list<AiIntegration>  $integrations
     */
    private function multiWarning(array $integrations, ModelLifecycleOptions $options): string
    {
        $names = [];
        $examples = [];

        foreach ($integrations as $integration) {
            $names[$integration->package] = true;

            foreach ($integration->providers as $provider) {
                $variable = $options->modelVariables($provider, $this->registry())[0] ?? null;

                if ($variable === null) {
                    continue;
                }

                $examples[$variable.'='.$this->registry()->example($provider)] = true;
            }
        }

        $packages = array_keys($names);
        $subject = count($packages) === 1
            ? $packages[0].' can target more than one provider.'
            : 'Packages '.$this->join($packages).' can target more than one provider.';

        return $subject.' Stack Scout does not treat every provider as used. Model lifecycle monitoring is not currently possible until a model variable identifies one. Set '.$this->join(array_keys($examples)).'. Reference that variable in the application\'s AI configuration.';
    }

    /**
     * @param  list<string>  $variables
     */
    private function instruction(array $variables, string $example): string
    {
        $examples = [];

        foreach ($variables as $variable) {
            $examples[] = $variable.'='.$example;
        }

        $set = count($examples) === 1
            ? 'Set '.$examples[0].'.'
            : 'Set '.$this->join($examples).'.';
        $reference = count($variables) === 1
            ? 'Reference '.$variables[0].' in the application\'s AI configuration.'
            : 'Reference one of those variables in the application\'s AI configuration.';

        return 'Model lifecycle monitoring is not currently possible. '.$set.' '.$reference;
    }

    /**
     * @param  list<AiIntegration>  $integrations
     * @return list<AiIntegration>
     */
    private function uniquePackages(array $integrations): array
    {
        $unique = [];

        foreach ($integrations as $integration) {
            $unique[$integration->ecosystem.' '.$integration->package] = $integration;
        }

        return array_values($unique);
    }

    /**
     * @return list<AiIntegration>
     */
    private function monitoredIntegrations(ModelConfiguration $configuration): array
    {
        $integrations = [];

        foreach ($configuration->packagesByProvider as $providerIntegrations) {
            foreach ($providerIntegrations as $integration) {
                if (! $this->hasModel($integration, $configuration)) {
                    continue;
                }

                $integrations[$integration->ecosystem.' '.$integration->package] = $integration;
            }
        }

        return array_values($integrations);
    }

    private function registry(): IntegrationRegistry
    {
        if (! $this->registry instanceof IntegrationRegistry) {
            throw new LogicException('AI integration registry is not loaded.');
        }

        return $this->registry;
    }

    private function hasModel(AiIntegration $integration, ModelConfiguration $configuration): bool
    {
        foreach ($integration->providers as $provider) {
            if ($configuration->modelIds($provider) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $items
     */
    private function join(array $items): string
    {
        $labels = $items;
        $count = count($labels);

        if ($count < 2) {
            return $labels[0] ?? '';
        }

        if ($count === 2) {
            return $labels[0].' and '.$labels[1];
        }

        $last = array_pop($labels);

        return implode(', ', $labels).', and '.$last;
    }
}
