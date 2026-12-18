<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use DateTimeImmutable;
use StackScout\Findings\Finding;
use StackScout\Findings\Severity;

final class DescribeModelLifecycle
{
    public function present(Finding $finding, DateTimeImmutable $now, LifecycleSeverityThresholds $thresholds): Finding
    {
        $date = $finding->deadline?->format('Y-m-d');
        $precision = $finding->evidence->datePrecision ?? 'unknown';
        $status = $finding->evidence->sourceSeverity ?? 'unknown';
        $days = $date === null ? null : $this->daysUntil($date, $now);

        return new Finding(
            $finding->id,
            $finding->checkId,
            $finding->category,
            $this->severity($status, $days, $precision, $thresholds),
            $finding->resource,
            $this->title($status, $date, $days, $precision),
            $finding->evidence,
            $finding->source,
            $finding->remediation,
            $finding->firstSeenAt,
            $finding->observedAt,
            $finding->deadline,
            $finding->freshness,
        );
    }

    public function severity(string $status, ?int $days, string $precision, LifecycleSeverityThresholds $thresholds): Severity
    {
        if ($status === 'retired') {
            return Severity::Critical;
        }

        if ($days === null || $precision === 'unknown') {
            return $status === 'deprecated' ? Severity::Medium : Severity::Info;
        }

        if ($precision === 'earliest') {
            if ($status === 'deprecated') {
                return Severity::Medium;
            }

            return $days < 0 ? Severity::Low : Severity::Info;
        }

        $confirmed = $this->confirmed($days, $thresholds);

        if ($precision === 'tentative') {
            $stepped = $this->stepDown($confirmed);

            return $status === 'deprecated' && $stepped === Severity::Info ? Severity::Low : $stepped;
        }

        return $confirmed;
    }

    public function daysUntil(string $date, DateTimeImmutable $now): int
    {
        $today = new DateTimeImmutable($now->format('Y-m-d').'T00:00:00Z');
        $target = new DateTimeImmutable($date.'T00:00:00Z');

        return (int) (($target->getTimestamp() - $today->getTimestamp()) / 86400);
    }

    private function confirmed(int $days, LifecycleSeverityThresholds $thresholds): Severity
    {
        if ($days < 0 || $days <= $thresholds->criticalDays) {
            return Severity::Critical;
        }

        if ($days <= $thresholds->highDays) {
            return Severity::High;
        }

        if ($days <= $thresholds->mediumDays) {
            return Severity::Medium;
        }

        return Severity::Low;
    }

    private function stepDown(Severity $severity): Severity
    {
        return match ($severity) {
            Severity::Critical => Severity::High,
            Severity::High => Severity::Medium,
            Severity::Medium => Severity::Low,
            Severity::Low, Severity::Info, Severity::Unknown => Severity::Info,
        };
    }

    private function title(string $status, ?string $date, ?int $days, string $precision): string
    {
        if ($status === 'retired') {
            return 'Confirmed retirement.'.($date === null ? '' : ' Shutdown date '.$date.'.');
        }

        if ($date === null || $days === null || $precision === 'unknown') {
            return $status === 'deprecated'
                ? 'Deprecated. No shutdown date was announced.'
                : 'No shutdown date was announced. A missing date is not proof the model is active.';
        }

        $when = $this->when($days);

        if ($precision === 'earliest') {
            $window = $days < 0
                ? 'The earliest announced date '.$date.' has passed.'
                : 'Not scheduled to shut down before '.$date.'.';

            return ($status === 'deprecated' ? 'Deprecated. ' : '').$window.' The retirement date is not confirmed.';
        }

        if ($precision === 'tentative') {
            return $days < 0
                ? 'Tentative shutdown '.$date.' has passed · '.$when.'. This is not a confirmed retirement.'
                : 'Tentative shutdown '.$date.' · '.$when.'. This date is not confirmed.';
        }

        if ($days < 0) {
            return 'Scheduled shutdown '.$date.' has passed · '.$when.'. The model is still listed, so this is not a confirmed retirement.';
        }

        return 'Shuts down '.$date.' · '.$when.'.';
    }

    private function when(int $days): string
    {
        if ($days === 0) {
            return 'today';
        }

        if ($days === 1) {
            return '1 day remaining';
        }

        if ($days === -1) {
            return '1 day ago';
        }

        if ($days > 1) {
            return $days.' days remaining';
        }

        return abs($days).' days ago';
    }
}
