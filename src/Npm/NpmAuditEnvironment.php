<?php

declare(strict_types=1);

namespace StackScout\Npm;

use InvalidArgumentException;

final class NpmAuditEnvironment
{
    /**
     * Environment variables that change which dependency types or workspaces npm audits.
     * They are removed so the explicit audit flags are the coverage contract.
     *
     * @var list<string>
     */
    private const STRIPPED = [
        'node_env',
        'npm_config_also',
        'npm_config_dev',
        'npm_config_global',
        'npm_config_include',
        'npm_config_include_workspace_root',
        'npm_config_omit',
        'npm_config_only',
        'npm_config_optional',
        'npm_config_production',
        'npm_config_workspace',
        'npm_config_workspaces',
    ];

    /**
     * @return list<string>
     */
    public function command(bool $includeDev): array
    {
        $command = ['npm', '--ignore-scripts', 'audit', '--json', '--package-lock-only'];

        if ($includeDev) {
            return [
                ...$command,
                '--include=prod',
                '--include=dev',
                '--include=optional',
                '--include=peer',
                '--production=false',
                '--no-also',
            ];
        }

        return [
            ...$command,
            '--omit=dev',
            '--include=prod',
            '--include=optional',
            '--include=peer',
            '--production=true',
            '--dev=false',
            '--no-also',
        ];
    }

    /**
     * @param  array<string, string>  $environment
     * @return array<string, string>
     */
    public function processEnvironment(array $environment): array
    {
        $clean = [];

        foreach ($environment as $key => $value) {
            if (in_array(strtolower($key), self::STRIPPED, true)) {
                continue;
            }

            $clean[$key] = $value;
        }

        return $clean;
    }

    /**
     * Non-secret values that change which registry npm queries.
     * Authentication material is omitted so it is never hashed into a cache key.
     *
     * @param  array<string, string>  $environment
     * @return array<string, string>
     */
    public function factors(string $projectRoot, array $environment): array
    {
        return [
            'npm_global_npmrc' => $this->described($this->externalNpmrc($this->globalNpmrc($environment))),
            'npm_project_npmrc' => $this->described($this->projectNpmrc($projectRoot)),
            'npm_registry_env' => $this->registryEnvironment($environment),
            'npm_user_npmrc' => $this->described($this->externalNpmrc($this->userNpmrc($environment))),
        ];
    }

    /**
     * @param  array<string, string>  $environment
     */
    public function workspaceLimited(string $projectRoot, array $environment): bool
    {
        foreach ([$this->projectNpmrc($projectRoot), $this->externalNpmrc($this->userNpmrc($environment)), $this->externalNpmrc($this->globalNpmrc($environment))] as $contents) {
            if ($contents !== null && $this->workspaceFilter($contents)) {
                return true;
            }
        }

        return false;
    }

    private function projectNpmrc(string $root): ?string
    {
        $path = $root.DIRECTORY_SEPARATOR.'.npmrc';

        if (! file_exists($path) && ! is_link($path)) {
            return null;
        }

        if (is_link($path)) {
            $resolved = realpath($path);
            $prefix = $root.DIRECTORY_SEPARATOR;

            if ($resolved === false || ! str_starts_with($resolved, $prefix) || ! is_file($resolved)) {
                throw new InvalidArgumentException('.npmrc must stay inside the project and name a file.');
            }

            $path = $resolved;
        }

        return $this->read($path, '.npmrc must stay inside the project and name a file.');
    }

    /**
     * @param  array<string, string>  $environment
     */
    private function userNpmrc(array $environment): ?string
    {
        $configured = $this->env($environment, 'npm_config_userconfig');

        if ($configured !== null) {
            return $configured;
        }

        $home = $this->env($environment, 'home') ?? $this->env($environment, 'userprofile');

        if ($home === null) {
            return null;
        }

        return $home.DIRECTORY_SEPARATOR.'.npmrc';
    }

    /**
     * @param  array<string, string>  $environment
     */
    private function globalNpmrc(array $environment): ?string
    {
        $configured = $this->env($environment, 'npm_config_globalconfig');

        if ($configured !== null) {
            return $configured;
        }

        $path = $this->env($environment, 'path');

        if ($path === null) {
            return null;
        }

        foreach (explode(PATH_SEPARATOR, $path) as $directory) {
            if ($directory === '') {
                continue;
            }

            $npm = $directory.DIRECTORY_SEPARATOR.'npm';

            if (is_file($npm)) {
                return dirname($directory).DIRECTORY_SEPARATOR.'etc'.DIRECTORY_SEPARATOR.'npmrc';
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $environment
     */
    private function env(array $environment, string $name): ?string
    {
        foreach ($environment as $key => $value) {
            if (strtolower($key) === $name && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function externalNpmrc(?string $path): ?string
    {
        if ($path === null || (! is_file($path) && ! is_link($path))) {
            return null;
        }

        try {
            return $this->read($path, 'npm configuration could not be read.');
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function read(string $path, string $message): string
    {
        if (! is_file($path)) {
            throw new InvalidArgumentException($message);
        }

        $size = filesize($path);

        if ($size === false || $size > 1048576) {
            throw new InvalidArgumentException($message);
        }

        $contents = file_get_contents($path);

        if (! is_string($contents)) {
            throw new InvalidArgumentException($message);
        }

        return $contents;
    }

    private function described(?string $contents): string
    {
        if ($contents === null) {
            return 'missing';
        }

        $kept = [];

        foreach ($this->lines($contents) as $line) {
            if ($this->secret($line)) {
                continue;
            }

            $kept[] = $this->stripUserinfo($line);
        }

        sort($kept);

        return implode("\n", $kept);
    }

    private function workspaceFilter(string $contents): bool
    {
        foreach ($this->lines($contents) as $line) {
            [$key, $value] = $this->pair($line);

            if ($key === 'workspace' && $value !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, string>  $environment
     */
    private function registryEnvironment(array $environment): string
    {
        $lines = [];

        foreach ($environment as $key => $value) {
            if (preg_match('/^npm_config_.*registry$/i', $key) !== 1) {
                continue;
            }

            $line = $key.'='.$value;

            if ($this->secret($line)) {
                continue;
            }

            $lines[] = $this->stripUserinfo($line);
        }

        sort($lines);

        return $lines === [] ? 'none' : implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    private function lines(string $contents): array
    {
        $lines = [];

        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) {
                continue;
            }

            $lines[] = $line;
        }

        return $lines;
    }

    private function secret(string $line): bool
    {
        [$key] = $this->pair($line);

        return str_contains($key, '_auth')
            || str_contains($key, 'authtoken')
            || str_contains($key, '_password')
            || str_contains($key, 'token')
            || str_contains($key, 'secret')
            || str_ends_with($key, ':username');
    }

    private function stripUserinfo(string $line): string
    {
        [$key, $value] = $this->pair($line);
        $stripped = preg_replace('#^([a-z][a-z0-9+.-]*://)[^/\s@]+@#i', '$1', $value);

        return $key.'='.($stripped ?? $value);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function pair(string $line): array
    {
        $parts = explode('=', $line, 2);

        return [strtolower(trim($parts[0])), trim($parts[1] ?? '')];
    }
}
