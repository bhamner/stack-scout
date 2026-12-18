<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

final class AiProviders
{
    /**
     * @var list<string>
     */
    public const ORDER = ['openai', 'anthropic', 'gemini'];

    /**
     * Bundled default model variables. The registry is the source used at runtime, and project configuration adds names.
     *
     * @var array<string, string>
     */
    public const MODEL_VARIABLES = [
        'openai' => 'OPENAI_MODEL',
        'anthropic' => 'ANTHROPIC_MODEL',
        'gemini' => 'GEMINI_MODEL',
    ];

    /**
     * Placeholders for configuration guidance. They are not discovered model ids.
     *
     * @var array<string, string>
     */
    public const MODEL_EXAMPLES = [
        'openai' => 'gpt-4o',
        'anthropic' => 'claude-sonnet-4-5',
        'gemini' => 'gemini-2.5-pro',
    ];

    public static function label(string $provider): string
    {
        return match ($provider) {
            'openai' => 'OpenAI',
            'anthropic' => 'Anthropic',
            'gemini' => 'Gemini',
            default => $provider,
        };
    }

    /**
     * @param  list<string>  $providers
     * @return list<string>
     */
    public static function ordered(array $providers): array
    {
        $wanted = [];

        foreach ($providers as $provider) {
            $wanted[$provider] = true;
        }

        $ordered = [];

        foreach (self::ORDER as $provider) {
            if (isset($wanted[$provider])) {
                $ordered[] = $provider;
                unset($wanted[$provider]);
            }
        }

        foreach ($wanted as $provider => $selected) {
            $ordered[] = $provider;
        }

        return $ordered;
    }

    /**
     * @param  list<string>  $providers
     */
    public static function join(array $providers): string
    {
        $labels = array_map(self::label(...), self::ordered($providers));
        $count = count($labels);

        if ($count === 0) {
            return '';
        }

        if ($count === 1) {
            return $labels[0];
        }

        if ($count === 2) {
            return $labels[0].' and '.$labels[1];
        }

        $last = array_pop($labels);

        return implode(', ', $labels).', and '.$last;
    }
}
