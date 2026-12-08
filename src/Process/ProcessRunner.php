<?php

declare(strict_types=1);

namespace StackScout\Process;

interface ProcessRunner
{
    /**
     * @param  list<string>  $command
     * @param  array<string, string>|null  $environment  Null inherits the current environment.
     */
    public function run(array $command, string $workingDirectory, int $timeoutSeconds, ?array $environment = null): ProcessResult;
}
