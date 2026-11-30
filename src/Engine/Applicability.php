<?php

declare(strict_types=1);

namespace StackScout\Engine;

use InvalidArgumentException;

final readonly class Applicability
{
    public function __construct(
        public ApplicabilityStatus $status,
        public string $reason = '',
    ) {
        if ($status === ApplicabilityStatus::Inapplicable && $reason === '') {
            throw new InvalidArgumentException('An inapplicable check needs a reason.');
        }
    }

    public static function applicable(): self
    {
        return new self(ApplicabilityStatus::Applicable);
    }

    public static function inapplicable(string $reason): self
    {
        return new self(ApplicabilityStatus::Inapplicable, $reason);
    }
}
