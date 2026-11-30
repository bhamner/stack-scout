<?php

declare(strict_types=1);

namespace StackScout\Engine;

use InvalidArgumentException;
use StackScout\Configuration\InvalidConfiguration;
use StackScout\Configuration\ProjectConfiguration;
use StackScout\Contracts\CheckProvider;

final class ProviderRegistry
{
    /**
     * @var array<string, CheckProvider>
     */
    private array $providers;

    /**
     * @param  list<CheckProvider>  $providers
     */
    public function __construct(array $providers)
    {
        $indexed = [];

        foreach ($providers as $provider) {
            $id = $provider->id();

            if (isset($indexed[$id])) {
                throw new InvalidArgumentException('Duplicate provider ['.$id.'].');
            }

            $indexed[$id] = $provider;
        }

        $this->providers = $indexed;
    }

    public function has(string $id): bool
    {
        return isset($this->providers[$id]);
    }

    public function get(string $id): CheckProvider
    {
        return $this->providers[$id] ?? throw new InvalidConfiguration('Unknown provider ['.$id.'].');
    }

    public function assertConfigured(ProjectConfiguration $configuration): void
    {
        foreach ($configuration->checks as $check) {
            if (! $this->has($check->provider)) {
                throw new InvalidConfiguration('checks.'.$check->id.': Unknown provider ['.$check->provider.'].');
            }

            try {
                $this->providers[$check->provider]->validateOptions($check->options);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidConfiguration('checks.'.$check->id.'.options: '.$exception->getMessage(), previous: $exception);
            }
        }
    }
}
