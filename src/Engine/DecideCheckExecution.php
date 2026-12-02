<?php

declare(strict_types=1);

namespace StackScout\Engine;

use DateTimeImmutable;
use StackScout\Configuration\CheckDefinition;
use StackScout\Contracts\CheckProvider;
use StackScout\Findings\ReportState;
use StackScout\Findings\UtcInstant;

final class DecideCheckExecution
{
    public function decide(
        CheckDefinition $definition,
        CheckProvider $provider,
        Applicability $applicability,
        ?CheckRecord $record,
        string $fingerprint,
        DateTimeImmutable $now,
        bool $offline,
        bool $force,
    ): DueDecision {
        $now = UtcInstant::normalize($now);

        if (! $definition->enabled) {
            return $this->skip(DueReason::Disabled);
        }

        if ($applicability->status === ApplicabilityStatus::Inapplicable) {
            return $this->skip(DueReason::Inapplicable);
        }

        if ($definition->interval->manual && ! $force) {
            return $this->skip(DueReason::Manual);
        }

        $reusable = $this->reusable($definition, $provider, $record, $fingerprint, $now);

        if ($offline && ! $provider->worksOffline()) {
            if ($reusable) {
                return new DueDecision(false, true, DueReason::Offline, ReportState::Cached);
            }

            return new DueDecision(false, false, DueReason::Offline, $this->blockedState($record));
        }

        if ($this->clockReversed($record, $now)) {
            return new DueDecision(true, false, DueReason::ClockReversal, ReportState::Stale);
        }

        if ($force) {
            return new DueDecision(true, false, DueReason::Forced, $this->runningState($record));
        }

        if ($definition->interval->always) {
            return new DueDecision(true, false, DueReason::Always, $this->runningState($record));
        }

        if ($record === null) {
            return new DueDecision(true, false, DueReason::FirstExecution, ReportState::NotChecked);
        }

        if ($this->inputsChanged($record, $provider, $fingerprint)) {
            return new DueDecision(true, false, DueReason::InputsChanged, ReportState::Stale);
        }

        if ($this->inCooldown($record, $fingerprint, $now) && ! $reusable) {
            return new DueDecision(false, false, DueReason::Cooldown, $this->blockedState($record));
        }

        if ($reusable) {
            return new DueDecision(false, true, DueReason::Fresh, ReportState::Cached);
        }

        return new DueDecision(true, false, DueReason::Expired, $this->blockedState($record));
    }

    private function skip(DueReason $reason): DueDecision
    {
        return new DueDecision(false, false, $reason, ReportState::Skipped);
    }

    private function reusable(
        CheckDefinition $definition,
        CheckProvider $provider,
        ?CheckRecord $record,
        string $fingerprint,
        DateTimeImmutable $now,
    ): bool {
        $complete = $record?->lastComplete;

        if ($complete === null || $definition->interval->duration === null) {
            return false;
        }

        if ($complete->fingerprint !== $fingerprint || $complete->providerRevision !== $provider->revision()) {
            return false;
        }

        if ($complete->observedAt > $now) {
            return false;
        }

        $expiry = $complete->observedAt->modify('+'.$definition->interval->duration->seconds.' seconds');

        return $now < $expiry;
    }

    private function clockReversed(?CheckRecord $record, DateTimeImmutable $now): bool
    {
        foreach ([$record?->lastComplete, $record?->lastAttempt] as $snapshot) {
            if ($snapshot !== null && $snapshot->observedAt > $now) {
                return true;
            }
        }

        return false;
    }

    private function inputsChanged(CheckRecord $record, CheckProvider $provider, string $fingerprint): bool
    {
        $reference = $record->lastComplete ?? $record->lastAttempt;

        if ($reference === null) {
            return false;
        }

        return $reference->fingerprint !== $fingerprint || $reference->providerRevision !== $provider->revision();
    }

    private function inCooldown(CheckRecord $record, string $fingerprint, DateTimeImmutable $now): bool
    {
        $attempt = $record->lastAttempt;

        if ($record->retryAfter === null || $attempt === null) {
            return false;
        }

        if ($attempt->fingerprint !== $fingerprint || $attempt->result->completeness === Completeness::Complete) {
            return false;
        }

        return $now < $record->retryAfter;
    }

    private function blockedState(?CheckRecord $record): ReportState
    {
        return $record?->lastComplete === null ? ReportState::Unavailable : ReportState::Stale;
    }

    private function runningState(?CheckRecord $record): ReportState
    {
        return $record === null ? ReportState::NotChecked : ReportState::Stale;
    }
}
