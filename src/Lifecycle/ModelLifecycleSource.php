<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

interface ModelLifecycleSource
{
    public function provider(): string;

    public function retrieve(LifecycleQuery $query): LifecycleRetrieval;
}
