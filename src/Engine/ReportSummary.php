<?php

declare(strict_types=1);

namespace StackScout\Engine;

use InvalidArgumentException;

final readonly class ReportSummary
{
    public function __construct(
        public int $applicable,
        public int $executed,
        public int $cached,
        public int $incomplete,
        public int $blocking,
    ) {
        foreach ([$applicable, $executed, $cached, $incomplete, $blocking] as $count) {
            if ($count < 0) {
                throw new InvalidArgumentException('Summary counts must not be negative.');
            }
        }
    }
}
