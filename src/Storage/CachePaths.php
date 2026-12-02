<?php

declare(strict_types=1);

namespace StackScout\Storage;

final class CachePaths
{
    public string $root;

    public function __construct(string $projectRoot)
    {
        $root = realpath($projectRoot);

        if ($root === false || ! is_dir($root)) {
            throw new StorageFailure('Project root must be an existing directory.');
        }

        $this->root = $root;
    }

    public function existingRecord(string $checkId): ?string
    {
        $directory = $this->descend(['.stack-scout', 'cache', 'v1'], false);

        if (! is_dir($directory)) {
            return null;
        }

        return $this->existingFile($directory, $checkId, 'json');
    }

    public function record(string $checkId): string
    {
        return $this->file($this->descend(['.stack-scout', 'cache', 'v1'], true), $checkId, 'json');
    }

    public function existingLock(string $checkId): ?string
    {
        $directory = $this->descend(['.stack-scout', 'locks'], false);

        if (! is_dir($directory)) {
            return null;
        }

        return $this->existingFile($directory, $checkId, 'lock');
    }

    public function lock(string $checkId): string
    {
        return $this->file($this->descend(['.stack-scout', 'locks'], true), $checkId, 'lock');
    }

    public function name(string $checkId, string $extension): string
    {
        $this->checkId($checkId);

        return hash('sha256', $checkId).'.'.$extension;
    }

    /**
     * @param  list<string>  $segments
     */
    private function descend(array $segments, bool $create): string
    {
        $path = $this->root;

        foreach ($segments as $segment) {
            $path .= DIRECTORY_SEPARATOR.$segment;

            if (is_link($path)) {
                throw new StorageFailure('Cache path must not be a symlink.');
            }

            if (is_dir($path)) {
                continue;
            }

            if (file_exists($path)) {
                throw new StorageFailure('Cache path is not a directory.');
            }

            if (! $create) {
                return $path;
            }

            if (! mkdir($path, 0700) && ! is_dir($path)) {
                throw new StorageFailure('Cache directory could not be created.');
            }

            chmod($path, 0700);
        }

        return $path;
    }

    private function existingFile(string $directory, string $checkId, string $extension): ?string
    {
        $path = $directory.DIRECTORY_SEPARATOR.$this->name($checkId, $extension);

        if (is_link($path)) {
            throw new StorageFailure('Cache file must not be a symlink.');
        }

        return is_file($path) ? $path : null;
    }

    private function file(string $directory, string $checkId, string $extension): string
    {
        $realDirectory = realpath($directory);
        $prefix = $this->root.DIRECTORY_SEPARATOR;

        if ($realDirectory === false || ! str_starts_with($realDirectory, $prefix)) {
            throw new StorageFailure('Cache path escapes the project.');
        }

        return $realDirectory.DIRECTORY_SEPARATOR.$this->name($checkId, $extension);
    }

    private function checkId(string $checkId): void
    {
        if (preg_match('/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$/', $checkId) !== 1) {
            throw new StorageFailure('Check id is invalid.');
        }
    }
}
