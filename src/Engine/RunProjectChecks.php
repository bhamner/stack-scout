<?php

declare(strict_types=1);

namespace StackScout\Engine;

use DateTimeImmutable;
use InvalidArgumentException;
use StackScout\Configuration\CheckDefinition;
use StackScout\Configuration\InvalidConfiguration;
use StackScout\Configuration\ProjectConfiguration;
use StackScout\Contracts\CheckLock;
use StackScout\Contracts\CheckProvider;
use StackScout\Contracts\Clock;
use StackScout\Contracts\ResultStore;
use StackScout\Findings\Finding;
use StackScout\Findings\Observation;
use StackScout\Findings\ReportState;
use StackScout\Findings\Severity;
use StackScout\Findings\Source;
use StackScout\Findings\UtcInstant;
use StackScout\Lifecycle\LifecycleSeverityThresholds;
use StackScout\Lifecycle\ModelLifecycleOptions;
use StackScout\Lifecycle\RefreshModelLifecycleFindings;
use StackScout\Storage\CorruptCache;
use Throwable;

final class RunProjectChecks
{
    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly ResultStore $store,
        private readonly CheckLock $locks,
        private readonly FingerprintCheckInputs $fingerprints,
        private readonly Clock $clock,
        private readonly DecideCheckExecution $decisions = new DecideCheckExecution,
        private readonly EvaluatePolicy $policy = new EvaluatePolicy,
    ) {}

    public function execute(ProjectConfiguration $configuration, string $projectRoot, RunRequest $request): Report
    {
        $now = UtcInstant::normalize($this->clock->now());
        $outcomes = [];

        foreach ($this->selected($configuration, $request) as $definition) {
            $outcomes[] = $this->one($configuration, $projectRoot, $definition, $request, $now);
        }

        $checks = [];
        $findings = [];
        $applicable = 0;
        $executed = 0;
        $cached = 0;
        $incomplete = 0;

        foreach ($outcomes as $outcome) {
            $checks[] = $outcome->check;
            foreach ($outcome->findings as $finding) {
                $findings[] = $finding;
            }

            if ($outcome->applicable) {
                $applicable++;
            }

            if ($outcome->executed) {
                $executed++;
            }

            if ($outcome->cached) {
                $cached++;
            }

            if ($this->policy->isIncomplete($outcome->check)) {
                $incomplete++;
            }
        }

        $findings = (new RefreshModelLifecycleFindings)->apply($findings, $now, $this->lifecycleThresholds($configuration));
        $blocking = 0;
        $result = $this->policy->execute($configuration->policy, $request->ci, $checks, $findings);

        foreach ($findings as $finding) {
            if ($this->blocks($configuration, $finding)) {
                $blocking++;
            }
        }

        return new Report(
            1,
            $now,
            $checks,
            $findings,
            new ReportSummary($applicable, $executed, $cached, $incomplete, $blocking),
            $result,
        );
    }

    /**
     * @return array<string, LifecycleSeverityThresholds>
     */
    private function lifecycleThresholds(ProjectConfiguration $configuration): array
    {
        $thresholds = [];

        foreach ($configuration->checks as $id => $definition) {
            if ($definition->provider !== 'model-lifecycle') {
                continue;
            }

            try {
                $thresholds[$id] = ModelLifecycleOptions::from($definition->options)->thresholds;
            } catch (InvalidArgumentException) {
                $thresholds[$id] = new LifecycleSeverityThresholds;
            }
        }

        return $thresholds;
    }

    /**
     * @return list<CheckDefinition>
     */
    private function selected(ProjectConfiguration $configuration, RunRequest $request): array
    {
        if ($request->only === []) {
            return array_values($configuration->checks);
        }

        $selected = [];

        foreach ($request->only as $id) {
            if (! isset($configuration->checks[$id])) {
                throw new InvalidConfiguration('Unknown check ['.$id.'].');
            }

            $selected[$id] = $configuration->checks[$id];
        }

        return array_values($selected);
    }

    private function one(
        ProjectConfiguration $configuration,
        string $projectRoot,
        CheckDefinition $definition,
        RunRequest $request,
        DateTimeImmutable $now,
    ): CheckOutcome {
        if (! $definition->enabled) {
            return $this->skipped($definition, DueReason::Disabled, 'This check is disabled.', null, false);
        }

        $provider = $this->providers->get($definition->provider);
        $context = CheckContext::open($projectRoot, $definition, $this->clock, $request->offline, $request->verbose);
        $applicability = $provider->applicability($context);

        if ($applicability->status === ApplicabilityStatus::Inapplicable) {
            return $this->skipped($definition, DueReason::Inapplicable, $applicability->reason, null, false);
        }

        $fingerprint = $this->fingerprints->hash($projectRoot, $definition, $provider, $request->offline);

        if ($provider->id() === 'custom-command' && ! $request->allowCustom) {
            $loaded = $this->load($definition->id);

            return $this->assemble(
                $definition,
                $loaded->record,
                ReportState::Skipped,
                false,
                array_merge($loaded->diagnostics, [new Diagnostic('custom_command_not_allowed', 'Custom commands run only with --allow-custom.')]),
                false,
                ReportState::Stale,
                true,
            );
        }

        if ($provider->id() === 'custom-command' && $request->offline) {
            $loaded = $this->load($definition->id);

            return $this->assemble(
                $definition,
                $loaded->record,
                $loaded->record?->lastComplete === null ? ReportState::Unavailable : ReportState::Stale,
                false,
                array_merge($loaded->diagnostics, [new Diagnostic('offline_command', 'Custom commands do not run offline.')]),
                false,
                ReportState::Stale,
                true,
            );
        }

        $loaded = $this->load($definition->id);
        $decision = $this->decide($definition, $provider, $applicability, $loaded->record, $fingerprint->value, $now, $request);

        if (! $request->execute || ! $decision->execute) {
            return $this->fromDecision($definition, $loaded, $decision, false);
        }

        $lock = $this->locks->acquire($definition->id);

        if ($lock === null) {
            return $this->assemble(
                $definition,
                $loaded->record,
                ReportState::Unavailable,
                false,
                array_merge($loaded->diagnostics, [new Diagnostic('lock_contention', 'Another check holds the lock.')]),
                false,
                ReportState::Stale,
                true,
            );
        }

        try {
            $loaded = $this->load($definition->id);
            $decision = $this->decide($definition, $provider, $applicability, $loaded->record, $fingerprint->value, $now, $request);

            if (! $decision->execute) {
                return $this->fromDecision($definition, $loaded, $decision, false);
            }

            $result = $this->run($provider, $context);
            $snapshot = new CheckSnapshot(
                $this->retainFirstSeen($result, $loaded->record, $now),
                $fingerprint->value,
                $provider->revision(),
                $now,
            );
            $record = ($loaded->record ?? new CheckRecord(null, null, null))->recordAttempt($snapshot);
            $record = $result->completeness === Completeness::Complete
                ? $record->withRetryAfter(null)
                : $record->withRetryAfter(FailureCooldown::until($now, $result->retryAfter));
            $this->store->save($definition->id, $record);
            $state = $result->completeness === Completeness::Complete
                ? ReportState::Fresh
                : ($record->lastComplete === null ? ReportState::Unavailable : ReportState::Stale);
            $diagnostics = $result->completeness === Completeness::Complete ? [] : $loaded->diagnostics;

            return $this->assemble(
                $definition,
                $record,
                $state,
                $state === ReportState::Fresh && $result->coverage->complete,
                array_merge($diagnostics, $result->diagnostics),
                true,
                $state === ReportState::Fresh ? ReportState::Fresh : ReportState::Stale,
                true,
            );
        } finally {
            $lock->release();
        }
    }

    private function fromDecision(CheckDefinition $definition, CacheLoad $loaded, DueDecision $decision, bool $executed): CheckOutcome
    {
        $state = $loaded->diagnostics !== [] && $loaded->record === null
            ? ReportState::Unavailable
            : $decision->state;
        $diagnostics = $loaded->diagnostics;
        $reason = $this->reason($decision->reason);

        if ($reason !== null) {
            $diagnostics[] = $reason;
        }

        if ($state === ReportState::NotChecked) {
            $diagnostics[] = new Diagnostic('not_checked', 'This check has not run.');
        }

        $coverageComplete = $decision->reason === DueReason::Manual
            || ($decision->reusable && ($loaded->record?->lastComplete?->result->coverage->complete ?? false));

        return $this->assemble(
            $definition,
            $loaded->record,
            $state,
            $coverageComplete,
            array_merge($diagnostics, $loaded->record?->lastAttempt?->result->diagnostics ?? []),
            $executed,
            $decision->reusable ? ReportState::Cached : ReportState::Stale,
            true,
        );
    }

    private function decide(
        CheckDefinition $definition,
        CheckProvider $provider,
        Applicability $applicability,
        ?CheckRecord $record,
        string $fingerprint,
        DateTimeImmutable $now,
        RunRequest $request,
    ): DueDecision {
        return $this->decisions->decide(
            $definition,
            $provider,
            $applicability,
            $record,
            $fingerprint,
            $now,
            $request->execute && $request->offline,
            $request->execute && $request->force,
        );
    }

    private function run(CheckProvider $provider, CheckContext $context): CheckResult
    {
        try {
            return $provider->run($context);
        } catch (Throwable $throwable) {
            return new CheckResult(
                Completeness::Unavailable,
                [],
                $this->coverage($context->definition, false),
                [new Diagnostic('provider_failed', $this->safeMessage($throwable))],
                new Source($provider->id()),
            );
        }
    }

    private function load(string $checkId): CacheLoad
    {
        try {
            return new CacheLoad($this->store->load($checkId), []);
        } catch (CorruptCache $exception) {
            return new CacheLoad(null, [new Diagnostic($exception->diagnosticCode, $exception->getMessage())]);
        }
    }

    private function retainFirstSeen(CheckResult $result, ?CheckRecord $record, DateTimeImmutable $now): CheckResult
    {
        $previous = [];

        foreach ($record?->unresolvedFindings() ?? [] as $finding) {
            if ($finding->firstSeenAt !== null) {
                $previous[$finding->id] = $finding->firstSeenAt;
            }
        }

        $findings = [];

        foreach ($result->findings as $finding) {
            $firstSeen = $previous[$finding->id] ?? null;

            if ($firstSeen !== null && ($finding->firstSeenAt === null || $firstSeen < $finding->firstSeenAt)) {
                $findings[] = $finding->presented($finding->freshness, $firstSeen);

                continue;
            }

            if ($finding->firstSeenAt === null) {
                $findings[] = $finding->presented($finding->freshness, $now);

                continue;
            }

            $findings[] = $finding;
        }

        return new CheckResult(
            $result->completeness,
            $findings,
            $result->coverage,
            $result->diagnostics,
            $result->source,
            $result->retryAfter,
            $result->observations,
        );
    }

    /**
     * @param  list<Diagnostic>  $diagnostics
     */
    private function assemble(
        CheckDefinition $definition,
        ?CheckRecord $record,
        ReportState $state,
        bool $coverageComplete,
        array $diagnostics,
        bool $executed,
        ReportState $freshness,
        bool $applicable,
    ): CheckOutcome {
        $base = $record?->lastAttempt?->result->coverage
            ?? $record?->lastComplete?->result->coverage
            ?? $this->coverage($definition, $coverageComplete);
        $coverage = new Coverage($base->scope, $base->includeDev, $coverageComplete);
        $showFindings = $applicable && $state !== ReportState::NotChecked;
        $findings = [];

        if ($showFindings && $record !== null) {
            foreach ($record->unresolvedFindings() as $finding) {
                $findings[] = $finding->presented($freshness);
            }
        }

        $nextDue = null;

        if ($definition->interval->duration !== null && $record?->lastComplete !== null) {
            $nextDue = $record->lastComplete->observedAt->modify('+'.$definition->interval->duration->seconds.' seconds');
        }

        return new CheckOutcome(
            new ReportedCheck(
                $definition->id,
                $state,
                $coverageComplete,
                $record?->lastAttempt?->observedAt,
                $record?->lastComplete?->observedAt,
                $nextDue,
                $coverage,
                $diagnostics,
                $this->observations($record),
            ),
            $findings,
            $executed,
            $state === ReportState::Cached && ! $executed,
            $applicable,
        );
    }

    private function skipped(
        CheckDefinition $definition,
        DueReason $reason,
        string $message,
        ?CheckRecord $record,
        bool $applicable,
    ): CheckOutcome {
        return $this->assemble(
            $definition,
            $record,
            ReportState::Skipped,
            true,
            [new Diagnostic($reason->value, $message)],
            false,
            ReportState::Stale,
            $applicable,
        );
    }

    private function reason(DueReason $reason): ?Diagnostic
    {
        return match ($reason) {
            DueReason::Manual => new Diagnostic('manual', 'Manual checks run only when forced.'),
            DueReason::Offline => new Diagnostic('offline', 'This check was not run because the provider is not available offline.'),
            DueReason::Cooldown => new Diagnostic('cooldown', 'This check is inside its failure cooldown.'),
            DueReason::ClockReversal => new Diagnostic('clock_reversal', 'The cached time is ahead of the clock.'),
            default => null,
        };
    }

    /**
     * @return list<Observation>
     */
    private function observations(?CheckRecord $record): array
    {
        $attempt = $record?->lastAttempt;

        if ($attempt !== null && $attempt->result->observations !== []) {
            return $attempt->result->observations;
        }

        return $record?->lastComplete?->result->observations ?? [];
    }

    private function coverage(CheckDefinition $definition, bool $complete): Coverage
    {
        $scope = ($definition->options['scope'] ?? 'all') === 'direct' ? Scope::Direct : Scope::All;
        $includeDev = ! array_key_exists('include_dev', $definition->options) || $definition->options['include_dev'] === true;

        return new Coverage($scope, $includeDev, $complete);
    }

    private function blocks(ProjectConfiguration $configuration, Finding $finding): bool
    {
        $threshold = $configuration->policy->failOn;

        if ($threshold === null || $finding->severity === Severity::Unknown) {
            return false;
        }

        return $finding->severity->isAtLeast($threshold);
    }

    private function safeMessage(Throwable $throwable): string
    {
        $message = preg_replace('/\s+/', ' ', $throwable->getMessage()) ?? '';
        $message = trim($message);

        if ($message === '') {
            return 'The provider failed.';
        }

        if (strlen($message) > 200) {
            return substr($message, 0, 200);
        }

        return $message;
    }
}
