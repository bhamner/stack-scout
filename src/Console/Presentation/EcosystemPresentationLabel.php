<?php

declare(strict_types=1);

namespace StackScout\Console\Presentation;

use StackScout\Findings\Finding;

final class EcosystemPresentationLabel
{
    public function forFinding(Finding $finding): string
    {
        return $this->forCheck($finding->checkId, $finding->resource->ecosystem);
    }

    public function forCheck(string $checkId, ?string $ecosystem): string
    {
        if ($ecosystem === 'composer' || $checkId === 'security.composer') {
            return '[COMPOSER]';
        }

        if ($ecosystem === 'npm' || $checkId === 'security.npm') {
            return '[NPM]';
        }

        return '[PKG]';
    }

    public function styleName(string $label): string
    {
        return match ($label) {
            '[COMPOSER]' => 'composer',
            '[NPM]' => 'npm',
            default => 'muted',
        };
    }
}
