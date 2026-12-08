<?php

declare(strict_types=1);

namespace Tests\Support;

use InvalidArgumentException;
use RuntimeException;
use StackScout\Configuration\RelativePath;
use StackScout\Contracts\CheckProvider;
use StackScout\Engine\Applicability;
use StackScout\Engine\CheckContext;
use StackScout\Engine\CheckResult;

final class TestProvider implements CheckProvider
{
    public int $runs = 0;

    private readonly Applicability $applicability;

    /**
     * @param  list<string>  $inputs
     */
    public function __construct(
        private readonly CheckResult $result,
        private readonly string $id = 'synthetic',
        private readonly bool $offline = true,
        private readonly array $inputs = ['composer.lock'],
        private readonly bool $fail = false,
        ?Applicability $applicability = null,
        private readonly string $revision = 'synthetic-1',
    ) {
        $this->applicability = $applicability ?? Applicability::applicable();
    }

    public function id(): string
    {
        return $this->id;
    }

    public function revision(): string
    {
        return $this->revision;
    }

    public function worksOffline(): bool
    {
        return $this->offline;
    }

    public function applicability(CheckContext $context): Applicability
    {
        return $this->applicability;
    }

    public function inputs(CheckContext $context): array
    {
        return $this->inputs;
    }

    public function factors(CheckContext $context): array
    {
        return [];
    }

    public function run(CheckContext $context): CheckResult
    {
        $this->runs++;

        if ($this->fail) {
            throw new RuntimeException('Synthetic source failed.');
        }

        return $this->result;
    }

    public function validateOptions(array $options): void
    {
        foreach ($options as $key => $value) {
            if (! is_string($key) || ! in_array($key, ['scope', 'include_dev', 'inputs'], true)) {
                throw new InvalidArgumentException('Unknown option ['.$key.'].');
            }

            if ($key === 'scope' && $value !== 'all' && $value !== 'direct') {
                throw new InvalidArgumentException('Scope must be all or direct.');
            }

            if ($key === 'include_dev' && ! is_bool($value)) {
                throw new InvalidArgumentException('include_dev must be a boolean.');
            }

            if ($key === 'inputs') {
                if (! is_array($value) || ! array_is_list($value)) {
                    throw new InvalidArgumentException('inputs must be a list of relative paths.');
                }

                foreach ($value as $input) {
                    if (! is_string($input)) {
                        throw new InvalidArgumentException('inputs must be a list of relative paths.');
                    }

                    RelativePath::parse($input);
                }
            }
        }
    }
}
