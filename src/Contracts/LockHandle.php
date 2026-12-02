<?php

declare(strict_types=1);

namespace StackScout\Contracts;

interface LockHandle
{
    public function release(): void;
}
