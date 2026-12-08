<?php

declare(strict_types=1);

namespace StackScout\Console\Presentation;

final class FormatElapsedSeconds
{
    public static function format(int $seconds): string
    {
        if ($seconds < 0) {
            $seconds = 0;
        }

        if ($seconds < 60) {
            return $seconds.'s';
        }

        if ($seconds < 3600) {
            $minutes = intdiv($seconds, 60);

            return $minutes.'m';
        }

        if ($seconds < 86400) {
            $hours = intdiv($seconds, 3600);
            $minutes = intdiv($seconds % 3600, 60);

            return $minutes === 0 ? $hours.'h' : $hours.'h'.$minutes.'m';
        }

        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);

        return $hours === 0 ? $days.'d' : $days.'d'.$hours.'h';
    }

    public static function formatAgo(int $seconds): string
    {
        if ($seconds < 5) {
            return 'just now';
        }

        return self::format($seconds).' ago';
    }
}
