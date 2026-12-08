<?php

declare(strict_types=1);

namespace StackScout\Engine;

use InvalidArgumentException;
use JsonException;
use StackScout\Configuration\RelativePath;

final readonly class InputFingerprint
{
    public const SCHEMA = 2;

    private function __construct(public string $value) {}

    /**
     * @param  array<string, mixed>  $options
     * @param  list<string>  $paths
     * @param  array<string, string>  $factors
     */
    public static function from(
        string $projectRoot,
        string $checkId,
        string $providerId,
        string $providerRevision,
        array $options,
        array $paths,
        array $factors = [],
    ): self {
        $root = self::root($projectRoot);
        $files = [];

        foreach (self::paths($paths) as $path) {
            $files[$path] = self::file($root, $path);
        }

        $payload = [
            'check' => $checkId,
            'factors' => self::normalize($factors),
            'files' => $files,
            'options' => self::normalize($options),
            'project' => $root,
            'provider' => [
                'id' => $providerId,
                'revision' => $providerRevision,
            ],
            'schema' => self::SCHEMA,
        ];

        try {
            $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Fingerprint options must be JSON values.', previous: $exception);
        }

        return new self(hash('sha256', $encoded));
    }

    /**
     * @param  list<string>  $paths
     * @return list<string>
     */
    private static function paths(array $paths): array
    {
        $unique = [];

        foreach ($paths as $path) {
            $unique[RelativePath::parse($path)->value] = true;
        }

        $sorted = array_keys($unique);
        sort($sorted);

        return $sorted;
    }

    /**
     * @return array{state: string, sha256?: string}
     */
    private static function file(string $root, string $relative): array
    {
        $candidate = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);

        if (! file_exists($candidate) && ! is_link($candidate)) {
            return ['state' => 'missing'];
        }

        $resolved = realpath($candidate);
        $prefix = $root.DIRECTORY_SEPARATOR;

        if ($resolved === false || ! str_starts_with($resolved, $prefix) || ! is_file($resolved)) {
            throw new InvalidArgumentException($relative.': Path must stay inside the project and name a file.');
        }

        $hash = hash_file('sha256', $resolved);

        if ($hash === false) {
            throw new InvalidArgumentException($relative.': File could not be read.');
        }

        return ['sha256' => $hash, 'state' => 'present'];
    }

    private static function root(string $projectRoot): string
    {
        $root = realpath($projectRoot);

        if ($root === false || ! is_dir($root)) {
            throw new InvalidArgumentException('Project root must be an existing directory.');
        }

        return $root;
    }

    private static function normalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            if (is_string($value) || is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                return $value;
            }

            throw new InvalidArgumentException('Fingerprint options must be JSON values.');
        }

        if (array_is_list($value)) {
            $list = [];

            foreach ($value as $item) {
                $list[] = self::normalize($item);
            }

            return $list;
        }

        $sorted = $value;
        ksort($sorted);
        $map = [];

        foreach ($sorted as $key => $item) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Fingerprint options must use string keys.');
            }

            $map[$key] = self::normalize($item);
        }

        return $map;
    }
}
