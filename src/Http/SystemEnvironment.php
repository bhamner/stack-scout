<?php

declare(strict_types=1);

namespace StackScout\Http;

final class SystemEnvironment implements EnvironmentReader
{
    public function get(string $name): ?string
    {
        $value = getenv($name);

        if (! is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }
}
