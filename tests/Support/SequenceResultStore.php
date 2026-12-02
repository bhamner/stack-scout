<?php

declare(strict_types=1);

namespace Tests\Support;

use StackScout\Contracts\CheckLock;
use StackScout\Contracts\LockHandle;
use StackScout\Contracts\ResultStore;
use StackScout\Engine\CheckRecord;

final class SequenceResultStore implements ResultStore
{
    /** @var list<CheckRecord> */
    public array $saved = [];

    /**
     * @param  list<CheckRecord|null>  $records
     */
    public function __construct(private array $records) {}

    public function load(string $checkId): ?CheckRecord
    {
        if ($this->records === []) {
            return null;
        }

        return array_shift($this->records);
    }

    public function save(string $checkId, CheckRecord $record): void
    {
        $this->saved[] = $record;
    }
}

final class OpenLock implements CheckLock
{
    public function acquire(string $checkId): ?LockHandle
    {
        return new class implements LockHandle
        {
            public function release(): void {}
        };
    }
}
