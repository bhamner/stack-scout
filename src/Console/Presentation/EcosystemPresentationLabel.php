<?php

declare(strict_types=1);

namespace StackScout\Console\Presentation;

use StackScout\Findings\Category;
use StackScout\Findings\Finding;
use StackScout\Findings\ResourceType;

final class EcosystemPresentationLabel
{
    public function forFinding(Finding $finding): string
    {
        if ($finding->resource->type === ResourceType::Model) {
            $provider = $finding->resource->ecosystem ?? 'model';

            return '['.strtoupper($provider).']';
        }

        if ($finding->category === Category::AiIntegration && $finding->evidence->aliases !== []) {
            return '['.strtoupper($finding->evidence->aliases[0]).']';
        }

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
            '[OPENAI]' => 'openai',
            default => 'muted',
        };
    }
}
