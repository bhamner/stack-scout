<?php

declare(strict_types=1);

namespace StackScout\Process;

final readonly class ProcessResult
{
    public function __construct(
        public int $exitCode,
        public string $stdout,
        public string $stderr,
        public bool $timedOut,
        public bool $notFound,
        public bool $tooLarge = false,
    ) {}
}
