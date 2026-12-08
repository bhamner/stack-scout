<?php

declare(strict_types=1);

namespace StackScout\Composer;

use InvalidArgumentException;
use StackScout\Engine\Scope;

final readonly class ComposerAuditOptions
{
    public function __construct(
        public Scope $scope,
        public bool $includeDev,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public static function from(array $options): self
    {
        foreach ($options as $key => $value) {
            if (! in_array($key, ['scope', 'include_dev'], true)) {
                throw new InvalidArgumentException('Unknown option ['.$key.'].');
            }
        }

        $scope = $options['scope'] ?? 'all';

        if ($scope !== 'all' && $scope !== 'direct') {
            throw new InvalidArgumentException('Scope must be all or direct.');
        }

        $includeDev = $options['include_dev'] ?? true;

        if (! is_bool($includeDev)) {
            throw new InvalidArgumentException('include_dev must be a boolean.');
        }

        return new self($scope === 'direct' ? Scope::Direct : Scope::All, $includeDev);
    }
}
