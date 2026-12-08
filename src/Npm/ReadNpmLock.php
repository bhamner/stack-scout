<?php

declare(strict_types=1);

namespace StackScout\Npm;

use Composer\Semver\VersionParser;
use JsonException;
use UnexpectedValueException;

final class ReadNpmLock
{
    public function read(string $lock, string $manifest): NpmInventory
    {
        $manifestRequirements = $this->manifestRequirements($manifest);
        $document = $this->document($lock);
        $version = $document['lockfileVersion'] ?? null;

        if ($version !== 2 && $version !== 3) {
            throw new NpmScanFailure('npm_lock_unsupported', 'The lockfile version is not supported. Supported versions are 2 and 3.');
        }

        if (! array_key_exists('packages', $document)) {
            throw new NpmScanFailure('npm_lock_invalid', 'package lock is not a supported lockfile.');
        }

        return $this->inventory($document['packages'], $manifestRequirements);
    }

    /**
     * @param  array<string, string>  $manifestRequirements
     */
    private function inventory(mixed $packages, array $manifestRequirements): NpmInventory
    {
        $entries = $this->entries($packages);
        $constraintsByPath = [];
        $installed = [];

        foreach ($entries as $path => $entry) {
            if (array_key_exists('link', $entry) && $entry['link'] === true) {
                continue;
            }

            $requirements = $this->requirements($entry, 'npm_lock_invalid');
            $constraintsByPath[$path] = $requirements;

            if ($path !== '' && ! str_contains($path, 'node_modules/')) {
                continue;
            }

            if ($path === '') {
                continue;
            }

            $installed[] = $this->installed($path, $entry);
        }

        $rootConstraints = $manifestRequirements;

        foreach ($constraintsByPath[''] ?? [] as $name => $constraint) {
            $rootConstraints[$name] = $constraint;
        }

        ksort($rootConstraints);
        $resolved = $this->resolvedConstraints($installed, $constraintsByPath, $entries);
        $topLevel = [];

        foreach ($installed as $package) {
            if ($package['top']) {
                $topLevel[$package['name']] = true;
            }
        }

        $merged = [];
        $paths = [];

        foreach ($installed as $package) {
            $identity = $package['name']."\0".$package['version'];
            $paths[$package['path']] = $identity;
            $parentPath = $this->parentPath($package['path']);
            $parent = $parentPath === '' ? null : $this->nameAt($parentPath, $installed);
            $direct = $this->direct($package, $rootConstraints, $constraintsByPath, isset($topLevel[$package['name']]));
            $incoming = $resolved[$package['path']];

            if (! isset($merged[$identity])) {
                $merged[$identity] = [
                    'name' => $package['name'],
                    'version' => $package['version'],
                    'dev' => $package['dev'],
                    'direct' => $direct,
                    'deprecated' => $package['deprecated'],
                    'parents' => $parent === null ? [] : [$parent => $parent],
                    'constraints' => array_fill_keys($incoming['constraints'], true),
                    'established' => $incoming['established'],
                ];

                continue;
            }

            $merged[$identity]['dev'] = $merged[$identity]['dev'] && $package['dev'];
            $merged[$identity]['direct'] = $this->mergeDirect($merged[$identity]['direct'], $direct);
            $merged[$identity]['established'] = $merged[$identity]['established'] && $incoming['established'];

            if ($merged[$identity]['deprecated'] === null) {
                $merged[$identity]['deprecated'] = $package['deprecated'];
            }

            if ($parent !== null) {
                $merged[$identity]['parents'][$parent] = $parent;
            }

            foreach ($incoming['constraints'] as $constraint) {
                $merged[$identity]['constraints'][$constraint] = true;
            }
        }

        $packages = [];

        foreach ($merged as $package) {
            $parents = array_keys($package['parents']);
            $constraints = array_keys($package['constraints']);
            sort($parents);
            sort($constraints);
            $packages[] = new LockedNpmPackage(
                $package['name'],
                $package['version'],
                $package['dev'],
                $package['direct'],
                $package['deprecated'],
                $parents,
                $constraints,
                $package['established'] && $constraints !== [],
            );
        }

        return new NpmInventory($packages, $paths);
    }

