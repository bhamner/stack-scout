<?php

declare(strict_types=1);

namespace StackScout\Registry;

use JsonException;
use StackScout\Lifecycle\AiPackage;

final readonly class IntegrationRegistry
{
    /**
     * @param  list<RegistryProvider>  $providers
     * @param  list<AiPackage>  $packages
     */
    public function __construct(
        public int $schemaVersion,
        public string $version,
        public array $providers,
        public array $packages,
    ) {}

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        $ids = [];

        foreach ($this->providers as $provider) {
            $ids[] = $provider->id;
        }

        return $ids;
    }

    public function has(string $id): bool
    {
        return $this->provider($id) instanceof RegistryProvider;
    }

    public function label(string $id): string
    {
        return $this->provider($id)->name ?? $id;
    }

    public function example(string $id): string
    {
        return $this->provider($id)->modelExample ?? 'model-id';
    }

    /**
     * @return list<string>
     */
    public function modelVariables(string $id): array
    {
        return $this->provider($id)->modelVariables ?? [];
    }

    public function match(string $ecosystem, string $name): ?AiPackage
    {
        $normalized = $ecosystem === 'composer' ? strtolower($name) : $name;

        foreach ($this->packages as $package) {
            $packageName = $package->ecosystem === 'composer' ? strtolower($package->name) : $package->name;

            if ($package->ecosystem === $ecosystem && $packageName === $normalized) {
                return $package;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $providers
     * @return list<string>
     */
    public function ordered(array $providers): array
    {
        $wanted = [];

        foreach ($providers as $provider) {
            $wanted[$provider] = true;
        }

        $ordered = [];

        foreach ($this->ids() as $provider) {
            if (isset($wanted[$provider])) {
                $ordered[] = $provider;
                unset($wanted[$provider]);
            }
        }

        foreach (array_keys($wanted) as $provider) {
            $ordered[] = $provider;
        }

        return $ordered;
    }

    /**
     * @param  list<AiPackage>  $packages
     * @param  array<string, list<string>>  $variables
     */
    public function withAdditions(array $packages, array $variables): self
    {
        $providers = $this->providers;
        $indexed = [];

        foreach ($providers as $index => $provider) {
            $extra = $variables[$provider->id] ?? [];
            unset($variables[$provider->id]);

            if ($extra === []) {
                continue;
            }

            $names = $provider->modelVariables;

            foreach ($extra as $name) {
                if (! in_array($name, $names, true)) {
                    $names[] = $name;
                }
            }

            $providers[$index] = new RegistryProvider($provider->id, $provider->name, $names, $provider->modelExample);
        }

        if ($variables !== []) {
            throw new RegistryRejected('Project registry override names an unknown provider.');
        }

        $merged = $this->packages;

        foreach ($packages as $package) {
            if ($this->match($package->ecosystem, $package->name) instanceof AiPackage) {
                throw new RegistryRejected('Project registry overrides cannot replace a bundled package.');
            }

            foreach ($package->providers as $provider) {
                if (! $this->has($provider)) {
                    throw new RegistryRejected('Project registry override names an unknown provider.');
                }
            }

            $merged[] = $package;
        }

        return new self($this->schemaVersion, $this->version, $providers, $merged);
    }

    public function contentHash(): string
    {
        $providers = [];

        foreach ($this->providers as $provider) {
            $providers[] = [
                'example' => $provider->modelExample,
                'id' => $provider->id,
                'name' => $provider->name,
                'variables' => $provider->modelVariables,
            ];
        }

        $packages = [];

        foreach ($this->packages as $package) {
            $packages[] = [
                'additional' => $package->additionalProvidersUnmonitored,
                'ecosystem' => $package->ecosystem,
                'kind' => $package->kind->value,
                'legacy' => $package->legacy,
                'name' => $package->name,
                'origin' => $package->origin->value,
                'providers' => $package->providers,
            ];
        }

        try {
            $encoded = json_encode([
                'packages' => $packages,
                'providers' => $providers,
                'schema_version' => $this->schemaVersion,
                'version' => $this->version,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new RegistryRejected('Registry content could not be hashed.', previous: $exception);
        }

        return hash('sha256', $encoded);
    }

    private function provider(string $id): ?RegistryProvider
    {
        foreach ($this->providers as $provider) {
            if ($provider->id === $id) {
                return $provider;
            }
        }

        return null;
    }
}
