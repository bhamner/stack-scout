<?php

declare(strict_types=1);

namespace StackScout\Composer;

final class ComposerPackageName
{
    public static function isPlatform(string $name): bool
    {
        return $name === 'php'
            || $name === 'php-64bit'
            || $name === 'hhvm'
            || $name === 'composer'
            || $name === 'composer-plugin-api'
            || $name === 'composer-runtime-api'
            || str_starts_with($name, 'ext-')
            || str_starts_with($name, 'lib-');
    }

    public static function isPackage(string $name): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9_.-]*\/[a-z0-9][a-z0-9_.-]*$/i', $name) === 1
            && ! str_contains($name, '..')
            && ! str_contains($name, ':');
    }
}
