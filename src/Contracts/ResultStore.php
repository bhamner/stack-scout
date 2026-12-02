<?php

declare(strict_types=1);

namespace StackScout\Contracts;

use StackScout\Engine\CheckRecord;

interface ResultStore
{
    public function load(string $checkId): ?CheckRecord;

    public function save(string $checkId, CheckRecord $record): void;
}
