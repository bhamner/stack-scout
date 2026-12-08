<?php

declare(strict_types=1);

namespace StackScout\Console;

final class AnsiText
{
    public function __construct(private readonly bool $decorated) {}

    public function wrap(string $text, string $style): string
    {
        if (! $this->decorated || $text === '') {
            return $text;
        }

        return '<'.$style.'>'.$text.'</>';
    }

    public function severity(string $severity): string
    {
        return match ($severity) {
            'critical' => $this->wrap($severity, 'fg=white;bg=red'),
            'high' => $this->wrap($severity, 'fg=red'),
            'medium' => $this->wrap($severity, 'fg=yellow'),
            'low' => $this->wrap($severity, 'fg=blue'),
            'info' => $this->wrap($severity, 'fg=cyan'),
            default => $this->wrap($severity, 'fg=magenta'),
        };
    }

    public function state(string $state): string
    {
        return match ($state) {
            'fresh' => $this->wrap($state, 'fg=green'),
            'cached' => $this->wrap($state, 'fg=cyan'),
            'stale' => $this->wrap($state, 'fg=yellow'),
            'unavailable', 'not_checked' => $this->wrap($state, 'fg=red'),
            'skipped' => $this->wrap($state, 'fg=gray'),
            default => $state,
        };
    }

    public function dim(string $text): string
    {
        return $this->wrap($text, 'fg=gray');
    }
}
