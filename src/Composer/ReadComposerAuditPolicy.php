<?php

declare(strict_types=1);

namespace StackScout\Composer;

final class ReadComposerAuditPolicy
{
    /**
     * @param  array{COMPOSER_POLICY: ?string, COMPOSER_AUDIT_ABANDONED: ?string}  $environment
     */
    public function read(string $manifest, array $environment): ComposerAuditPolicy
    {
        $decoded = $this->decode($manifest);
        $config = $this->mapping($decoded['config'] ?? [], 'composer.json is not valid.');
        $policyOff = ($config['policy'] ?? null) === false;
        $policy = $this->mapping($policyOff ? [] : ($config['policy'] ?? []), 'composer.json is not valid.');
        $audit = $this->mapping($config['audit'] ?? [], 'composer.json is not valid.');

        if ($policyOff) {
            $vulnerabilities = false;
            $abandoned = false;
            $vulnerabilityIgnores = false;
            $abandonedIgnores = false;
        } else {
            [$vulnerabilities, $vulnerabilityIgnores] = $this->vulnerabilities($policy, $audit);
            [$abandoned, $abandonedIgnores] = $this->abandoned($policy, $audit);
        }

        $abandonedEnv = $environment['COMPOSER_AUDIT_ABANDONED'];

        if (in_array($abandonedEnv, ['ignore', 'report', 'fail'], true)) {
            $abandoned = $abandonedEnv !== 'ignore';
        }

        if (in_array($environment['COMPOSER_POLICY'], ['0', 'false', 'off'], true)) {
            $vulnerabilities = false;
            $abandoned = false;
        }

        return new ComposerAuditPolicy($vulnerabilities, $abandoned, $vulnerabilityIgnores, $abandonedIgnores);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $manifest): array
    {
        try {
            $decoded = json_decode($manifest, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ComposerScanFailure('composer_manifest_invalid', 'composer.json is not valid.');
        }

        return $this->mapping($decoded, 'composer.json is not valid.');
    }

    /**
     * @param  array<string, mixed>  $policy
     * @param  array<string, mixed>  $audit
     * @return array{0: bool, 1: bool}
     */
    private function vulnerabilities(array $policy, array $audit): array
    {
        if (array_key_exists('advisories', $policy)) {
            $section = $policy['advisories'];

            if ($section === false) {
                return [false, false];
            }

            $section = $this->mapping($section, 'composer.json is not valid.');
            $this->auditMode($section['audit'] ?? 'fail');

            return [($section['audit'] ?? 'fail') !== 'ignore', $this->any($section, ['ignore', 'ignore-id', 'ignore-severity'])];
        }

        if ($audit === []) {
            return [true, false];
        }

        return [true, $this->any($audit, ['ignore', 'ignore-severity'])];
    }

    /**
     * @param  array<string, mixed>  $policy
     * @param  array<string, mixed>  $audit
     * @return array{0: bool, 1: bool}
     */
    private function abandoned(array $policy, array $audit): array
    {
        if (array_key_exists('abandoned', $policy)) {
            $section = $policy['abandoned'];

            if ($section === false) {
                return [false, false];
            }

            $section = $this->mapping($section, 'composer.json is not valid.');
            $this->auditMode($section['audit'] ?? 'fail');

            return [($section['audit'] ?? 'fail') !== 'ignore', $this->any($section, ['ignore'])];
        }

        if ($audit === []) {
            return [true, false];
        }

        $mode = $audit['abandoned'] ?? 'fail';

        if (! is_string($mode)) {
            throw new ComposerScanFailure('composer_manifest_invalid', 'composer.json is not valid.');
        }

        $this->auditMode($mode);

        return [$mode !== 'ignore', $this->any($audit, ['ignore-abandoned'])];
    }

    private function auditMode(mixed $mode): void
    {
        if (! is_string($mode) || ! in_array($mode, ['ignore', 'report', 'fail'], true)) {
            throw new ComposerScanFailure('composer_manifest_invalid', 'composer.json is not valid.');
        }
    }

    /**
     * @param  array<string, mixed>  $section
     * @param  list<string>  $keys
     */
    private function any(array $section, array $keys): bool
    {
        foreach ($keys as $key) {
            if (! array_key_exists($key, $section)) {
                continue;
            }

            $value = $section[$key];

            if (! is_array($value)) {
                throw new ComposerScanFailure('composer_manifest_invalid', 'composer.json is not valid.');
            }

            if ($value !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function mapping(mixed $value, string $message): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new ComposerScanFailure('composer_manifest_invalid', $message);
        }

        $map = [];

        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                throw new ComposerScanFailure('composer_manifest_invalid', $message);
            }

            $map[$key] = $item;
        }

        return $map;
    }
}
