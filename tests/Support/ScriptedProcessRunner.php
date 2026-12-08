<?php

declare(strict_types=1);

namespace Tests\Support;

use StackScout\Process\ProcessResult;
use StackScout\Process\ProcessRunner;

final class ScriptedProcessRunner implements ProcessRunner
{
    public int $runs = 0;

    /**
     * @var list<list<string>>
     */
    public array $commands = [];

    /**
     * @var list<string>
     */
    public array $directories = [];

    /**
     * @var list<int>
     */
    public array $timeouts = [];

    /**
     * @var list<array<string, string>|null>
     */
    public array $environments = [];

    public function __construct(private readonly ProcessResult $result) {}

    public function run(array $command, string $workingDirectory, int $timeoutSeconds, ?array $environment = null): ProcessResult
    {
        $this->runs++;
        $this->commands[] = $command;
        $this->directories[] = $workingDirectory;
        $this->timeouts[] = $timeoutSeconds;
        $this->environments[] = $environment;

        return $this->result;
    }
}
