<?php

declare(strict_types=1);

namespace StackScout\Npm;

final class NpmPackageName
{
    public static function isPackage(string $name): bool
    {
        if (str_contains($name, '..') || str_contains($name, ':')) {
            return false;
        }

        return preg_match('/^(?:@[a-z0-9][a-z0-9._-]*\/)?[a-z0-9][a-z0-9._-]*$/', $name) === 1;
    }
}
