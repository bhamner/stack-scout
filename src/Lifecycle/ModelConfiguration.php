<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use StackScout\Engine\Diagnostic;

final readonly class ModelConfiguration
{
    /**
     * @param  list<ConfiguredModel>  $models
     * @param  list<string>  $unconfiguredProviders
     * @param  array<string, list<AiIntegration>>  $packagesByProvider
     * @param  list<AiIntegration>  $multiWithoutModel
     */
    public function __construct(
        public array $models,
        public array $unconfiguredProviders,
        public array $packagesByProvider,
        public array $multiWithoutModel,
        public ?Diagnostic $failure,
    ) {}

    /**
     * @return list<string>
     */
    public function monitoredProviders(): array
    {
        $providers = [];

        foreach ($this->models as $model) {
            $providers[$model->provider] = true;
        }

        return AiProviders::ordered(array_keys($providers));
    }

    /**
     * @return list<string>
     */
    public function modelIds(string $provider): array
    {
        $ids = [];

        foreach ($this->models as $model) {
            if ($model->provider === $provider && ! in_array($model->modelId, $ids, true)) {
                $ids[] = $model->modelId;
            }
        }

        return $ids;
    }
}
