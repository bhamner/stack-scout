<?php

declare(strict_types=1);

namespace StackScout\Configuration;

use Symfony\Component\Yaml\Yaml;

final class RenderProjectConfiguration
{
    public function render(ProjectConfiguration $configuration): string
    {
        $checks = [];

        foreach ($configuration->checks as $id => $check) {
            $entry = [
                'provider' => $check->provider,
                'enabled' => $check->enabled,
                'interval' => $this->interval($check->interval),
                'timeout' => $this->duration($check->timeout),
            ];

            if ($check->invalidateOn !== []) {
                $entry['invalidate_on'] = $check->invalidateOn;
            }

            if ($check->options !== []) {
                $entry['options'] = $check->options;
            }

            $checks[$id] = $entry;
        }

        return Yaml::dump([
            'version' => $configuration->version,
            'policy' => [
                'report_on' => $configuration->policy->reportOn->value,
                'fail_on' => $configuration->policy->failOn->value ?? 'none',
                'incomplete' => $configuration->policy->incomplete->value,
                'ci_incomplete' => $configuration->policy->ciIncomplete->value,
            ],
            'checks' => $checks,
        ], 6, 2);
    }

    private function interval(Interval $interval): string
    {
        if ($interval->always) {
            return 'always';
        }

        if ($interval->manual || $interval->duration === null) {
            return 'manual';
        }

        return $this->duration($interval->duration);
    }

    private function duration(Duration $duration): string
    {
        foreach (['d' => 86400, 'h' => 3600, 'm' => 60] as $unit => $seconds) {
            if ($duration->seconds % $seconds === 0) {
                return intdiv($duration->seconds, $seconds).$unit;
            }
        }

        return $duration->seconds.'s';
    }
}
