<?php

declare(strict_types=1);

namespace StackScout\Configuration;

use InvalidArgumentException;

final readonly class RelativePath
{
    private function __construct(public string $value) {}

    public static function parse(string $path): self
    {
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\') || str_contains($path, ':') || str_starts_with($path, '/')) {
            throw new InvalidArgumentException('Path must be a project-relative file path.');
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidArgumentException('Path must be a project-relative file path.');
            }
        }

        return new self($path);
    }
}
