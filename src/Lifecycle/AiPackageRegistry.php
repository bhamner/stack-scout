<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use StackScout\Registry\IntegrationRegistry;
use StackScout\Registry\RegistryLibrary;

final class AiPackageRegistry
{
    private readonly IntegrationRegistry $registry;

    public function __construct(?IntegrationRegistry $registry = null)
    {
        $this->registry = $registry ?? RegistryLibrary::shared()->current()->registry;
    }

    public function match(string $ecosystem, string $name): ?AiPackage
    {
        return $this->registry->match($ecosystem, $name);
    }
}
