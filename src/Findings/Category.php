<?php

declare(strict_types=1);

namespace StackScout\Findings;

enum Category: string
{
    case Vulnerability = 'vulnerability';
    case AbandonedDependency = 'abandoned_dependency';
    case ModelLifecycle = 'model_lifecycle';
    case AiIntegration = 'ai_integration';
    case Custom = 'custom';
}
