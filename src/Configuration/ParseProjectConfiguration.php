<?php

declare(strict_types=1);

namespace StackScout\Configuration;

use InvalidArgumentException;
use StackScout\Findings\Severity;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final class ParseProjectConfiguration
{
    public function parse(string $yaml): ProjectConfiguration
    {
        if (trim($yaml) === '') {
            throw new InvalidConfiguration('Configuration must be a mapping.');
        }

        try {
            $parsed = Yaml::parse($yaml, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
        } catch (ParseException $exception) {
            throw new InvalidConfiguration($exception->getMessage(), previous: $exception);
        }

        $root = $this->stringKeyMap($parsed, 'configuration');
        $this->rejectUnknown($root, ['version', 'policy', 'checks'], 'configuration');
        $this->requireKeys($root, ['version', 'policy', 'checks'], 'configuration');

        if (! is_int($root['version']) || $root['version'] !== 1) {
            throw new InvalidConfiguration('configuration.version: Schema version must be 1.');
        }

        return new ProjectConfiguration(
            1,
            $this->policy($this->stringKeyMap($root['policy'], 'configuration.policy')),
            $this->checks($this->stringKeyMap($root['checks'], 'configuration.checks')),
        );
    }

    public function parseFile(string $projectRoot): ProjectConfiguration
    {
        $root = realpath($projectRoot);

        if ($root === false || ! is_dir($root)) {
            throw new InvalidConfiguration('Project root must be an existing directory.');
        }

        $candidate = $root.DIRECTORY_SEPARATOR.'stack-scout.yaml';

        if (! is_file($candidate)) {
            throw new InvalidConfiguration('stack-scout.yaml is missing.');
        }

        $file = realpath($candidate);
        $prefix = $root.DIRECTORY_SEPARATOR;

        if ($file === false || ! str_starts_with($file, $prefix)) {
            throw new InvalidConfiguration('stack-scout.yaml escapes the project root.');
        }

        $contents = file_get_contents($file);

        if ($contents === false) {
            throw new InvalidConfiguration('stack-scout.yaml could not be read.');
        }

        return $this->parse($contents);
    }

    /**
     * @param  array<string, mixed>  $policy
     */
    private function policy(array $policy): Policy
    {
        $this->rejectUnknown($policy, ['report_on', 'fail_on', 'incomplete', 'ci_incomplete'], 'configuration.policy');
        $this->requireKeys($policy, ['report_on', 'fail_on', 'incomplete', 'ci_incomplete'], 'configuration.policy');

        return new Policy(
            $this->knownSeverity($policy['report_on'], 'configuration.policy.report_on', 'info, low, medium, high, or critical'),
            $this->failureSeverity($policy['fail_on'], 'configuration.policy.fail_on'),
            $this->handling($policy['incomplete'], 'configuration.policy.incomplete'),
            $this->handling($policy['ci_incomplete'], 'configuration.policy.ci_incomplete'),
        );
    }

    /**
     * @param  array<string, mixed>  $checks
     * @return array<string, CheckDefinition>
     */
    private function checks(array $checks): array
    {
        $definitions = [];

        foreach ($checks as $id => $value) {
            if (preg_match('/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$/', $id) !== 1) {
                throw new InvalidConfiguration('checks.'.$id.': Check id must contain lowercase letters, numbers, dots, underscores, or hyphens.');
            }

            $check = $this->stringKeyMap($value, 'checks.'.$id);
            $this->rejectUnknown($check, ['provider', 'enabled', 'interval', 'timeout', 'invalidate_on', 'options'], 'checks.'.$id);
            $this->requireKeys($check, ['provider', 'enabled', 'interval', 'timeout'], 'checks.'.$id);

            if (! is_bool($check['enabled'])) {
                throw new InvalidConfiguration('checks.'.$id.'.enabled: Must be a boolean.');
            }

            $definitions[$id] = new CheckDefinition(
                $id,
                $this->providerId($check['provider'], 'checks.'.$id.'.provider'),
                $check['enabled'],
                $this->interval($check['interval'], 'checks.'.$id.'.interval'),
                $this->timeout($check['timeout'], 'checks.'.$id.'.timeout'),
                array_key_exists('invalidate_on', $check) ? $this->paths($check['invalidate_on'], 'checks.'.$id.'.invalidate_on') : [],
                array_key_exists('options', $check) ? $this->options($check['options'], 'checks.'.$id.'.options') : [],
            );
        }

        return $definitions;
    }

    private function failureSeverity(mixed $value, string $path): ?Severity
    {
        if ($value === 'none') {
            return null;
        }

        return $this->knownSeverity($value, $path, 'none, info, low, medium, high, or critical');
    }

    private function knownSeverity(mixed $value, string $path, string $expected): Severity
    {
        if (! is_string($value)) {
            throw new InvalidConfiguration($path.': Must be '.$expected.'.');
        }

        $severity = Severity::tryFrom($value);

        if (! $severity instanceof Severity || $severity === Severity::Unknown) {
            throw new InvalidConfiguration($path.': Must be '.$expected.'.');
        }

        return $severity;
    }

    private function handling(mixed $value, string $path): IncompleteHandling
    {
        if (! is_string($value)) {
            throw new InvalidConfiguration($path.': Must be warn or fail.');
        }

        $handling = IncompleteHandling::tryFrom($value);

        if (! $handling instanceof IncompleteHandling) {
            throw new InvalidConfiguration($path.': Must be warn or fail.');
        }

        return $handling;
    }

    private function providerId(mixed $value, string $path): string
    {
        if (! is_string($value) || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $value) !== 1) {
            throw new InvalidConfiguration($path.': Must contain lowercase letters, numbers, and hyphens.');
        }

        return $value;
    }

    private function interval(mixed $value, string $path): Interval
    {
        if (! is_string($value)) {
            throw new InvalidConfiguration($path.': Must be a duration, always, or manual.');
        }

        try {
            return Interval::parse($value);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidConfiguration($path.': '.$exception->getMessage(), previous: $exception);
        }
    }

    private function timeout(mixed $value, string $path): Duration
    {
        if (! is_string($value)) {
            throw new InvalidConfiguration($path.': Must be a positive duration.');
        }

        try {
            return Duration::parse($value, Duration::MAX_TIMEOUT_SECONDS);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidConfiguration($path.': '.$exception->getMessage(), previous: $exception);
        }
    }

    /**
     * @return list<string>
     */
    private function paths(mixed $value, string $path): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidConfiguration($path.': Must be a list.');
        }

        $paths = [];

        foreach ($value as $index => $item) {
            if (! is_string($item)) {
                throw new InvalidConfiguration($path.'.'.$index.': Must be a relative path.');
            }

            try {
                $paths[] = RelativePath::parse($item)->value;
            } catch (InvalidArgumentException $exception) {
                throw new InvalidConfiguration($path.'.'.$index.': '.$exception->getMessage(), previous: $exception);
            }
        }

        return $paths;
    }

    /**
     * @return array<string, mixed>
     */
    private function options(mixed $value, string $path): array
    {
        if ($value === []) {
            return [];
        }

        $this->stringKeyMap($value, $path);
        $structured = $this->structuredValue($value, $path);

        if (! is_array($structured) || array_is_list($structured)) {
            throw new InvalidConfiguration($path.': Must be a mapping.');
        }

        /** @var array<string, mixed> $structured */
        return $structured;
    }

    private function structuredValue(mixed $value, string $path): mixed
    {
        if (is_string($value) || is_int($value) || is_float($value) || is_bool($value) || $value === null) {
            return $value;
        }

        if (! is_array($value)) {
            throw new InvalidConfiguration($path.': Unsupported value.');
        }

        if (array_is_list($value)) {
            $list = [];

            foreach ($value as $index => $item) {
                $list[] = $this->structuredValue($item, $path.'.'.$index);
            }

            return $list;
        }

        $map = [];

        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                throw new InvalidConfiguration($path.': Mapping keys must be strings.');
            }

            if ($key !== 'credentials' && preg_match('/secret|password|token|api[-_]?key|credential/i', $key) === 1) {
                throw new InvalidConfiguration($path.'.'.$key.': Configuration must not contain secrets.');
            }

            $map[$key] = $this->structuredValue($item, $path.'.'.$key);
        }

        return $map;
    }

    /**
     * @return array<string, mixed>
     */
    private function stringKeyMap(mixed $value, string $path): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new InvalidConfiguration($path.': Must be a mapping.');
        }

        $map = [];

        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                throw new InvalidConfiguration($path.': Mapping keys must be strings.');
            }

            $map[$key] = $item;
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>  $map
     * @param  list<string>  $allowed
     */
    private function rejectUnknown(array $map, array $allowed, string $path): void
    {
        foreach (array_keys($map) as $key) {
            if (! in_array($key, $allowed, true)) {
                throw new InvalidConfiguration($path.'.'.$key.': Unknown key.');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $map
     * @param  list<string>  $keys
     */
    private function requireKeys(array $map, array $keys, string $path): void
    {
        foreach ($keys as $key) {
            if (! array_key_exists($key, $map)) {
                throw new InvalidConfiguration($path.'.'.$key.': Missing key.');
            }
        }
    }
}
