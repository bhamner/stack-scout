<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use DateTimeImmutable;
use StackScout\Findings\Category;
use StackScout\Findings\Finding;

final class RefreshModelLifecycleFindings
{
    public function __construct(private readonly DescribeModelLifecycle $describe = new DescribeModelLifecycle) {}

    /**
     * @param  list<Finding>  $findings
     * @param  array<string, LifecycleSeverityThresholds>  $thresholds
     * @return list<Finding>
     */
    public function apply(array $findings, DateTimeImmutable $now, array $thresholds): array
    {
        $refreshed = [];

        foreach ($findings as $finding) {
            if ($finding->category !== Category::ModelLifecycle) {
                $refreshed[] = $finding;

                continue;
            }

            $refreshed[] = $this->describe->present(
                $finding,
                $now,
                $thresholds[$finding->checkId] ?? new LifecycleSeverityThresholds,
            );
        }

        return $refreshed;
    }
}
