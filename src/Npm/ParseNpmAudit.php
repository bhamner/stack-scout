<?php

declare(strict_types=1);

namespace StackScout\Npm;

use JsonException;

final class ParseNpmAudit
{
    public function parse(string $json): NpmAuditDocument
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new NpmScanFailure('npm_output_invalid', 'npm audit output did not match a supported result.');
        }

        $document = $this->mapping($decoded);
        $this->rejectFailure($document);

        if (! array_key_exists('auditReportVersion', $document) || $document['auditReportVersion'] !== 2) {
            throw new NpmScanFailure('npm_output_unsupported', 'npm audit output uses an unsupported report version.');
        }

        if (! array_key_exists('vulnerabilities', $document)) {
            throw new NpmScanFailure('npm_output_invalid', 'npm audit output did not match a supported result.');
        }

        $parsed = $this->advisories($document['vulnerabilities']);

        return new NpmAuditDocument($parsed['advisories'], $parsed['chains']);
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function rejectFailure(array $document): void
    {
        if (array_key_exists('vulnerabilities', $document) || array_key_exists('auditReportVersion', $document)) {
            return;
        }

        $blob = json_encode($document);

        if (! is_string($blob)) {
            throw new NpmScanFailure('npm_failed', 'npm audit did not return an advisory report.');
        }

        if ($this->network($blob)) {
            throw new NpmScanFailure('npm_network', 'npm audit could not reach the registry.');
        }

        throw new NpmScanFailure('npm_failed', 'npm audit did not return an advisory report.');
    }

    private function network(string $blob): bool
    {
        foreach (['ENOTFOUND', 'EAI_AGAIN', 'ECONNRESET', 'ETIMEDOUT', 'ECONNREFUSED', 'EHOSTUNREACH', 'ENETUNREACH', 'getaddrinfo'] as $token) {
            if (str_contains($blob, $token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{advisories: list<RawNpmAdvisory>, chains: list<NpmDependencyChain>}
     */
    private function advisories(mixed $value): array
    {
        if (! is_array($value)) {
            throw new NpmScanFailure('npm_output_invalid', 'npm audit output did not match a supported result.');
        }

        if ($value === []) {
            return ['advisories' => [], 'chains' => []];
        }

        if (array_is_list($value)) {
            throw new NpmScanFailure('npm_output_invalid', 'npm audit output did not match a supported result.');
        }

        $advisories = [];
        $chains = [];

        foreach ($value as $name => $entry) {
            if (! is_string($name)) {
                throw new NpmScanFailure('npm_output_invalid', 'npm audit output did not match a supported result.');
            }

            $parsed = $this->vulnerability($name, $entry);

            foreach ($parsed['advisories'] as $advisory) {
                $advisories[] = $advisory;
            }

            foreach ($parsed['chains'] as $chain) {
                $chains[] = $chain;
            }
        }

        return ['advisories' => $advisories, 'chains' => $chains];
    }

    /**
     * @return array{advisories: list<RawNpmAdvisory>, chains: list<NpmDependencyChain>}
     */
    private function vulnerability(string $name, mixed $entry): array
    {
        $vulnerability = $this->mapping($entry);
        $package = $this->package($vulnerability['name'] ?? null, $name);
        $nodes = $this->nodes($vulnerability['nodes'] ?? null);
        $fix = $this->fix($vulnerability['fixAvailable'] ?? null);

        if (! array_key_exists('via', $vulnerability) || ! is_array($vulnerability['via']) || ! array_is_list($vulnerability['via'])) {
            throw new NpmScanFailure('npm_output_invalid', 'npm audit output did not match a supported result.');
        }

        $advisories = [];
        $chains = [];

        foreach ($vulnerability['via'] as $via) {
            if (is_string($via)) {
                if (! NpmPackageName::isPackage($via)) {
                    throw new NpmScanFailure('npm_output_invalid', 'npm audit output did not match a supported result.');
                }

                $chains[] = new NpmDependencyChain($package, $via, $fix);

                continue;
            }

            $advisories[] = $this->advisory($package, $via, $nodes, $fix);
        }

        return ['advisories' => $advisories, 'chains' => $chains];
    }

    /**
     * @param  list<string>  $nodes
     */
    private function advisory(string $package, mixed $entry, array $nodes, NpmFix $fix): RawNpmAdvisory
    {
        $advisory = $this->mapping($entry);
        $name = $this->package($advisory['name'] ?? null, $package);

        if ($name !== $package) {
            throw new NpmScanFailure('npm_output_invalid', 'npm audit output did not match a supported result.');
        }

        $url = $this->optionalText($advisory['url'] ?? null);
        $aliases = $this->aliases($advisory, $url);

        return new RawNpmAdvisory(
            $package,
            $this->identifier($advisory['source'] ?? null),
            $this->title($advisory['title'] ?? null),
            $this->optionalText($advisory['severity'] ?? null),
            $this->optionalText($advisory['range'] ?? null),
            $url,
            $this->score($advisory['cvss'] ?? null),
            $this->vector($advisory['cvss'] ?? null),
            $aliases,
            $nodes,
            $fix,
        );
    }

    /**
     * @param  array<string, mixed>  $advisory
     * @return list<string>
     */
    private function aliases(array $advisory, ?string $url): array
    {
        $aliases = [];

        if ($url !== null && preg_match('/GHSA-[A-Za-z0-9-]+/', $url, $matches) === 1) {
            $aliases[] = $matches[0];
        }

        if (array_key_exists('cves', $advisory)) {
            if (! is_array($advisory['cves']) || ! array_is_list($advisory['cves'])) {
                throw new NpmScanFailure('npm_output_invalid', 'npm audit output did not match a supported result.');
            }

            foreach ($advisory['cves'] as $cve) {
                if (! is_string($cve) || preg_match('/^CVE-\d{4}-\d+$/', $cve) !== 1) {
                    throw new NpmScanFailure('npm_output_invalid', 'npm audit output did not match a supported result.');
                }

                $aliases[] = $cve;
            }
        }

        $aliases = array_values(array_unique($aliases));
        sort($aliases);

        return $aliases;
    }

    private function fix(mixed $value): NpmFix
    {
        if ($value === null) {
            return NpmFix::missing();
        }

        if ($value === false) {
            return new NpmFix(true, false);
        }

        if ($value === true) {
            return new NpmFix(true, true);
        }

        $fix = $this->mapping($value);
        $major = null;

        if (array_key_exists('isSemVerMajor', $fix)) {
            if (! is_bool($fix['isSemVerMajor'])) {
                throw new NpmScanFailure('npm_output_invalid', 'npm audit output did not match a supported result.');
            }

            $major = $fix['isSemVerMajor'];
        }

        return new NpmFix(true, true, $this->package($fix['name'] ?? null, ''), $this->version($fix['version'] ?? null), $major);
    }

    /**
     * @return list<string>
     */
    private function nodes(mixed $value): array
    {
        if (! is_array($value) || ($value !== [] && ! array_is_list($value))) {
            throw new NpmScanFailure('npm_output_invalid', 'npm audit output did not match a supported result.');
        }

        $nodes = [];

        foreach ($value as $node) {
            if (! is_string($node) || $node === '') {
                throw new NpmScanFailure('npm_output_invalid', 'npm audit output did not match a supported result.');
            }

            $nodes[] = $node;
        }

        return $nodes;
    }

    private function package(mixed $value, string $fallback): string
    {
        if ($value === null) {
            $value = $fallback;
        }

        if (! is_string($value) || ! NpmPackageName::isPackage($value)) {
            throw new NpmScanFailure('npm_output_invalid', 'npm audit output did not match a supported result.');
        }

        return $value;
    }

    private function identifier(mixed $value): string
    {
        if (is_int($value) && $value >= 0) {
            return (string) $value;
        }

        if (! is_string($value) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $value) !== 1) {
            throw new NpmScanFailure('npm_output_invalid', 'npm audit output did not match a supported result.');
        }

        return $value;
    }

    private function version(mixed $value): string
    {
        if (! is_string($value) || preg_match('/^[0-9][^\s:*]*$/', $value) !== 1 || str_contains($value, ':')) {
            throw new NpmScanFailure('npm_output_invalid', 'npm audit output did not match a supported result.');
        }

        return $value;
    }

    private function title(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            throw new NpmScanFailure('npm_output_invalid', 'npm audit output did not match a supported result.');
        }

        return trim($value);
    }

    private function optionalText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new NpmScanFailure('npm_output_invalid', 'npm audit output did not match a supported result.');
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function score(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $cvss = $this->mapping($value);

        if (! array_key_exists('score', $cvss) || $cvss['score'] === null) {
            return null;
        }

        if (is_int($cvss['score'])) {
            return (string) $cvss['score'];
        }

        if (is_float($cvss['score'])) {
            return rtrim(rtrim(sprintf('%.4F', $cvss['score']), '0'), '.');
        }

        if (is_string($cvss['score']) && trim($cvss['score']) !== '') {
            return trim($cvss['score']);
        }

        throw new NpmScanFailure('npm_output_invalid', 'npm audit output did not match a supported result.');
    }

    private function vector(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $cvss = $this->mapping($value);
        $vector = $this->optionalText($cvss['vectorString'] ?? null);

        if ($vector !== null && strlen($vector) > 200) {
            return null;
        }

        return $vector;
    }

    /**
     * @return array<string, mixed>
     */
    private function mapping(mixed $value): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new NpmScanFailure('npm_output_invalid', 'npm audit output did not match a supported result.');
        }

        $map = [];

        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                throw new NpmScanFailure('npm_output_invalid', 'npm audit output did not match a supported result.');
            }

            $map[$key] = $item;
        }

        return $map;
    }
}
