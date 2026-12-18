<?php

declare(strict_types=1);

namespace StackScout\Project;

final class ReadProjectFile
{
    public static function contents(string $root, string $name): ?string
    {
        $canonical = realpath($root);

        if ($canonical === false || ! is_dir($canonical)) {
            throw new ProjectFileException('project_file_invalid', 'Project root must be an existing directory.');
        }

        $code = match ($name) {
            'composer.json' => 'composer_manifest_invalid',
            'package.json' => 'npm_manifest_invalid',
            '.env' => 'dotenv_invalid',
            default => 'project_file_invalid',
        };
        $path = $canonical.DIRECTORY_SEPARATOR.$name;

        if (! file_exists($path) && ! is_link($path)) {
            return null;
        }

        if (is_link($path)) {
            $resolved = realpath($path);
            $prefix = $canonical.DIRECTORY_SEPARATOR;

            if ($resolved === false || ! str_starts_with($resolved, $prefix) || ! is_file($resolved)) {
                throw new ProjectFileException($code, $name.' is not inside the project.');
            }

            $path = $resolved;
        }

        if (! is_file($path)) {
            throw new ProjectFileException($code, $name.' is not a file.');
        }

        $size = filesize($path);

        if ($size === false || $size > 8388608) {
            throw new ProjectFileException($code, $name.' could not be read.');
        }

        $contents = file_get_contents($path);

        if (! is_string($contents)) {
            throw new ProjectFileException($code, $name.' could not be read.');
        }

        return $contents;
    }
}
