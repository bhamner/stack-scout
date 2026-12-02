<?php

declare(strict_types=1);

namespace StackScout\Contracts;

interface CheckLock
{
    public function acquire(string $checkId): ?LockHandle;
}
