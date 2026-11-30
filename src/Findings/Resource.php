<?php

declare(strict_types=1);

namespace StackScout\Findings;

use InvalidArgumentException;

final readonly class Resource
{
    public function __construct(
        public ResourceType $type,
        public string $name,
        public ?string $ecosystem = null,
        public ?string $version = null,
        public ?bool $direct = null,
        public ?bool $dev = null,
    ) {
        $this->requireText($name, 'Resource name');
        $this->requireOptionalText($ecosystem, 'Resource ecosystem');
        $this->requireOptionalText($version, 'Resource version');
    }

    private function requireText(string $value, string $label): void
    {
        if ($value === '') {
            throw new InvalidArgumentException($label.' must not be empty.');
        }
    }

    private function requireOptionalText(?string $value, string $label): void
    {
        if ($value === '') {
            throw new InvalidArgumentException($label.' must not be empty.');
        }
    }
}
