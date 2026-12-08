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
            throw new ComposerScanFailure('composer_output_invalid', 'Composer audit output did not match a supported result.');
        }

        $document = $this->mapping($decoded);
        $vulnerabilitiesReported = array_key_exists('advisories', $document);
        $advisories = $vulnerabilitiesReported ? $this->advisories($document['advisories'], false) : [];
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
    private function mapping(mixed $value): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new ComposerScanFailure('composer_output_invalid', 'Composer audit output did not match a supported result.');
        }

        $map = [];

        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                throw new ComposerScanFailure('composer_output_invalid', 'Composer audit output did not match a supported result.');
            }

            $map[$key] = $item;
        }

        return $map;
    }

    /**
     * @return list<RawAdvisory>
     */
    private function advisories(mixed $value, bool $ignored): array
    {
        if (! is_array($value)) {
            throw new ComposerScanFailure('composer_output_invalid', 'Composer audit output did not match a supported result.');
        }

        if ($value === []) {
            return [];
        }

        if (array_is_list($value)) {
            throw new ComposerScanFailure('composer_output_invalid', 'Composer audit output did not match a supported result.');
        }

        $advisories = [];

        foreach ($value as $package => $entries) {
            if (! is_string($package) || ! is_array($entries) || ($entries !== [] && ! array_is_list($entries))) {
                throw new ComposerScanFailure('composer_output_invalid', 'Composer audit output did not match a supported result.');
            }

            foreach ($entries as $entry) {
                $advisories[] = $this->advisory($package, $entry, $ignored);
            }
        }

        return $advisories;
    }

    private function advisory(string $package, mixed $entry, bool $ignored): RawAdvisory
    {
        $advisory = $this->mapping($entry);
        $advisoryId = $this->token($advisory['advisoryId'] ?? null);
        $name = $this->package($advisory['packageName'] ?? null, $package);
        $title = $this->title($advisory['title'] ?? null);

        if ($advisoryId === null || $name === null || $title === null) {
            throw new ComposerScanFailure('composer_output_invalid', 'Composer audit output did not match a supported result.');
        }

        [$sourceName, $aliases] = $this->sources($advisory['sources'] ?? []);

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
            $this->fixedVersions($advisory),
            $ignored,
        );
    }

    /**
     * @param  array<string, mixed>  $advisory
     * @return list<string>
     */
    private function fixedVersions(array $advisory): array
    {
        $versions = [];

        foreach (['fixedVersions', 'fixed_versions', 'fixed-versions'] as $key) {
            if (! array_key_exists($key, $advisory)) {
                continue;
            }

            $value = $advisory[$key];

            if (! is_array($value) || ($value !== [] && ! array_is_list($value))) {
                throw new ComposerScanFailure('composer_output_invalid', 'Composer audit output did not match a supported result.');
            }

            foreach ($value as $version) {
                $text = $this->token($version);

                if ($text === null) {
                    throw new ComposerScanFailure('composer_output_invalid', 'Composer audit output did not match a supported result.');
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
    private function sources(mixed $value): array
    {
        if ($value === []) {
            return [null, []];
        }

        if (! is_array($value) || ! array_is_list($value)) {
            throw new ComposerScanFailure('composer_output_invalid', 'Composer audit output did not match a supported result.');
        }

        $name = null;
        $aliases = [];

        foreach ($value as $source) {
            $source = $this->mapping($source);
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
            throw new ComposerScanFailure('composer_output_invalid', 'Composer audit output did not match a supported result.');
        }

        if ($value === []) {
            return [];
        }

        if (array_is_list($value)) {
            throw new ComposerScanFailure('composer_output_invalid', 'Composer audit output did not match a supported result.');
        }

        $abandoned = [];

        foreach ($value as $package => $replacement) {
            if (! is_string($package) || ! ComposerPackageName::isPackage($package)) {
                throw new ComposerScanFailure('composer_output_invalid', 'Composer audit output did not match a supported result.');
            }

            if ($replacement === null || $replacement === true) {
                $abandoned[] = new RawAbandoned($package, null);

                continue;
            }

            if (! is_string($replacement) || $replacement === '' || str_contains($replacement, ':')) {
                throw new ComposerScanFailure('composer_output_invalid', 'Composer audit output did not match a supported result.');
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
        if ($value === []) {
            return [];
        }

        if (! is_array($value) || ! array_is_list($value)) {
            throw new ComposerScanFailure('composer_output_invalid', 'Composer audit output did not match a supported result.');
        }

        $repositories = [];

        foreach ($value as $repository) {
            if (! is_string($repository) || $repository === '') {
                throw new ComposerScanFailure('composer_output_invalid', 'Composer audit output did not match a supported result.');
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
            throw new ComposerScanFailure('composer_output_invalid', 'Composer audit output did not match a supported result.');
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
