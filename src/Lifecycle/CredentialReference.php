<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use InvalidArgumentException;

final readonly class CredentialReference
{
    public function __construct(public string $variable) {}

    public static function parse(string $value): self
    {
        if (preg_match('/^env:([A-Za-z_][A-Za-z0-9_]{0,127})$/', $value, $matches) !== 1) {
            throw new InvalidArgumentException('Credential reference must use env:VARIABLE_NAME.');
        }

        return new self($matches[1]);
    }
}
