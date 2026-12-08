<?php

declare(strict_types=1);

namespace StackScout\Process;

interface ProcessRunner
{
    /**
     * @param  list<string>  $command
     */
    public function run(array $command, string $workingDirectory, int $timeoutSeconds): ProcessResult;
}
