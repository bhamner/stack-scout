<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use StackScout\Engine\Diagnostic;

final readonly class AiDiscovery
{
    /**
     * @param  list<AiIntegration>  $integrations
     * @param  list<string>  $providers
     * @param  list<string>  $contactableProviders
     */
    public function __construct(
        public array $integrations,
        public array $providers,
        public array $contactableProviders,
        public bool $readable,
        public ?Diagnostic $failure,
    ) {}

    public static function unreadable(Diagnostic $failure): self
    {
        return new self([], [], [], false, $failure);
    }

    /**
     * @param  list<AiIntegration>  $integrations
     */
    public static function found(array $integrations): self
    {
        $providers = [];
        $contactable = [];

        foreach ($integrations as $integration) {
            foreach ($integration->providers as $provider) {
                $providers[$provider] = true;

                if ($integration->kind === AiPackageKind::Provider) {
                    $contactable[$provider] = true;
                }
            }
        }

        return new self(
            $integrations,
            AiProviders::ordered(array_keys($providers)),
            AiProviders::ordered(array_keys($contactable)),
            true,
            null,
        );
    }
}
