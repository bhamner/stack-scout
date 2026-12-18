<?php

declare(strict_types=1);

namespace StackScout\Configuration;

use StackScout\Engine\ProviderRegistry;
use StackScout\Lifecycle\ModelLifecycleProvider;
use StackScout\Lifecycle\ModelLifecycleTemplate;

final class IncludeDefaultChecks
{
    public function apply(ProjectConfiguration $configuration, ProviderRegistry $providers): ProjectConfiguration
    {
        if (! $providers->has(ModelLifecycleProvider::ID) || isset($configuration->checks['lifecycle.models'])) {
            return $configuration;
        }

        $checks = $configuration->checks;
        $definition = (new ModelLifecycleTemplate)->definition();
        $checks[$definition->id] = $definition;

        return new ProjectConfiguration($configuration->version, $configuration->policy, $checks);
    }
}
