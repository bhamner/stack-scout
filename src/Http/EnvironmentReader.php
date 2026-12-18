<?php

declare(strict_types=1);

namespace StackScout\Http;

interface EnvironmentReader
{
    public function get(string $name): ?string;
}
