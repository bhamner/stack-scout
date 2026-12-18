<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use JsonException;
use StackScout\Composer\ComposerPackageName;
use StackScout\Engine\Diagnostic;
use StackScout\Npm\NpmPackageName;

final class ReadDeclaredDependencies
{
    public function composer(string $json): DeclaredDependencySet
    {
        $document = $this->document($json, 'composer_manifest_invalid', 'composer.json is not valid JSON.');

        if ($document instanceof Diagnostic) {
            return new DeclaredDependencySet([], $document);
        }

        return $this->collect($document, 'composer', [
            ['require', false, false],
            ['require-dev', true, false],
        ], 'composer_manifest_invalid', 'composer.json dependency requirements are invalid.', fn (string $name): bool => ComposerPackageName::isPackage($name) && ! ComposerPackageName::isPlatform($name));
    }

    public function npm(string $json): DeclaredDependencySet
    {
        $document = $this->document($json, 'npm_manifest_invalid', 'package.json is not valid JSON.');

        if ($document instanceof Diagnostic) {
            return new DeclaredDependencySet([], $document);
        }

        return $this->collect($document, 'npm', [
            ['dependencies', false, false],
            ['optionalDependencies', false, true],
            ['devDependencies', true, false],
        ], 'npm_manifest_invalid', 'package.json dependency requirements are invalid.', NpmPackageName::isPackage(...));
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  list<array{0: string, 1: bool, 2: bool}>  $sections
     * @param  callable(string): bool  $accepted
     */
    private function collect(array $document, string $ecosystem, array $sections, string $code, string $message, callable $accepted): DeclaredDependencySet
    {
        $chosen = [];

        foreach ($sections as [$section, $dev, $optional]) {
            $names = $this->names($document, $section, $code, $message, $ecosystem, $accepted);

            if ($names instanceof Diagnostic) {
                return new DeclaredDependencySet([], $names);
            }

            foreach ($names as $name) {
                if (isset($chosen[$name])) {
                    continue;
                }

                $chosen[$name] = new DeclaredDependency($ecosystem, $name, $section, $dev, $optional);
            }
        }

        return new DeclaredDependencySet(array_values($chosen), null);
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  callable(string): bool  $accepted
     * @return list<string>|Diagnostic
     */
    private function names(array $document, string $section, string $code, string $message, string $ecosystem, callable $accepted): array|Diagnostic
    {
        if (! array_key_exists($section, $document) || $document[$section] === null) {
            return [];
        }

        $value = $document[$section];

        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            return new Diagnostic($code, $message);
        }

        $names = [];

        foreach ($value as $name => $constraint) {
            if (! is_string($name) || ! is_string($constraint) || trim($constraint) === '') {
                return new Diagnostic($code, $message);
            }

            if (! $accepted($name)) {
                continue;
            }

            $names[] = $ecosystem === 'composer' ? strtolower($name) : $name;
        }

        return $names;
    }

    /**
     * @return array<string, mixed>|Diagnostic
     */
    private function document(string $json, string $code, string $message): array|Diagnostic
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new Diagnostic($code, $message);
        }

        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            return new Diagnostic($code, $message);
        }

        $document = [];

        foreach ($decoded as $key => $value) {
            if (! is_string($key)) {
                return new Diagnostic($code, $message);
            }

            $document[$key] = $value;
        }

        return $document;
    }
}
