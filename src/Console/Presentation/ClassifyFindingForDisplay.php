<?php

declare(strict_types=1);

namespace StackScout\Console\Presentation;

use StackScout\Findings\Category;
use StackScout\Findings\Finding;
use StackScout\Findings\Severity;

final class ClassifyFindingForDisplay
{
    public function tier(Finding $finding, Severity $reportOn): FindingDisplayTier
    {
        if ($finding->category === Category::AiIntegration) {
            return FindingDisplayTier::Integration;
        }

        if ($finding->category === Category::ModelLifecycle && ! $finding->severity->isAtLeast(Severity::Low)) {
            return FindingDisplayTier::Integration;
        }

        if ($finding->category === Category::AbandonedDependency
            || $finding->category === Category::ModelLifecycle) {
            return FindingDisplayTier::Prominent;
        }

        if ($finding->severity === Severity::Unknown) {
            return FindingDisplayTier::Prominent;
        }

        if ($finding->severity->isAtLeast($reportOn)) {
            return FindingDisplayTier::Actionable;
        }

        return FindingDisplayTier::BelowThreshold;
    }
}
