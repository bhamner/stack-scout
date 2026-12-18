<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use InvalidArgumentException;

final readonly class LifecycleSeverityThresholds
{
    public function __construct(
        public int $criticalDays = 7,
        public int $highDays = 30,
        public int $mediumDays = 90,
    ) {
        if ($criticalDays < 1 || $highDays <= $criticalDays || $mediumDays <= $highDays || $mediumDays > 3650) {
            throw new InvalidArgumentException('Lifecycle thresholds must increase from critical to high to medium.');
        }
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function from(array $value): self
    {
        foreach (array_keys($value) as $key) {
            if (! in_array($key, ['critical_days', 'high_days', 'medium_days'], true)) {
                throw new InvalidArgumentException('Unknown lifecycle threshold ['.$key.'].');
            }
        }

        return new self(
            self::days($value['critical_days'] ?? 7, 'critical_days'),
            self::days($value['high_days'] ?? 30, 'high_days'),
            self::days($value['medium_days'] ?? 90, 'medium_days'),
        );
    }

    private static function days(mixed $value, string $name): int
    {
        if (! is_int($value)) {
            throw new InvalidArgumentException('Lifecycle threshold ['.$name.'] must be a positive integer.');
        }

        return $value;
    }
}
