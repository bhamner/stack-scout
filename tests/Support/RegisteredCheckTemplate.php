<?php

declare(strict_types=1);

namespace Tests\Support;

use StackScout\Configuration\CheckDefinition;
use StackScout\Configuration\Duration;
use StackScout\Configuration\Interval;
use StackScout\Contracts\ProjectCheckTemplate;

final class RegisteredCheckTemplate implements ProjectCheckTemplate
{
    public function __construct(private readonly string $manifest = 'composer.json') {}

    public function providerId(): string
    {
        return SyntheticProvider::ID;
    }

    public function checkId(): string
    {
        return 'example.synthetic';
    }

    public function manifestNames(): array
    {
        return [$this->manifest];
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
            ['composer.lock'],
            ['scope' => 'all', 'include_dev' => true],
        );
    }
}
