<?php

declare(strict_types=1);

namespace StackScout\Engine;

use StackScout\Configuration\IncompleteHandling;
use StackScout\Configuration\Policy;
use StackScout\Findings\Finding;
use StackScout\Findings\ReportState;
use StackScout\Findings\Severity;

final class EvaluatePolicy
{
    /**
     * @param  list<string>  $untrusted
     */
    private const UNTRUSTED = ['corrupt_cache', 'unsupported_cache', 'lock_contention'];

    public function isIncomplete(ReportedCheck $check): bool
    {
        if ($this->hasCode($check, self::UNTRUSTED) || $this->hasCode($check, ['custom_command_not_allowed', 'offline_command'])) {
            return true;
        }

        if ($check->state === ReportState::Skipped) {
            return false;
        }

        return ! $check->coverageComplete;
    }

    /**
     * @param  list<ReportedCheck>  $checks
     * @param  list<Finding>  $findings
     */
    public function execute(Policy $policy, bool $ci, array $checks, array $findings): PolicyResult
    {
        $handling = $ci ? $policy->ciIncomplete : $policy->incomplete;
        $blocking = 0;
        $incomplete = false;
        $untrusted = false;

        foreach ($findings as $finding) {
            if ($this->blocks($policy->failOn, $finding)) {
                $blocking++;
            }
        }

        foreach ($checks as $check) {
            if ($this->isIncomplete($check)) {
                $incomplete = true;
            }

            if ($this->hasCode($check, self::UNTRUSTED)) {
                $untrusted = true;
            }
        }

        if ($untrusted) {
            $handling = IncompleteHandling::Fail;
        }

        $exit = 0;

        if ($incomplete && $handling === IncompleteHandling::Fail) {
            $exit = 2;
        }

        if ($blocking > 0) {
            $exit = 1;
        }

        return new PolicyResult($policy->failOn === null ? 'none' : $policy->failOn->value, $handling, $exit, $policy->reportOn);
    }

    private function blocks(?Severity $threshold, Finding $finding): bool
    {
        if ($threshold === null || $finding->severity === Severity::Unknown) {
            return false;
        }

        return $finding->severity->isAtLeast($threshold);
    }

    /**
     * @param  list<string>  $codes
     */
    private function hasCode(ReportedCheck $check, array $codes): bool
    {
        foreach ($check->diagnostics as $diagnostic) {
            if (in_array($diagnostic->code, $codes, true)) {
                return true;
            }
        }

        return false;
    }
}
