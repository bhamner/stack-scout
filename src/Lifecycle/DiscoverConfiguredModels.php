<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use StackScout\Http\EnvironmentReader;
use StackScout\Http\SystemEnvironment;
use StackScout\Registry\IntegrationRegistry;
use StackScout\Registry\RegistryLibrary;

final class DiscoverConfiguredModels
{
    public function __construct(
        private readonly EnvironmentReader $environment = new SystemEnvironment,
        private readonly ReadDotEnvValues $dotenv = new ReadDotEnvValues,
    ) {}

    public function discover(string $projectRoot, AiDiscovery $discovery, ModelLifecycleOptions $options, ?IntegrationRegistry $registry = null): ModelConfiguration
    {
        $registry ??= RegistryLibrary::shared()->current()->registry;
        $packagesByProvider = [];

        foreach ($discovery->integrations as $integration) {
            foreach ($integration->providers as $provider) {
                $packagesByProvider[$provider][] = $integration;
            }
        }

        $inspect = [];

        foreach ($discovery->integrations as $integration) {
            foreach ($integration->providers as $provider) {
                $inspect[$provider] = true;
            }
        }

        foreach ([...$options->providers, ...array_keys($options->models)] as $provider) {
            $inspect[$provider] = true;
        }

        $names = [];
        $namesByProvider = [];

        foreach ($registry->ids() as $provider) {
            if (! isset($inspect[$provider])) {
                continue;
            }

            $variables = $options->modelVariables($provider, $registry);
            $namesByProvider[$provider] = $variables;

            foreach ($variables as $variable) {
                $names[$variable] = true;
            }
        }

        $read = $this->dotenv->read($projectRoot, array_keys($names));

        if ($read->failure !== null) {
            return new ModelConfiguration([], [], [], [], $read->failure);
        }

        $resolved = [];

        foreach (array_keys($names) as $name) {
            $value = $this->usable($this->environment->get($name)) ?? $this->usable($read->values[$name] ?? null);

            if ($value !== null) {
                $resolved[$name] = $value;
            }
        }

        $models = [];

        foreach ($registry->ids() as $provider) {
            foreach ($namesByProvider[$provider] ?? [] as $variable) {
                foreach ($this->ids($resolved[$variable] ?? null) as $modelId) {
                    $models[] = new ConfiguredModel($provider, $modelId, $variable);
                }
            }
        }

        $monitored = [];

        foreach ($models as $model) {
            $monitored[$model->provider] = true;
        }

        $unconfigured = [];

        foreach ($registry->ids() as $provider) {
            if (isset($monitored[$provider]) || ! $this->selected($provider, $packagesByProvider, $options)) {
                continue;
            }

            $unconfigured[] = $provider;
        }

        $named = [];

        foreach ($unconfigured as $provider) {
            foreach ($packagesByProvider[$provider] ?? [] as $integration) {
                $named[$integration->ecosystem.' '.$integration->package] = true;
            }
        }

        $multiWithoutModel = [];

        foreach ($discovery->integrations as $integration) {
            if ($integration->kind !== AiPackageKind::MultiProvider || isset($named[$integration->ecosystem.' '.$integration->package])) {
                continue;
            }

            $identified = false;

            foreach ($integration->providers as $provider) {
                $identified = $identified || isset($monitored[$provider]);
            }

            if (! $identified) {
                $multiWithoutModel[] = $integration;
            }
        }

        return new ModelConfiguration($models, $unconfigured, $packagesByProvider, $multiWithoutModel, null);
    }

    /**
     * @param  array<string, list<AiIntegration>>  $packagesByProvider
     */
    private function selected(string $provider, array $packagesByProvider, ModelLifecycleOptions $options): bool
    {
        if (in_array($provider, $options->providers, true) || isset($options->models[$provider])) {
            return true;
        }

        foreach ($packagesByProvider[$provider] ?? [] as $integration) {
            if ($integration->kind === AiPackageKind::Provider) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function ids(?string $value): array
    {
        if ($value === null) {
            return [];
        }

        $ids = [];

        foreach (explode(',', $value) as $part) {
            $part = trim($part);

            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/', $part) !== 1 || str_contains(strtolower($part), 'sk-')) {
                continue;
            }

            $ids[$part] = true;
        }

        return array_keys($ids);
    }

    private function usable(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
