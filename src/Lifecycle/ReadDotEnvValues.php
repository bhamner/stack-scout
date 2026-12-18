<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use StackScout\Engine\Diagnostic;
use StackScout\Project\ProjectFileException;
use StackScout\Project\ReadProjectFile;

final class ReadDotEnvValues
{
    /**
     * Selected assignments from a local .env file. Other lines are discarded.
     * The file is not executed and its raw text is not returned.
     *
     * @param  list<string>  $names
     */
    public function read(string $projectRoot, array $names): DotEnvValues
    {
        try {
            $contents = ReadProjectFile::contents($projectRoot, '.env');
        } catch (ProjectFileException $exception) {
            return new DotEnvValues([], new Diagnostic($exception->diagnosticCode, $exception->getMessage()));
        }

        if ($contents === null) {
            return new DotEnvValues([], null);
        }

        $wanted = [];

        foreach ($names as $name) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/', $name) === 1) {
                $wanted[$name] = true;
            }
        }

        $values = [];
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents;

        foreach (preg_split("/\r\n|\n|\r/", $contents) ?: [] as $line) {
            $assignment = $this->assignment($line);

            if ($assignment === null || ! isset($wanted[$assignment[0]]) || isset($values[$assignment[0]])) {
                continue;
            }

            $values[$assignment[0]] = $assignment[1];
        }

        return new DotEnvValues($values, null);
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function assignment(string $line): ?array
    {
        $line = trim($line);

        if ($line === '' || str_starts_with($line, '#')) {
            return null;
        }

        if (str_starts_with($line, 'export ')) {
            $line = trim(substr($line, 7));
        }

        $equals = strpos($line, '=');

        if ($equals === false) {
            return null;
        }

        $key = substr($line, 0, $equals);

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) !== 1) {
            return null;
        }

        return [$key, $this->value(substr($line, $equals + 1))];
    }

    private function value(string $raw): string
    {
        if (str_starts_with($raw, '"')) {
            return $this->quoted($raw, '"', true);
        }

        if (str_starts_with($raw, "'")) {
            return $this->quoted($raw, "'", false);
        }

        return trim($raw);
    }

    private function quoted(string $raw, string $quote, bool $escapes): string
    {
        $out = '';
        $length = strlen($raw);

        for ($index = 1; $index < $length; $index++) {
            $char = $raw[$index];

            if ($char === $quote) {
                return $out;
            }

            if ($escapes && $char === '\\' && $index + 1 < $length) {
                $next = $raw[++$index];
                $out .= match ($next) {
                    'n' => "\n",
                    'r' => "\r",
                    't' => "\t",
                    '"', '\\' => $next,
                    default => $next,
                };

                continue;
            }

            $out .= $char;
        }

        return '';
    }
}
