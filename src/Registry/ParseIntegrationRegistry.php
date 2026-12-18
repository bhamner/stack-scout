<?php

declare(strict_types=1);

namespace StackScout\Registry;

use JsonException;
use StackScout\Lifecycle\AiPackage;
use StackScout\Lifecycle\AiPackageKind;
use StackScout\Lifecycle\AiPackageOrigin;

final class ParseIntegrationRegistry
{
    public const SCHEMA_VERSION = 1;

    public const MAX_BYTES = 262144;

    public function parse(string $json): IntegrationRegistry
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new RegistryRejected('Registry document is too large.');
        }

        try {
            $decoded = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RegistryRejected('Registry document is not JSON.');
        }

        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new RegistryRejected('Registry document must be an object.');
        }

        $document = $this->mapping($decoded, 'registry');
        $this->exactKeys($document, ['schema_version', 'version', 'providers', 'packages'], 'registry');

        if (($document['schema_version'] ?? null) !== self::SCHEMA_VERSION) {
            throw new RegistryRejected('Registry schema version is unsupported.');
        }

        $version = $document['version'] ?? null;

        if (! is_string($version) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,63}$/', $version) !== 1) {
            throw new RegistryRejected('Registry version is invalid.');
        }

        $providers = $this->providers($document['providers'] ?? null);
        $packages = $this->packages($document['packages'] ?? null, $providers);

        return new IntegrationRegistry(self::SCHEMA_VERSION, $version, $providers, $packages);
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  list<string>  $allowed
     */
    private function exactKeys(array $document, array $allowed, string $path): void
    {
        foreach (array_keys($document) as $key) {
            if (! in_array($key, $allowed, true)) {
                throw new RegistryRejected('Registry field ['.$path.'.'.$key.'] is not allowed.');
            }
        }
    }

    /**
     * @param  array<mixed, mixed>  $value
     * @return array<string, mixed>
     */
    private function mapping(array $value, string $path): array
    {
        $mapped = [];

        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                throw new RegistryRejected('Registry field ['.$path.'] must use string keys.');
            }

            $mapped[$key] = $item;
        }

        return $mapped;
    }

    /**
     * @return list<RegistryProvider>
     */
    private function providers(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > 32) {
            throw new RegistryRejected('Registry providers are invalid.');
        }

        $providers = [];

        foreach ($value as $item) {
            if (! is_array($item) || array_is_list($item)) {
                throw new RegistryRejected('Registry provider must be an object.');
            }

            $provider = $this->mapping($item, 'providers');
            $this->exactKeys($provider, ['id', 'name', 'model_variables', 'model_example'], 'providers');
            $id = $provider['id'] ?? null;
            $name = $provider['name'] ?? null;

            if (! is_string($id) || preg_match('/^[a-z][a-z0-9-]{0,31}$/', $id) !== 1) {
                throw new RegistryRejected('Registry provider id is invalid.');
            }

            if (isset($providers[$id])) {
                throw new RegistryRejected('Registry provider ['.$id.'] is duplicated.');
            }

            if (! is_string($name) || preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}$/', $name) !== 1) {
                throw new RegistryRejected('Registry provider name is invalid.');
            }

            $variables = $this->variables($provider['model_variables'] ?? null);
            $example = $provider['model_example'] ?? null;

            if (! is_string($example) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/', $example) !== 1) {
                throw new RegistryRejected('Registry model example is invalid.');
            }

            $providers[$id] = new RegistryProvider($id, $name, $variables, $example);
        }

        return array_values($providers);
    }

    /**
     * @return list<string>
     */
    private function variables(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > 8) {
            throw new RegistryRejected('Registry model variables are invalid.');
        }

        $names = [];

        foreach ($value as $name) {
            if (! is_string($name) || preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/', $name) !== 1) {
                throw new RegistryRejected('Registry model variable is invalid.');
            }

            if (isset($names[$name])) {
                throw new RegistryRejected('Registry model variable ['.$name.'] is duplicated.');
            }

            $names[$name] = true;
        }

        return array_keys($names);
    }

    /**
     * @param  list<RegistryProvider>  $providers
     * @return list<AiPackage>
     */
    private function packages(mixed $value, array $providers): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > 500) {
            throw new RegistryRejected('Registry packages are invalid.');
        }

        $order = [];

        foreach ($providers as $index => $provider) {
            $order[$provider->id] = $index;
        }

        $packages = [];

        foreach ($value as $item) {
            if (! is_array($item) || array_is_list($item)) {
                throw new RegistryRejected('Registry package must be an object.');
            }

            $package = $this->mapping($item, 'packages');
            $this->exactKeys($package, ['ecosystem', 'name', 'kind', 'origin', 'providers', 'additional_providers', 'legacy'], 'packages');
            $ecosystem = $package['ecosystem'] ?? null;
            $name = $package['name'] ?? null;

            if ($ecosystem !== 'composer' && $ecosystem !== 'npm') {
                throw new RegistryRejected('Registry package ecosystem is invalid.');
            }

            if (! is_string($name) || preg_match($ecosystem === 'composer'
                ? '/^[a-z0-9](?:[a-z0-9._-]*[a-z0-9])?\/[a-z0-9](?:[a-z0-9._-]*[a-z0-9])?$/'
                : '/^(?:@[a-z0-9][a-z0-9._-]*\/)?[a-z0-9][a-z0-9._-]*$/', $name) !== 1 || str_contains($name, '..')) {
                throw new RegistryRejected('Registry package name is invalid.');
            }

            $kind = match ($package['kind'] ?? null) {
                'provider' => AiPackageKind::Provider,
                'multi_provider' => AiPackageKind::MultiProvider,
                default => throw new RegistryRejected('Registry package kind is invalid.'),
            };
            $origin = match ($package['origin'] ?? null) {
                'official' => AiPackageOrigin::Official,
                'community' => AiPackageOrigin::Community,
                default => throw new RegistryRejected('Registry package origin is invalid.'),
            };
            $ids = $this->packageProviders($package['providers'] ?? null, $order);
            $additional = $package['additional_providers'] ?? false;
            $legacy = $package['legacy'] ?? false;

            if (! is_bool($additional) || ! is_bool($legacy)) {
                throw new RegistryRejected('Registry package flags must be booleans.');
            }

            $key = $ecosystem.' '.$name;

            if (isset($packages[$key])) {
                throw new RegistryRejected('Registry package ['.$name.'] is duplicated.');
            }

            $source = $ecosystem === 'composer'
                ? 'https://packagist.org/packages/'.$name
                : 'https://www.npmjs.com/package/'.$name;
            $packages[$key] = new AiPackage($ecosystem, $name, $kind, $origin, $ids, $additional, $source, $legacy);
        }

        return array_values($packages);
    }

    /**
     * @param  array<string, int>  $order
     * @return list<string>
     */
    private function packageProviders(mixed $value, array $order): array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > 32) {
            throw new RegistryRejected('Registry package providers are invalid.');
        }

        $ids = [];

        foreach ($value as $id) {
            if (! is_string($id) || ! isset($order[$id]) || isset($ids[$id])) {
                throw new RegistryRejected('Registry package provider is invalid.');
            }

            $ids[$id] = $order[$id];
        }

        asort($ids);

        return array_keys($ids);
    }
}
