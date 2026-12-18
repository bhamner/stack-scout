<?php

declare(strict_types=1);

namespace StackScout\Npm;

use StackScout\Configuration\CheckDefinition;
use StackScout\Configuration\Duration;
use StackScout\Configuration\Interval;
use StackScout\Contracts\ProjectCheckTemplate;

final class NpmAuditTemplate implements ProjectCheckTemplate
{
    public function providerId(): string
    {
        return NpmAuditProvider::ID;
    }

    public function checkId(): string
    {
        return 'security.npm';
    }

    public function manifestNames(): array
    {
        return ['package.json', 'package-lock.json', 'npm-shrinkwrap.json'];
    }

    public function matches(string $projectRoot, array $manifests): bool
    {
        return array_intersect($this->manifestNames(), $manifests) !== [];
    }

    public function definition(): CheckDefinition
    {
        return new CheckDefinition(
            $this->checkId(),
            $this->providerId(),
            true,
            Interval::parse('24h'),
            Duration::parse('30s'),
            ['package.json', 'package-lock.json', 'npm-shrinkwrap.json'],
            ['scope' => 'all', 'include_dev' => true],
        );
    }
}
