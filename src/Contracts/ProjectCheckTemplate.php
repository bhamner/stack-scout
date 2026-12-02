<?php

declare(strict_types=1);

namespace StackScout\Contracts;

use StackScout\Configuration\CheckDefinition;

interface ProjectCheckTemplate
{
    public function providerId(): string;

    public function checkId(): string;

    /**
     * @return list<string>
     */
    public function manifestNames(): array;

    public function definition(): CheckDefinition;
}
