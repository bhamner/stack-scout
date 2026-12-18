<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use DateTimeImmutable;
use StackScout\Findings\Category;
use StackScout\Findings\Evidence;
use StackScout\Findings\Finding;
use StackScout\Findings\Observation;
use StackScout\Findings\Remediation;
use StackScout\Findings\ReportState;
use StackScout\Findings\Resource;
use StackScout\Findings\ResourceType;
use StackScout\Findings\Severity;

final class BuildModelRetirementFindings
{
    public function __construct(private readonly DescribeModelLifecycle $describe = new DescribeModelLifecycle) {}

    /**
     * @param  list<Observation>  $observations
     * @return list<Finding>
     */
    public function build(
        string $checkId,
        ModelConfiguration $configuration,
        array $observations,
        DateTimeImmutable $now,
        LifecycleSeverityThresholds $thresholds,
    ): array {
        $matched = [];

        foreach ($observations as $observation) {
            $matched[$observation->provider."\0".$observation->modelId] = $observation;
        }

        $variables = [];
        $selected = [];

        foreach ($configuration->models as $model) {
            $key = $model->provider."\0".$model->modelId;

            if (! isset($matched[$key])) {
                continue;
            }

            $variables[$key][$model->variable] = $model->variable;
            $selected[$key] = $matched[$key];
        }

        $findings = [];

        foreach ($selected as $key => $observation) {
            $findings[] = $this->finding($checkId, $observation, array_values($variables[$key]), $now, $thresholds);
        }

        return $findings;
    }

    /**
     * @param  list<string>  $variables
     */
    private function finding(
        string $checkId,
        Observation $observation,
        array $variables,
        DateTimeImmutable $now,
        LifecycleSeverityThresholds $thresholds,
    ): Finding {
        $deadline = $observation->retirementDate === null
            ? null
            : new DateTimeImmutable($observation->retirementDate.'T00:00:00Z');
        $replacement = $observation->replacement;
        $skeleton = new Finding(
            Finding::identity($checkId, 'model-retirement', substr(hash('sha256', $observation->provider.'/'.$observation->modelId), 0, 32)),
            $checkId,
            Category::ModelLifecycle,
            Severity::Info,
            new Resource(ResourceType::Model, $observation->modelId, $observation->provider),
            'Lifecycle',
            new Evidence(null, $variables, $observation->status, null, null, null, $observation->datePrecision),
            $observation->source,
            $replacement === null ? null : new Remediation('The provider names '.$replacement.' as the replacement.', [], $replacement),
            null,
            $now,
            $deadline,
            ReportState::Fresh,
        );

        return $this->describe->present($skeleton, $now, $thresholds);
    }
}
