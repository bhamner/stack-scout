<?php

declare(strict_types=1);

namespace StackScout\Storage;

use InvalidArgumentException;
use StackScout\Contracts\LockHandle;

final class HeldLock implements LockHandle
{
    public function __construct(private mixed $handle)
    {
        if (! is_resource($handle)) {
            throw new InvalidArgumentException('Lock handle must be a file.');
        }
    }

    public function release(): void
    {
        if (! is_resource($this->handle)) {
            return;
        }

        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
    }
}
