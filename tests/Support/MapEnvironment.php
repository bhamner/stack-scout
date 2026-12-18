<?php

declare(strict_types=1);

namespace Tests\Support;

use StackScout\Http\EnvironmentReader;

final class MapEnvironment implements EnvironmentReader
{
    /**
     * @param  array<string, string>  $values
     */
    public function __construct(private array $values) {}

    public function get(string $name): ?string
    {
        $value = $this->values[$name] ?? null;

        if (! is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }
}
