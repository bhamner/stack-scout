<?php

declare(strict_types=1);

namespace StackScout\Findings;

enum Severity: string
{
    case Unknown = 'unknown';
    case Info = 'info';
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
    case Critical = 'critical';

    public function rank(): ?int
    {
        return match ($this) {
            self::Unknown => null,
            self::Info => 1,
            self::Low => 2,
            self::Medium => 3,
            self::High => 4,
            self::Critical => 5,
        };
    }

    public function isAtLeast(self $threshold): bool
    {
        $rank = $this->rank();
        $thresholdRank = $threshold->rank();

        if ($rank === null || $thresholdRank === null) {
            return false;
        }

        return $rank >= $thresholdRank;
    }
}
