<?php

declare(strict_types=1);

namespace StackScout\Http;

final readonly class HttpExchange
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public int $status = 0,
        public string $body = '',
        public bool $timedOut = false,
        public bool $failed = false,
        public bool $tooLarge = false,
        public ?int $retryAfterSeconds = null,
        public array $headers = [],
    ) {}
}
