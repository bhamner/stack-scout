<?php

declare(strict_types=1);

namespace StackScout\Configuration;

use InvalidArgumentException;

final readonly class CheckDefinition
{
    /**
     * @param  array<mixed>  $invalidateOn
     * @param  array<mixed>  $options
     */
    public function __construct(
        public string $id,
        public string $provider,
        public bool $enabled,
        public Interval $interval,
        public Duration $timeout,
        array $invalidateOn,
        array $options,
    ) {
        if (preg_match('/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$/', $id) !== 1) {
            throw new InvalidArgumentException('Check id must contain lowercase letters, numbers, dots, underscores, or hyphens.');
        }

        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $provider) !== 1) {
            throw new InvalidArgumentException('Provider id must contain lowercase letters, numbers, and hyphens.');
        }

        $this->invalidateOn = $this->paths($invalidateOn);
        $this->options = $this->optionMap($options);
    }

    /**
     * @var list<string>
     */
    public array $invalidateOn;

    /**
     * @var array<string, mixed>
     */
    public array $options;

    /**
     * @param  array<mixed>  $invalidateOn
     * @return list<string>
     */
    private function paths(array $invalidateOn): array
    {
        if (! array_is_list($invalidateOn)) {
            throw new InvalidArgumentException('Invalidation paths must be a list.');
        }

        $paths = [];

        foreach ($invalidateOn as $path) {
            if (! is_string($path)) {
                throw new InvalidArgumentException('Invalidation paths must be relative paths.');
            }

            $paths[] = RelativePath::parse($path)->value;
        }

        return $paths;
    }

    /**
     * @param  array<mixed>  $options
     * @return array<string, mixed>
     */
    private function optionMap(array $options): array
    {
        if ($options !== [] && array_is_list($options)) {
            throw new InvalidArgumentException('Options must be a mapping.');
        }

        $map = [];

        foreach ($options as $key => $value) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Options must use string keys.');
            }

            $map[$key] = $value;
        }

        return $map;
    }
}
