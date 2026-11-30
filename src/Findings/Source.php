<?php

declare(strict_types=1);

namespace StackScout\Findings;

use InvalidArgumentException;

final readonly class Source
{
    public function __construct(
        public string $name,
        public ?string $url = null,
    ) {
        if ($name === '') {
            throw new InvalidArgumentException('Source name must not be empty.');
        }

        if ($url === '') {
            throw new InvalidArgumentException('Source URL must not be empty.');
        }

        if ($url !== null && preg_match('#^https?://#', $url) !== 1) {
            throw new InvalidArgumentException('Source URL must be an http or https URL.');
        }
    }
}
