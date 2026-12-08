<?php

declare(strict_types=1);

namespace StackScout\Npm;

final class NormalizeNpmRange
{
    public function toComposer(?string $range): ?string
    {
        if ($range === null) {
            return null;
        }

        $range = trim($range);

        if ($range === '' || str_contains($range, ' - ')) {
            return $range === '' ? null : $range;
        }

        $parts = preg_split('/\s*\|\|\s*/', $range);

        if ($parts === false) {
            return null;
        }

        $normalized = [];

        foreach ($parts as $part) {
            $part = trim($part);

            if ($part === '') {
                return null;
            }

            $replaced = preg_replace('/\s+/', ',', $part);
            $normalized[] = $replaced ?? $part;
        }

        return implode('||', $normalized);
    }
}
