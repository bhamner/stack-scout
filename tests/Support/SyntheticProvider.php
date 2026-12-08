<?php

declare(strict_types=1);

namespace Tests\Support;

use InvalidArgumentException;
use StackScout\Configuration\RelativePath;
use StackScout\Contracts\CheckProvider;
use StackScout\Engine\Applicability;
use StackScout\Engine\CheckContext;
use StackScout\Engine\CheckResult;

final class SyntheticProvider implements CheckProvider
{
    public const ID = 'synthetic';

    /**
     * @param  list<string>  $inputs
     */
    public function __construct(
        private readonly CheckResult $result,
        private readonly Applicability $applicability,
        private readonly array $inputs = [],
        private readonly string $revision = 'synthetic-1',
        private readonly bool $offline = true,
    ) {
        if ($revision === '') {
            throw new InvalidArgumentException('Provider revision must not be empty.');
        }

        $this->relativePaths($inputs);
    }

    public function id(): string
    {
        return self::ID;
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

    public function factors(CheckContext $context): array
    {
        return [];
    }

    public function inputs(CheckContext $context): array
    {
        if (! array_key_exists('inputs', $context->definition->options)) {
            return $this->inputs;
        }

        $inputs = $context->definition->options['inputs'];

        if (! is_array($inputs)) {
            throw new InvalidArgumentException('inputs must be a list of relative paths.');
        }

        return $this->relativePaths($inputs);
    }

    public function run(CheckContext $context): CheckResult
    {
        if ($context->definition->provider !== self::ID) {
            throw new InvalidArgumentException('Synthetic provider received a different provider id.');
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
                if (! is_array($value)) {
                    throw new InvalidArgumentException('inputs must be a list of relative paths.');
                }

                $this->relativePaths($value);
            }
        }
    }

    /**
     * @param  array<mixed>  $inputs
     * @return list<string>
     */
    private function relativePaths(array $inputs): array
    {
        if (! array_is_list($inputs)) {
            throw new InvalidArgumentException('inputs must be a list of relative paths.');
        }

        $paths = [];

        foreach ($inputs as $input) {
            if (! is_string($input)) {
                throw new InvalidArgumentException('inputs must be a list of relative paths.');
            }

            $paths[] = RelativePath::parse($input)->value;
        }

        return $paths;
    }
}
