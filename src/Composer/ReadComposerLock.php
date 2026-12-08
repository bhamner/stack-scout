<?php

declare(strict_types=1);

namespace StackScout\Composer;

final class ReadComposerLock
{
    public function read(string $lock, string $manifest): ComposerInventory
    {
        $locked = $this->packages($this->document($lock, 'composer_lock_invalid', 'composer.lock is not a supported lock file.'));
        $root = $this->document($manifest, 'composer_manifest_invalid', 'composer.json is not valid.');
        $direct = [];
        $rootConstraints = [];

        foreach (['require', 'require-dev'] as $section) {
            if (! array_key_exists($section, $root)) {
                continue;
            }

            foreach ($this->requirements($root[$section], 'composer_manifest_invalid', 'composer.json is not valid.') as $name => $constraint) {
                if (ComposerPackageName::isPlatform($name) || ! ComposerPackageName::isPackage($name)) {
                    continue;
                }

                $direct[$name] = true;

                if (! isset($rootConstraints[$name])) {
                    $rootConstraints[$name] = $constraint;
                }
            }
        }

        $parents = [];
        $parentConstraints = [];

        foreach ($locked as $package) {
            foreach ($package['requires'] as $name => $constraint) {
                if (ComposerPackageName::isPlatform($name) || ! ComposerPackageName::isPackage($name)) {
                    continue;
                }

                $parents[$name][$package['name']] = $package['name'];
                $parentConstraints[$name][$constraint] = $constraint;
            }
        }

        $packages = [];

        foreach ($locked as $package) {
            $packages[] = new LockedPackage(
                $package['name'],
                $package['version'],
                $package['dev'],
                $package['abandoned'],
                $package['replacement'],
            );
        }

        return new ComposerInventory(
            $packages,
            array_keys($direct),
            $this->strings($parents),
            $this->strings($parentConstraints),
            $rootConstraints,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function document(string $json, string $code, string $message): array
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ComposerScanFailure($code, $message);
        }

        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new ComposerScanFailure($code, $message);
        }

        $map = [];

        foreach ($decoded as $key => $value) {
            if (! is_string($key)) {
                throw new ComposerScanFailure($code, $message);
            }

            $map[$key] = $value;
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return list<array{name: string, version: string, dev: bool, abandoned: bool, replacement: ?string, requires: array<string, string>}>
     */
    private function packages(array $document): array
    {
        if (! array_key_exists('packages', $document)) {
            throw new ComposerScanFailure('composer_lock_invalid', 'composer.lock is not a supported lock file.');
        }

        $packages = [];
        $seen = [];

        foreach ([[false, $document['packages']], [true, $document['packages-dev'] ?? []]] as $pair) {
            $dev = $pair[0] === true;
            $section = $pair[1];

            foreach ($this->entries($section) as $entry) {
                $identity = $entry['name']."\0".$entry['version'];

                if (isset($seen[$identity])) {
                    continue;
                }

                $seen[$identity] = true;
                $entry['dev'] = $dev;
                $packages[] = $entry;
            }
        }

        return $packages;
    }

    /**
     * @return list<array{name: string, version: string, dev: bool, abandoned: bool, replacement: ?string, requires: array<string, string>}>
     */
    private function entries(mixed $section): array
    {
        if (! is_array($section) || ($section !== [] && ! array_is_list($section))) {
            throw new ComposerScanFailure('composer_lock_invalid', 'composer.lock is not a supported lock file.');
        }

        $entries = [];

        foreach ($section as $package) {
            if (! is_array($package) || array_is_list($package)) {
                throw new ComposerScanFailure('composer_lock_invalid', 'composer.lock is not a supported lock file.');
            }

            $name = $package['name'] ?? null;
            $version = $package['version'] ?? null;

            if (! is_string($name) || ! is_string($version) || ! ComposerPackageName::isPackage($name) || $version === '' || str_contains($version, ':')) {
                throw new ComposerScanFailure('composer_lock_invalid', 'composer.lock is not a supported lock file.');
            }

            [$abandoned, $replacement] = $this->abandoned($package['abandoned'] ?? false);
            $entries[] = [
                'name' => $name,
                'version' => $version,
                'dev' => false,
                'abandoned' => $abandoned,
                'replacement' => $replacement,
                'requires' => $this->requirements($package['require'] ?? [], 'composer_lock_invalid', 'composer.lock is not a supported lock file.'),
            ];
        }

        return $entries;
    }

    /**
     * @return array{0: bool, 1: ?string}
     */
    private function abandoned(mixed $value): array
    {
        if ($value === false || $value === null) {
            return [false, null];
        }

        if ($value === true) {
            return [true, null];
        }

        if (is_string($value) && $value !== '' && ! str_contains($value, ':')) {
            return [true, $value];
        }

        throw new ComposerScanFailure('composer_lock_invalid', 'composer.lock is not a supported lock file.');
    }

    /**
     * @return array<string, string>
     */
    private function requirements(mixed $value, string $code, string $message): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new ComposerScanFailure($code, $message);
        }

        $requirements = [];

        foreach ($value as $name => $constraint) {
            if (! is_string($name) || ! is_string($constraint) || $constraint === '') {
                throw new ComposerScanFailure($code, $message);
            }

            $requirements[$name] = $constraint;
        }

        return $requirements;
    }

    /**
     * @param  array<string, array<string, string>>  $groups
     * @return array<string, list<string>>
     */
    private function strings(array $groups): array
    {
        $normalized = [];

        foreach ($groups as $name => $values) {
            $items = array_values($values);
            sort($items);
            $normalized[$name] = $items;
        }

        return $normalized;
    }
}
