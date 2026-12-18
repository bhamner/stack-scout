<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

final readonly class AiIntegration
{
    /**
     * @param  list<string>  $providers
     */
    public function __construct(
        public string $ecosystem,
        public string $package,
        public AiPackageKind $kind,
        public AiPackageOrigin $origin,
        public array $providers,
        public bool $dev,
        public bool $optional,
        public bool $additionalProvidersUnmonitored,
        public string $sourceUrl,
        public bool $legacy,
    ) {}
}
