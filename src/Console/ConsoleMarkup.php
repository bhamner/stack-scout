<?php

declare(strict_types=1);

namespace StackScout\Console;

use StackScout\Console\Presentation\EcosystemPresentationLabel;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class ConsoleMarkup
{
    public function __construct(
        private readonly OutputFormatter $formatter,
        private readonly bool $decorated,
    ) {}

    public function decorated(): bool
    {
        return $this->decorated;
    }

    public function formatLine(string $line): string
    {
        if ($line === '') {
            return '';
        }

        if (! $this->decorated) {
            return $line;
        }

        $chunks = explode("\n", $line);
        $formatted = [];

        foreach ($chunks as $chunk) {
            $formatted[] = rtrim($this->formatter->format($chunk) ?? '');
        }

        return implode("\n", $formatted);
    }

    public function tag(string $style, string $text): string
    {
        if ($text === '') {
            return '';
        }

        if (! $this->decorated) {
            return $text;
        }

        return '<'.$style.'>'.OutputFormatter::escape($text).'</'.$style.'>';
    }

    public function ecosystemPrefix(string $label): string
    {
        $style = (new EcosystemPresentationLabel)->styleName($label);

        return $this->tag($style, $label);
    }

    public function severityBadge(string $severity): string
    {
        $label = strtoupper($severity);

        return match ($severity) {
            'critical' => $this->tag('severity-critical', $label),
            'high' => $this->tag('severity-high', $label),
            'medium' => $this->tag('severity-medium', $label),
            default => $this->tag('muted', $label),
        };
    }

    public function heading(): string
    {
        return $this->tag('brand', 'STACK SCOUT');
    }

    public function separator(int $width = 100): string
    {
        return $this->tag('muted', str_repeat('─', $width));
    }

    public function sectionTitle(string $title): string
    {
        return $this->tag('section', strtoupper($title));
    }

    public function scanOkIcon(): string
    {
        return $this->tag('success', '✓');
    }

    public function scanFailedIcon(): string
    {
        return $this->tag('check-failed', '✗');
    }

    public function indent(int $spaces, string $line): string
    {
        return str_repeat(' ', $spaces).$line;
    }
}
