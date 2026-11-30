<?php

declare(strict_types=1);

namespace StackScout\Configuration;

use InvalidArgumentException;

final readonly class ProjectConfiguration
{
    /**
     * @param  array<mixed>  $checks
     */
    public function __construct(
        public int $version,
        public Policy $policy,
        array $checks,
    ) {
        if ($version !== 1) {
            throw new InvalidArgumentException('Schema version must be 1.');
        }

        $indexed = [];

        foreach ($checks as $id => $check) {
            if (! is_string($id) || ! $check instanceof CheckDefinition || $check->id !== $id) {
                throw new InvalidArgumentException('Checks must be keyed by check id.');
            }

            $indexed[$id] = $check;
        }

        ksort($indexed);
        $this->checks = $indexed;
    }

    /**
     * @var array<string, CheckDefinition>
     */
    public array $checks;
}
