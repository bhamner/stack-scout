<?php

declare(strict_types=1);

namespace StackScout\Contracts;

use DateTimeImmutable;

interface Clock
{
    public function now(): DateTimeImmutable;
}
