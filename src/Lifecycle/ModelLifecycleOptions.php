<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use InvalidArgumentException;
use StackScout\Configuration\Duration;
use StackScout\Registry\IntegrationRegistry;
use StackScout\Registry\RegistryLibrary;

final readonly class ModelLifecycleOptions
{
    /**
     * @param  list<string>  $providers
     * @param  array<string, CredentialReference>  $credentials
     * @param  array<string, list<string>>  $models
     * @param  list<AiPackage>  $packages
     */
    public function __construct(
        public array $providers,
        public array $credentials,
        public array $models,
        public array $packages = [],
        public int $registryRefreshSeconds = RegistryLibrary::REFRESH_SECONDS,
        public LifecycleSeverityThresholds $thresholds = new LifecycleSeverityThresholds,
    ) {}

    /**
     * @return list<string>
     */
    public function modelVariables(string $provider, IntegrationRegistry $registry): array
    {
        $names = [];

        foreach ([...$registry->modelVariables($provider), ...($this->models[$provider] ?? [])] as $name) {
            $names[$name] = true;
        }

        return array_keys($names);
    }

    public function apply(IntegrationRegistry $registry): IntegrationRegistry
    {
        return $registry->withAdditions($this->packages, $this->models);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public static function from(array $options): self
    {
        foreach (array_keys($options) as $key) {
            if (! in_array($key, ['providers', 'credentials', 'models', 'packages', 'registry_refresh', 'thresholds'], true)) {
                throw new InvalidArgumentException('Unknown option ['.$key.'].');
            }
        }

        $refresh = $options['registry_refresh'] ?? '7d';

        if (! is_string($refresh)) {
            throw new InvalidArgumentException('Registry refresh must be a duration.');
        }

        return new self(
            self::providers($options['providers'] ?? []),
            self::credentials($options['credentials'] ?? []),
            self::models($options['models'] ?? []),
            self::packages($options['packages'] ?? []),
            Duration::parse($refresh)->seconds,
            self::thresholds($options['thresholds'] ?? []),
        );
    }

    /**
     * @return list<string>
     */
    private static function providers(mixed $value): array
    {
        if ($value === []) {
            return [];
        }

        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException('Providers must be a list.');
        }

        $providers = [];

        foreach ($value as $provider) {
            if (! is_string($provider) || preg_match('/^[a-z][a-z0-9-]{0,31}$/', $provider) !== 1) {
                throw new InvalidArgumentException('Provider id is invalid.');
            }

            if (isset($providers[$provider])) {
                throw new InvalidArgumentException('Providers must not contain duplicates.');
            }

            $providers[$provider] = true;
        }

        $ordered = [];

        foreach ($providers as $provider => $selected) {
            $ordered[] = $provider;
        }

        return $ordered;
    }

    /**
     * @return array<string, CredentialReference>
     */
    private static function credentials(mixed $value): array
    {
        if ($value === []) {
            return [];
        }

        if (! is_array($value) || array_is_list($value)) {
            throw new InvalidArgumentException('Credentials must be a mapping.');
        }

        $credentials = [];

        foreach ($value as $provider => $reference) {
            if (! is_string($provider) || preg_match('/^[a-z][a-z0-9-]{0,31}$/', $provider) !== 1) {
                throw new InvalidArgumentException('Credential provider id is invalid.');
            }

            if (! is_string($reference)) {
                throw new InvalidArgumentException('Credential reference must use env:VARIABLE_NAME.');
            }

            $credentials[$provider] = CredentialReference::parse($reference);
        }

        return $credentials;
    }

    /**
     * @return array<string, list<string>>
     */
    private static function models(mixed $value): array
    {
        if ($value === []) {
            return [];
        }

        if (! is_array($value) || array_is_list($value)) {
            throw new InvalidArgumentException('Models must be a mapping.');
        }

        $models = [];

        foreach ($value as $provider => $references) {
            if (! is_string($provider) || preg_match('/^[a-z][a-z0-9-]{0,31}$/', $provider) !== 1) {
                throw new InvalidArgumentException('Model provider id is invalid.');
            }

            $models[$provider] = self::variables($references);
        }

        return $models;
    }

    /**
     * @return list<string>
     */
    private static function variables(mixed $value): array
    {
        $references = is_string($value) ? [$value] : $value;

        if (! is_array($references) || ! array_is_list($references) || $references === []) {
            throw new InvalidArgumentException('Model variables must use env:VARIABLE_NAME.');
        }

        $names = [];

        foreach ($references as $reference) {
            if (! is_string($reference) || preg_match('/^env:([A-Za-z_][A-Za-z0-9_]{0,127})$/', $reference, $matches) !== 1) {
                throw new InvalidArgumentException('Model variable must use env:VARIABLE_NAME.');
            }

            if (isset($names[$matches[1]])) {
                throw new InvalidArgumentException('Model variables must not contain duplicates.');
            }

            $names[$matches[1]] = true;
        }

        return array_keys($names);
    }

    /**
     * @return list<AiPackage>
     */
    private static function packages(mixed $value): array
    {
        if ($value === []) {
            return [];
        }

        if (! is_array($value) || ! array_is_list($value) || count($value) > 50) {
            throw new InvalidArgumentException('Registry packages must be a list.');
        }

        $packages = [];

        foreach ($value as $item) {
            if (! is_array($item) || array_is_list($item)) {
                throw new InvalidArgumentException('Registry package must be an object.');
            }

            foreach (array_keys($item) as $key) {
                if (! is_string($key) || ! in_array($key, ['ecosystem', 'name', 'kind', 'origin', 'providers', 'additional_providers', 'legacy'], true)) {
                    throw new InvalidArgumentException('Registry package field is not allowed.');
                }
            }

            $ecosystem = $item['ecosystem'] ?? null;
            $name = $item['name'] ?? null;

            if ($ecosystem !== 'composer' && $ecosystem !== 'npm') {
                throw new InvalidArgumentException('Registry package ecosystem is invalid.');
            }

            if (! is_string($name) || preg_match($ecosystem === 'composer'
                ? '/^[a-z0-9](?:[a-z0-9._-]*[a-z0-9])?\/[a-z0-9](?:[a-z0-9._-]*[a-z0-9])?$/'
                : '/^(?:@[a-z0-9][a-z0-9._-]*\/)?[a-z0-9][a-z0-9._-]*$/', $name) !== 1 || str_contains($name, '..')) {
                throw new InvalidArgumentException('Registry package name is invalid.');
            }

            $kind = match ($item['kind'] ?? null) {
                'provider' => AiPackageKind::Provider,
                'multi_provider' => AiPackageKind::MultiProvider,
                default => throw new InvalidArgumentException('Registry package kind is invalid.'),
            };
            $origin = match ($item['origin'] ?? null) {
                'official' => AiPackageOrigin::Official,
                'community' => AiPackageOrigin::Community,
                default => throw new InvalidArgumentException('Registry package origin is invalid.'),
            };
            $providers = self::providers($item['providers'] ?? []);
            $additional = $item['additional_providers'] ?? false;
            $legacy = $item['legacy'] ?? false;

            if ($providers === [] || ! is_bool($additional) || ! is_bool($legacy)) {
                throw new InvalidArgumentException('Registry package flags are invalid.');
            }

            $key = $ecosystem.' '.$name;

            if (isset($packages[$key])) {
                throw new InvalidArgumentException('Registry packages must not contain duplicates.');
            }

            $source = $ecosystem === 'composer'
                ? 'https://packagist.org/packages/'.$name
                : 'https://www.npmjs.com/package/'.$name;
            $packages[$key] = new AiPackage($ecosystem, $name, $kind, $origin, $providers, $additional, $source, $legacy);
        }

        return array_values($packages);
    }

    private static function thresholds(mixed $value): LifecycleSeverityThresholds
    {
        if ($value === []) {
            return new LifecycleSeverityThresholds;
        }

        if (! is_array($value) || array_is_list($value)) {
            throw new InvalidArgumentException('Lifecycle thresholds must be a mapping.');
        }

        $thresholds = [];

        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Lifecycle thresholds must use string keys.');
            }

            $thresholds[$key] = $item;
        }

        return LifecycleSeverityThresholds::from($thresholds);
    }
}
