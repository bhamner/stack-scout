<?php

declare(strict_types=1);

namespace StackScout\Composer;

use JsonException;

final class ParseComposerAudit
{
    public function parse(string $json): ComposerAuditDocument
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->invalid('the response is not valid JSON', 'json_decode_failed');
        }

        $document = $this->mapping($decoded, 'the audit document');
        $vulnerabilitiesReported = array_key_exists('advisories', $document);
        $advisories = $vulnerabilitiesReported ? $this->advisories($document['advisories']) : [];
        $ignoredListed = array_key_exists('ignored-advisories', $document);

        if ($ignoredListed) {
            foreach ($this->advisories($document['ignored-advisories'], true) as $advisory) {
                $advisories[] = $advisory;
            }
        }

        $abandonedReported = array_key_exists('abandoned', $document);

        return new ComposerAuditDocument(
            $vulnerabilitiesReported,
            $advisories,
            $abandonedReported,
            $abandonedReported ? $this->abandoned($document['abandoned']) : [],
            $ignoredListed,
            $this->unreachable($document['unreachable-repositories'] ?? []),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function mapping(mixed $value, string $label): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $this->invalid($label.' must be a JSON object', 'expected_object');
        }

        $map = [];

        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                $this->invalid($label.' must use string keys', 'expected_string_keys');
            }

            $map[$key] = $item;
        }

        return $map;
    }

    /**
     * @return list<RawAdvisory>
     */
    private function advisories(mixed $value, bool $ignored = false): array
    {
        if (! is_array($value)) {
            $this->invalid('advisories must be a package map', 'advisories_not_object');
        }

        if ($value === []) {
            return [];
        }

        if (array_is_list($value)) {
            $this->invalid('advisories must be a package map, not a list', 'advisories_is_list');
        }

        $advisories = [];
        $seen = [];

        foreach ($value as $package => $entries) {
            if (! is_string($package) || ! ComposerPackageName::isPackage($package)) {
                $this->invalid('each advisories key must be a package name', 'advisories_invalid_package_key');
            }

            foreach ($this->listEntries($entries, 'advisories for '.$package) as $entry) {
                $advisory = $this->advisory($package, $entry, $ignored);
                $key = $advisory->package."\0".$advisory->advisoryId;

                if (isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $advisories[] = $advisory;
            }
        }

        return $advisories;
    }

    /**
     * @return list<mixed>
     */
    private function listEntries(mixed $value, string $label): array
    {
        if (! is_array($value)) {
            $this->invalid($label.' must be an array', 'entries_not_array');
        }

        if ($value === []) {
            return [];
        }

        if (array_is_list($value)) {
            return $value;
        }

        $normalized = [];

        foreach ($value as $key => $item) {
            $index = match (true) {
                is_int($key) => $key,
                ctype_digit((string) $key) => (int) $key,
                default => null,
            };

            if ($index === null) {
                $this->invalid($label.' must be a list or a numeric map', 'entries_non_numeric_keys');
            }

            $normalized[$index] = $item;
        }

        ksort($normalized);

        return array_values($normalized);
    }

    private function advisory(string $package, mixed $entry, bool $ignored): RawAdvisory
    {
        $advisory = $this->mapping($entry, 'an advisory record for '.$package);
        $advisoryId = $this->token($advisory['advisoryId'] ?? null);
        $name = $this->package($advisory['packageName'] ?? null, $package);
        $title = $this->title($advisory['title'] ?? null);

        if ($advisoryId === null) {
            $this->invalid('an advisory record for '.$package.' is missing advisoryId', 'advisory_missing_id');
        }

        if ($name === null) {
            $this->invalid('an advisory record for '.$package.' has an invalid package name', 'advisory_invalid_package');
        }

        if ($title === null) {
            $this->invalid('an advisory record for '.$package.' is missing title', 'advisory_missing_title');
        }

        [$sourceName, $aliases] = $this->sources($advisory['sources'] ?? [], $package);

        return new RawAdvisory(
            $name,
            $advisoryId,
            $title,
            $this->optionalText($advisory['affectedVersions'] ?? null),
            $this->optionalText($advisory['cve'] ?? null),
            $this->optionalText($advisory['link'] ?? null),
            $this->optionalText($advisory['severity'] ?? null),
            $aliases,
            $sourceName,
            $this->fixedVersions($advisory, $package),
            $ignored,
        );
    }

    /**
     * @param  array<string, mixed>  $advisory
     * @return list<string>
     */
    private function fixedVersions(array $advisory, string $package): array
    {
        $versions = [];

        foreach (['fixedVersions', 'fixed_versions', 'fixed-versions'] as $key) {
            if (! array_key_exists($key, $advisory)) {
                continue;
            }

            $value = $advisory[$key];

            if (! is_array($value)) {
                $this->invalid('fixedVersions for '.$package.' must be an array', 'fixed_versions_not_array');
            }

            foreach ($this->listEntries($value, 'fixedVersions for '.$package) as $version) {
                $text = $this->token($version);

                if ($text === null) {
                    $this->invalid('fixedVersions for '.$package.' contains an invalid version', 'fixed_versions_invalid_entry');
                }

                $versions[$text] = $text;
            }
        }

        $unique = array_values($versions);
        sort($unique);

        return $unique;
    }

    /**
     * @return array{0: ?string, 1: list<string>}
     */
    private function sources(mixed $value, string $package): array
    {
        if ($value === [] || $value === null) {
            return [null, []];
        }

        if (! is_array($value)) {
            $this->invalid('sources for '.$package.' must be an array', 'sources_not_array');
        }

        $entries = $this->listEntries($value, 'sources for '.$package);
        $name = null;
        $aliases = [];

        foreach ($entries as $source) {
            $source = $this->mapping($source, 'an advisory source for '.$package);
            $sourceName = $this->optionalText($source['name'] ?? null);

            if ($name === null && $sourceName !== null) {
                $name = $sourceName;
            }

            $remoteId = $this->optionalText($source['remoteId'] ?? null);

            if ($remoteId !== null && ! str_contains($remoteId, ':')) {
                $aliases[] = $remoteId;
            }
        }

        return [$name, $aliases];
    }

    /**
     * @return list<RawAbandoned>
     */
    private function abandoned(mixed $value): array
    {
        if (! is_array($value)) {
            $this->invalid('abandoned must be an array', 'abandoned_not_array');
        }

        if ($value === []) {
            return [];
        }

        if (array_is_list($value)) {
            $this->invalid('abandoned must be a package map, not a list', 'abandoned_is_list');
        }

        $abandoned = [];

        foreach ($value as $package => $replacement) {
            if (! is_string($package) || ! ComposerPackageName::isPackage($package)) {
                $this->invalid('each abandoned key must be a package name', 'abandoned_invalid_package_key');
            }

            if ($replacement === null || $replacement === true) {
                $abandoned[] = new RawAbandoned($package, null);

                continue;
            }

            if (! is_string($replacement) || $replacement === '' || str_contains($replacement, ':')) {
                $this->invalid('abandoned replacement for '.$package.' is invalid', 'abandoned_invalid_replacement');
            }

            $abandoned[] = new RawAbandoned($package, $replacement);
        }

        return $abandoned;
    }

    /**
     * @return list<string>
     */
    private function unreachable(mixed $value): array
    {
        if ($value === [] || $value === null) {
            return [];
        }

        if (! is_array($value)) {
            $this->invalid('unreachable-repositories must be an array', 'unreachable_not_array');
        }

        $repositories = [];

        foreach ($this->listEntries($value, 'unreachable-repositories') as $repository) {
            if (! is_string($repository) || $repository === '') {
                $this->invalid('unreachable-repositories contains an invalid entry', 'unreachable_invalid_entry');
            }

            $repositories[] = $repository;
        }

        return $repositories;
    }

    private function package(mixed $declared, string $fallback): ?string
    {
        if (is_string($declared) && ComposerPackageName::isPackage($declared)) {
            return $declared;
        }

        return ComposerPackageName::isPackage($fallback) ? $fallback : null;
    }

    private function token(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '' || str_contains($value, ':') || preg_match('/\s/', $value) === 1) {
            return null;
        }

        return $value;
    }

    private function title(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function optionalText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            $this->invalid('expected a string or null text field', 'invalid_text_field');
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * @param  non-empty-string  $reason
     * @param  non-empty-string  $detail
     */
    private function invalid(string $reason, string $detail): never
    {
        throw new ComposerScanFailure(
            'composer_output_invalid',
            'Composer audit output is invalid: '.$reason.'.',
            $detail,
        );
    }
}
