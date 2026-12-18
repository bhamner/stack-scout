<?php

declare(strict_types=1);

namespace StackScout\Composer;

use StackScout\Configuration\CheckDefinition;
use StackScout\Configuration\Duration;
use StackScout\Configuration\Interval;
use StackScout\Contracts\ProjectCheckTemplate;

final class ComposerAuditTemplate implements ProjectCheckTemplate
{
    public function providerId(): string
    {
        return ComposerAuditProvider::ID;
    }

    public function checkId(): string
    {
        return 'security.composer';
    }

    public function manifestNames(): array
    {
        return ['composer.json', 'composer.lock'];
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
            ['composer.json', 'composer.lock'],
            ['scope' => 'all', 'include_dev' => true],
        );
    }
}
