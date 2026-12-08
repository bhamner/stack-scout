<?php

declare(strict_types=1);

namespace StackScout\Process;

final class ProcOpenRunner implements ProcessRunner
{
    public const MAX_BYTES = 1048576;

    public function run(array $command, string $workingDirectory, int $timeoutSeconds, ?array $environment = null): ProcessResult
    {
        if ($command === [] || $timeoutSeconds < 1 || ! is_dir($workingDirectory)) {
            return new ProcessResult(127, '', '', false, true);
        }

        $pipes = [];
        set_error_handler(static fn (int $severity, string $message): bool => true);

        try {
            $process = proc_open($command, [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes, $workingDirectory, $environment, ['bypass_shell' => true]);
        } finally {
            restore_error_handler();
        }

        if (! is_resource($process) || ! isset($pipes[0], $pipes[1], $pipes[2]) || ! is_resource($pipes[0]) || ! is_resource($pipes[1]) || ! is_resource($pipes[2])) {
            return new ProcessResult(127, '', '', false, true);
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $timeoutSeconds;
        $timedOut = false;
        $tooLarge = false;

        while (true) {
            $stdout .= $this->read($pipes[1]);
            $stderr .= $this->read($pipes[2]);

            if (strlen($stdout) > self::MAX_BYTES || strlen($stderr) > self::MAX_BYTES) {
                $tooLarge = true;
                proc_terminate($process, 9);
                break;
            }

            $status = proc_get_status($process);

            if ($status['running'] !== true) {
                break;
            }

            if (microtime(true) >= $deadline) {
                $timedOut = true;
                proc_terminate($process, 9);
                break;
            }

            usleep(10000);
        }

        $stdout .= $this->read($pipes[1]);
        $stderr .= $this->read($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if ($tooLarge) {
            return new ProcessResult($exitCode, '', '', false, false, true);
        }

        return new ProcessResult($exitCode, $stdout, $stderr, $timedOut, $exitCode === 127);
    }

    /**
     * @param  resource  $pipe
     */
    private function read($pipe): string
    {
        $chunk = stream_get_contents($pipe);

        return is_string($chunk) ? $chunk : '';
    }
}
