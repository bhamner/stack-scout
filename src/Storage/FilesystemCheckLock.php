<?php

declare(strict_types=1);

namespace StackScout\Storage;

use StackScout\Contracts\CheckLock;
use StackScout\Contracts\LockHandle;

final class FilesystemCheckLock implements CheckLock
{
    private readonly CachePaths $paths;

    public function __construct(string $projectRoot, private readonly int $waitSeconds = 5)
    {
        if ($waitSeconds < 0) {
            throw new StorageFailure('Lock wait must not be negative.');
        }

        $this->paths = new CachePaths($projectRoot);
    }

    public function acquire(string $checkId): ?LockHandle
    {
        $path = $this->paths->lock($checkId);

        if (is_link($path)) {
            throw new StorageFailure('Lock file must not be a symlink.');
        }

        $handle = fopen($path, 'c');

        if ($handle === false) {
            throw new StorageFailure('Lock file could not be opened.');
        }

        $attempts = ($this->waitSeconds * 50) + 1;

        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                chmod($path, 0600);

                return new HeldLock($handle);
            }

            if ($attempt < $attempts - 1) {
                usleep(20000);
            }
        }

        fclose($handle);

        return null;
    }
}
