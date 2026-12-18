<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use StackScout\Engine\Diagnostic;
use StackScout\Project\ProjectFileException;
use StackScout\Project\ReadProjectFile;
use StackScout\Registry\IntegrationRegistry;

final class DiscoverAiIntegrations
{
    public function __construct(
        private readonly AiPackageRegistry $registry = new AiPackageRegistry,
        private readonly ReadDeclaredDependencies $dependencies = new ReadDeclaredDependencies,
    ) {}

    public function discover(string $projectRoot, ?IntegrationRegistry $registry = null): AiDiscovery
    {
        $packages = $registry instanceof IntegrationRegistry ? new AiPackageRegistry($registry) : $this->registry;
        try {
            $composer = ReadProjectFile::contents($projectRoot, 'composer.json');
            $npm = ReadProjectFile::contents($projectRoot, 'package.json');
        } catch (ProjectFileException $exception) {
            return AiDiscovery::unreadable(new Diagnostic($exception->diagnosticCode, $exception->getMessage()));
        }

        $declared = [];

        if ($composer !== null) {
            $parsed = $this->dependencies->composer($composer);

            if ($parsed->failure !== null) {
                return AiDiscovery::unreadable($parsed->failure);
            }

            $declared = [...$declared, ...$parsed->dependencies];
        }

        if ($npm !== null) {
            $parsed = $this->dependencies->npm($npm);

            if ($parsed->failure !== null) {
                return AiDiscovery::unreadable($parsed->failure);
            }

            $declared = [...$declared, ...$parsed->dependencies];
        }

        $integrations = [];

        foreach ($declared as $dependency) {
            $package = $packages->match($dependency->ecosystem, $dependency->name);

            if ($package === null) {
                continue;
            }

            $integrations[] = new AiIntegration(
                $dependency->ecosystem,
                $dependency->name,
                $package->kind,
                $package->origin,
                $package->providers,
                $dependency->dev,
                $dependency->optional,
                $package->additionalProvidersUnmonitored,
                $package->sourceUrl,
                $package->legacy,
            );
        }

        usort($integrations, function (AiIntegration $left, AiIntegration $right): int {
            $byEcosystem = $left->ecosystem <=> $right->ecosystem;

            return $byEcosystem !== 0 ? $byEcosystem : $left->package <=> $right->package;
        });

        return AiDiscovery::found($integrations);
    }
}
