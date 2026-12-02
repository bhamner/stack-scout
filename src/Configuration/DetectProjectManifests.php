<?php

declare(strict_types=1);

namespace StackScout\Configuration;

final class DetectProjectManifests
{
    /**
     * @var list<string>
     */
    private const NAMES = [
        'composer.json',
        'composer.lock',
        'package.json',
        'package-lock.json',
        'npm-shrinkwrap.json',
    ];

    /**
     * @return list<string>
     */
    public function detect(string $projectRoot): array
    {
        $root = realpath($projectRoot);

        if ($root === false || ! is_dir($root)) {
            throw new InvalidConfiguration('Project root must be an existing directory.');
        }

        $found = [];
        $prefix = $root.DIRECTORY_SEPARATOR;

        foreach (self::NAMES as $name) {
            $candidate = $prefix.$name;

            if (! is_file($candidate) || is_link($candidate)) {
                continue;
            }

            $resolved = realpath($candidate);

            if ($resolved !== false && str_starts_with($resolved, $prefix)) {
                $found[] = $name;
            }
        }

        return $found;
    }
}
