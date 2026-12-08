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
        $style = match ($severity) {
            'critical' => 'severity-critical',
            'high' => 'severity-high',
            'medium' => 'severity-medium',
            'low' => 'severity-low',
            'info' => 'severity-info',
            default => 'severity-unknown',
        };

        return $this->tag($style, $severity);
    }

    public function severityCount(string $severity, int $count): string
    {
        return $this->severityBadge($severity).'×'.$count;
    }

    public function heading(): string
    {
        return $this->tag('brand', 'Stack Scout');
    }

    public function separator(): string
    {
        $line = str_repeat('─', 48);

        return $this->tag('muted', $line);
    }

    public function indent(int $spaces, string $line): string
    {
        return str_repeat(' ', $spaces).$line;
    }
}