    /**
     * @param  list<array{path: string, name: string, version: string, dev: bool, deprecated: ?string, top: bool}>  $installed
     * @param  array<string, array<string, string>>  $constraintsByPath
     * @param  array<string, array<string, mixed>>  $entries
     * @return array<string, array{constraints: list<string>, established: bool}>
     */
    private function resolvedConstraints(array $installed, array $constraintsByPath, array $entries): array
    {
        $present = [];

        foreach ($installed as $package) {
            $present[$package['path']] = true;
        }

        /** @var list<array{0: string, 1: string, 2: string}> $edges */
        $edges = [];

        foreach ($constraintsByPath as $from => $requirements) {
            foreach ($requirements as $name => $constraint) {
                $edges[] = [$from, $name, $constraint];
            }
        }

        foreach ($entries as $path => $entry) {
            if (array_key_exists('link', $entry) && $entry['link'] === true) {
                continue;
            }

            foreach ($this->fieldRequirements($entry, 'peerDependencies') as $name => $constraint) {
                $edges[] = [$path, $name, $constraint];
            }
        }

        $constraints = [];
        $established = [];

        foreach ($edges as [$from, $name, $constraint]) {
            $resolved = $this->resolve($from, $name, $present);

            if ($resolved === null) {
                continue;
            }

            if (! $this->comparable($constraint)) {
                $established[$resolved] = false;

                continue;
            }

            $constraints[$resolved][$constraint] = $constraint;

            if (! array_key_exists($resolved, $established)) {
                $established[$resolved] = true;
            }
        }

        $resolved = [];

        foreach (array_keys($present) as $path) {
            $values = array_values($constraints[$path] ?? []);
            sort($values);
            $resolved[$path] = [
                'constraints' => $values,
                'established' => ($established[$path] ?? false) === true && $values !== [],
            ];
        }

        return $resolved;
    }

    /**
     * @param  array<string, true>  $installed
     */
    private function resolve(string $from, string $name, array $installed): ?string
    {
        $directory = $from;

        while (true) {
            $candidate = ($directory === '' ? 'node_modules/' : $directory.'/node_modules/').$name;

            if (isset($installed[$candidate])) {
                return $candidate;
            }

            if ($directory === '') {
                return null;
            }

            $slash = strrpos($directory, '/');
            $directory = $slash === false ? '' : substr($directory, 0, $slash);
        }
    }

