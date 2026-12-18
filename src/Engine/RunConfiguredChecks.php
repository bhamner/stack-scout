<?php

declare(strict_types=1);

namespace StackScout\Engine;

use InvalidArgumentException;
use StackScout\Configuration\IncludeDefaultChecks;
use StackScout\Configuration\InvalidConfiguration;
use StackScout\Configuration\ParseProjectConfiguration;
use StackScout\Contracts\Clock;
use StackScout\Storage\FilesystemCheckLock;
use StackScout\Storage\FilesystemResultStore;

final class RunConfiguredChecks
{
    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly Clock $clock,
        private readonly int $lockWaitSeconds,
    ) {}

    public function execute(string $projectRoot, RunRequest $request): Report
    {
        $configuration = (new IncludeDefaultChecks)->apply(
            (new ParseProjectConfiguration)->parseFile($projectRoot),
            $this->providers,
        );
        $this->providers->assertConfigured($configuration);

        try {
            return (new RunProjectChecks(
                $this->providers,
                new FilesystemResultStore($projectRoot),
                new FilesystemCheckLock($projectRoot, $this->lockWaitSeconds),
                new FingerprintCheckInputs($this->clock),
                $this->clock,
            ))->execute($configuration, $projectRoot, $request);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidConfiguration($exception->getMessage(), previous: $exception);
        }
    }
}
