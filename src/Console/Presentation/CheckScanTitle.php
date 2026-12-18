<?php

declare(strict_types=1);

namespace StackScout\Console\Presentation;

final class CheckScanTitle
{
    public static function forCheckId(string $checkId): string
    {
        return match ($checkId) {
            'security.composer' => 'Composer scan',
            'security.npm' => 'npm scan',
            'lifecycle.models' => 'AI lifecycle',
            default => $checkId,
        };
    }
}
