<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use StackScout\Configuration\CheckDefinition;
use StackScout\Configuration\Duration;
use StackScout\Configuration\Interval;
use StackScout\Contracts\ProjectCheckTemplate;

final class ModelLifecycleTemplate implements ProjectCheckTemplate
{
    public function providerId(): string
    {
        return ModelLifecycleProvider::ID;
    }

    public function checkId(): string
    {
        return 'lifecycle.models';
    }

    public function manifestNames(): array
    {
        return ['composer.json', 'package.json'];
    }

    public function matches(string $projectRoot, array $manifests): bool
    {
        if (array_intersect($this->manifestNames(), $manifests) === []) {
            return false;
        }

        $discovery = (new DiscoverAiIntegrations)->discover($projectRoot);

        return $discovery->readable && $discovery->integrations !== [];
    }

    public function definition(): CheckDefinition
    {
        return new CheckDefinition(
            $this->checkId(),
            $this->providerId(),
            true,
            Interval::parse('24h'),
            Duration::parse('15s'),
            ['composer.json', 'package.json'],
            [],
        );
    }
}