    private function comparable(string $constraint): bool
    {
        $constraint = trim($constraint);

        if ($constraint === '' || preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:/', $constraint) === 1) {
            return false;
        }

        $normalized = (new NormalizeNpmRange)->toComposer($constraint);

        if ($normalized === null || trim($normalized) === '') {
            return false;
        }

        try {
            (new VersionParser)->parseConstraints($normalized);

            return true;
        } catch (UnexpectedValueException) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, string>
     */
    private function fieldRequirements(array $entry, string $field): array
    {
        if (! array_key_exists($field, $entry) || $entry[$field] === null) {
            return [];
        }

        return $this->requirementMap($entry[$field], 'npm_lock_invalid');
    }

    /**
     * @param  array{path: string, name: string, version: string, dev: bool, deprecated: ?string, top: bool}  $package
     * @param  array<string, string>  $rootConstraints
     * @param  array<string, array<string, string>>  $constraintsByPath
     */
    private function direct(array $package, array $rootConstraints, array $constraintsByPath, bool $hasTopLevel): ?bool
    {
        $declared = isset($rootConstraints[$package['name']]) || $this->declared($package['name'], $constraintsByPath);

        if ($package['top']) {
            return $declared;
        }

        if ($declared && ! $hasTopLevel) {
            return null;
        }

        return false;
    }

    /**
     * @param  array<string, array<string, string>>  $constraintsByPath
     */
    private function declared(string $name, array $constraintsByPath): bool
    {
        foreach ($constraintsByPath as $path => $requirements) {
            if ($path !== '' && ! str_contains($path, 'node_modules/') && isset($requirements[$name])) {
                return true;
            }
        }

        return false;
    }

    private function mergeDirect(?bool $left, ?bool $right): ?bool
    {
        if ($left === true || $right === true) {
            return true;
        }

        if ($left === null || $right === null) {
            return null;
        }

        return false;
    }

    /**
     * @param  list<array{path: string, name: string, version: string, dev: bool, deprecated: ?string, top: bool}>  $installed
     */
    private function nameAt(string $path, array $installed): ?string
    {
        foreach ($installed as $package) {
            if ($package['path'] === $path) {
                return $package['name'];
            }
        }

        return null;
    }

    private function parentPath(string $path): string
    {
        $position = strrpos($path, '/node_modules/');

        if ($position === false) {
            return '';
        }

        return substr($path, 0, $position);
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{path: string, name: string, version: string, dev: bool, deprecated: ?string, top: bool}
     */
    private function installed(string $path, array $entry): array
    {
        if (str_contains($path, '..')) {
            throw new NpmScanFailure('npm_lock_invalid', 'package lock is not a supported lockfile.');
        }

        $name = $this->name($path, $entry['name'] ?? null);
        $version = $entry['version'] ?? null;

        if (! is_string($version) || preg_match('/^[0-9][^\s:*]*$/', $version) !== 1 || str_contains($version, ':')) {
            throw new NpmScanFailure('npm_lock_invalid', 'package lock is not a supported lockfile.');
        }

        if (array_key_exists('dev', $entry) && ! is_bool($entry['dev'])) {
            throw new NpmScanFailure('npm_lock_invalid', 'package lock is not a supported lockfile.');
        }

        return [
            'path' => $path,
            'name' => $name,
            'version' => $version,
            'dev' => ($entry['dev'] ?? false) === true,
            'deprecated' => $this->deprecated($entry['deprecated'] ?? null),
            'top' => $path === 'node_modules/'.$name,
        ];
    }

    private function name(string $path, mixed $recorded): string
    {
        $derived = $this->nameFromPath($path);

        if (is_string($recorded)) {
            if (! NpmPackageName::isPackage($recorded) || ($derived !== null && $derived !== $recorded)) {
                throw new NpmScanFailure('npm_lock_invalid', 'package lock is not a supported lockfile.');
            }

            return $recorded;
        }

        if ($recorded !== null || $derived === null) {
            throw new NpmScanFailure('npm_lock_invalid', 'package lock is not a supported lockfile.');
        }

        return $derived;
    }

    private function nameFromPath(string $path): ?string
    {
        $position = strrpos($path, 'node_modules/');

        if ($position === false) {
            return null;
        }

        $rest = substr($path, $position + strlen('node_modules/'));

        if (str_starts_with($rest, '@')) {
            if (substr_count($rest, '/') !== 1) {
                return null;
            }
        } elseif (str_contains($rest, '/')) {
            return null;
        }

        if (! NpmPackageName::isPackage($rest)) {
            return null;
        }

        return $rest;
    }

    private function deprecated(mixed $value): ?string
    {
        if ($value === null || $value === false) {
            return null;
        }

        if (! is_string($value)) {
            throw new NpmScanFailure('npm_lock_invalid', 'package lock is not a supported lockfile.');
        }

        $value = trim(preg_replace('/\s+/', ' ', $value) ?? $value);

        return $value === '' ? null : $value;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function entries(mixed $value): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new NpmScanFailure('npm_lock_invalid', 'package lock is not a supported lockfile.');
        }

        $entries = [];

        foreach ($value as $path => $entry) {
            if (! is_string($path) || ! is_array($entry) || ($entry !== [] && array_is_list($entry))) {
                throw new NpmScanFailure('npm_lock_invalid', 'package lock is not a supported lockfile.');
            }

            $mapped = [];

            foreach ($entry as $key => $item) {
                if (! is_string($key)) {
                    throw new NpmScanFailure('npm_lock_invalid', 'package lock is not a supported lockfile.');
                }

                $mapped[$key] = $item;
            }

            $entries[$path] = $mapped;
        }

        return $entries;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, string>
     */
    private function requirements(array $entry, string $code): array
    {
        $requirements = [];

        foreach (['dependencies', 'devDependencies', 'optionalDependencies'] as $field) {
            if (! array_key_exists($field, $entry) || $entry[$field] === null) {
                continue;
            }

            foreach ($this->requirementMap($entry[$field], $code) as $name => $constraint) {
                $requirements[$name] = $constraint;
            }
        }

        ksort($requirements);

        return $requirements;
    }

    /**
     * @return array<string, string>
     */
    private function manifestRequirements(string $manifest): array
    {
        try {
            $decoded = json_decode($manifest, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new NpmScanFailure('npm_manifest_invalid', 'package.json is not valid JSON.');
        }

        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new NpmScanFailure('npm_manifest_invalid', 'package.json is not a JSON object.');
        }

        $mapped = [];

        foreach ($decoded as $key => $value) {
            if (! is_string($key)) {
                throw new NpmScanFailure('npm_manifest_invalid', 'package.json is not a JSON object.');
            }

            $mapped[$key] = $value;
        }

        return $this->requirements($mapped, 'npm_manifest_invalid');
    }

    /**
     * @return array<string, string>
     */
    private function requirementMap(mixed $value, string $code): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new NpmScanFailure($code, 'A dependency map is invalid.');
        }

        $requirements = [];

        foreach ($value as $name => $constraint) {
            if (! is_string($name) || ! NpmPackageName::isPackage($name) || ! is_string($constraint) || trim($constraint) === '') {
                throw new NpmScanFailure($code, 'A dependency requirement is invalid.');
            }

            $requirements[$name] = trim($constraint);
        }

        return $requirements;
    }

    /**
     * @return array<string, mixed>
     */
    private function document(string $lock): array
    {
        try {
            $decoded = json_decode($lock, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new NpmScanFailure('npm_lock_invalid', 'package lock is not valid JSON.');
        }

        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new NpmScanFailure('npm_lock_invalid', 'package lock is not a JSON object.');
        }

        $document = [];

        foreach ($decoded as $key => $value) {
            if (! is_string($key)) {
                throw new NpmScanFailure('npm_lock_invalid', 'package lock is not a JSON object.');
            }

            $document[$key] = $value;
        }

        return $document;
    }
}
