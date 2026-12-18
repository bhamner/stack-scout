<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use InvalidArgumentException;

final readonly class AiPackage
{
    /**
     * @param  list<string>  $providers
     */
    public function __construct(
        public string $ecosystem,
        public string $name,
        public AiPackageKind $kind,
        public AiPackageOrigin $origin,
        public array $providers,
        public bool $additionalProvidersUnmonitored,
        public string $sourceUrl,
        public bool $legacy = false,
    ) {
        if (! in_array($ecosystem, ['composer', 'npm'], true)) {
            throw new InvalidArgumentException('Package ecosystem must be composer or npm.');
        }

        if ($name === '') {
            throw new InvalidArgumentException('Package name must not be empty.');
        }

        if ($providers === []) {
            throw new InvalidArgumentException('Package providers must be known and ordered.');
        }

        $seen = [];

        foreach ($providers as $provider) {
            if (preg_match('/^[a-z][a-z0-9-]{0,31}$/', $provider) !== 1 || isset($seen[$provider])) {
                throw new InvalidArgumentException('Package provider is not recognized.');
            }

            $seen[$provider] = true;
        }

        if (preg_match('#^https://#', $sourceUrl) !== 1) {
            throw new InvalidArgumentException('Package source URL must use https.');
        }
    }
}
