<?php

declare(strict_types=1);

namespace StackScout\Contracts;

use StackScout\Engine\Applicability;
use StackScout\Engine\CheckContext;
use StackScout\Engine\CheckResult;

interface CheckProvider
{
    public function id(): string;

    public function revision(): string;

    public function worksOffline(): bool;

    public function applicability(CheckContext $context): Applicability;

    /**
     * @return list<string>
     */
    public function inputs(CheckContext $context): array;

    /**
     * Non-secret values that change the result and are not project files.
     * Credential material must not appear here.
     *
     * @return array<string, string>
     */
    public function factors(CheckContext $context): array;

    public function run(CheckContext $context): CheckResult;

    /**
     * @param  array<string, mixed>  $options
     */
    public function validateOptions(array $options): void;
}
