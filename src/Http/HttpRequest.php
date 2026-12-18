<?php

declare(strict_types=1);

namespace StackScout\Http;

use InvalidArgumentException;

final readonly class HttpRequest
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public string $method,
        public string $url,
        public array $headers,
        public int $timeoutSeconds,
    ) {
        if ($method !== 'GET') {
            throw new InvalidArgumentException('Lifecycle requests must be GET.');
        }

        if (preg_match('#^https://#', $url) !== 1) {
            throw new InvalidArgumentException('Lifecycle requests must use https.');
        }

        if ($timeoutSeconds < 1) {
            throw new InvalidArgumentException('Timeout must be at least one second.');
        }
    }
}
