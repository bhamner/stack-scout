<?php

declare(strict_types=1);

namespace StackScout\Engine;

use InvalidArgumentException;
use StackScout\Configuration\CheckDefinition;
use StackScout\Contracts\CheckProvider;
use StackScout\Contracts\Clock;

final readonly class FingerprintCheckInputs
{
    public function __construct(private Clock $clock) {}

    public function hash(string $projectRoot, CheckDefinition $definition, CheckProvider $provider, bool $offline = false): InputFingerprint
    {
        if ($provider->id() !== $definition->provider) {
            throw new InvalidArgumentException('Provider does not match the check.');
        }

        $context = CheckContext::open($projectRoot, $definition, $this->clock, $offline);
        $paths = array_values(array_unique(array_merge(
            $provider->inputs($context),
            $definition->invalidateOn,
        )));

        return InputFingerprint::from(
            $context->projectRoot,
            $definition->id,
            $provider->id(),
            $provider->revision(),
            $definition->options,
            $paths,
            $provider->factors($context),
        );
    }
}
