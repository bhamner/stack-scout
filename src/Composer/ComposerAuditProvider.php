<?php

declare(strict_types=1);

namespace StackScout\Composer;

use InvalidArgumentException;
use StackScout\Contracts\CheckProvider;
use StackScout\Engine\Applicability;
use StackScout\Engine\CheckContext;
use StackScout\Engine\CheckResult;
use StackScout\Engine\Completeness;
use StackScout\Engine\Coverage;
use StackScout\Engine\Diagnostic;
use StackScout\Findings\Source;
use StackScout\Process\ProcessResult;
use StackScout\Process\ProcessRunner;
use StackScout\Process\ProcOpenRunner;

final class ComposerAuditProvider implements CheckProvider
{
    public const ID = 'composer-audit';

    public const REVISION = 'composer-audit-3';

    /**
     * @param  array{COMPOSER_POLICY: ?string, COMPOSER_AUDIT_ABANDONED: ?string}|null  $environment
     */
    public function __construct(
        private readonly ProcessRunner $processes = new ProcOpenRunner,
        private readonly ?array $environment = null,
        private readonly ParseComposerAudit $parser = new ParseComposerAudit,
        private readonly BuildComposerFindings $findings = new BuildComposerFindings,
    ) {}

    public function id(): string
    {
        return self::ID;
    }

    public function revision(): string
    {
        return self::REVISION;
    }

    public function worksOffline(): bool
    {
        return false;
    }

    public function applicability(CheckContext $context): Applicability
    {
        if ($this->present($context->projectRoot, 'composer.json') || $this->present($context->projectRoot, 'composer.lock')) {
            return Applicability::applicable();
        }

        return Applicability::inapplicable('No composer.json or composer.lock file is present.');
    }

    public function inputs(CheckContext $context): array
    {
        return ['composer.json', 'composer.lock'];
    }

    public function factors(CheckContext $context): array
    {
        $environment = $this->environment();

        return [
            'composer_audit_abandoned' => $this->policyFactor($environment['COMPOSER_AUDIT_ABANDONED'], ['ignore', 'report', 'fail']),
            'composer_policy' => $this->policyFactor($environment['COMPOSER_POLICY'], ['0', 'false', 'off']),
        ];
    }

    public function validateOptions(array $options): void
    {
        ComposerAuditOptions::from($options);
    }

    public function run(CheckContext $context): CheckResult
    {
        $options = ComposerAuditOptions::from($context->definition->options);

        if ($context->offline) {
            return $this->unavailable($options, 'offline', 'Composer audit does not run offline.');
        }

        try {
            return $this->scan($context, $options);
        } catch (ComposerScanFailure $failure) {
            return $this->unavailable($options, $failure->diagnosticCode, $failure->getMessage());
        } catch (InvalidArgumentException) {
            return $this->unavailable($options, 'composer_output_invalid', 'Composer audit output did not match a supported result.');
        }
    }

    private function scan(CheckContext $context, ComposerAuditOptions $options): CheckResult
    {
        $manifest = $this->contents($context->projectRoot, 'composer.json', 'composer_manifest_invalid');
        $lock = $this->contents($context->projectRoot, 'composer.lock', 'composer_lock_invalid');

        if ($manifest === null) {
            return $this->unavailable($options, 'composer_manifest_missing', 'composer.json is required to audit locked versions.');
        }

        if ($lock === null) {
            return $this->unavailable($options, 'composer_lock_missing', 'composer.lock is required to audit locked versions.');
        }

        $policy = (new ReadComposerAuditPolicy)->read($manifest, $this->environment());

        if (! $policy->vulnerabilitiesEnabled && ! $policy->abandonedReported) {
            return $this->unavailable($options, 'audit_disabled', 'Composer vulnerability auditing is disabled or did not return advisories.');
        }

        $inventory = (new ReadComposerLock)->read($lock, $manifest);
        $timeout = $context->deadline->getTimestamp() - $context->now->getTimestamp();
        $result = $this->processes->run(
            $this->command($options->includeDev, $context->projectRoot),
            $context->projectRoot,
            max(1, $timeout),
            $this->processEnvironment($context->projectRoot),
        );

        if ($result->notFound) {
            return $this->unavailable($options, 'composer_missing', 'The composer executable was not found.');
        }

        if ($result->timedOut) {
            return $this->unavailable($options, 'composer_timeout', 'Composer audit timed out.');
        }

        if ($result->tooLarge) {
            return $this->unavailable($options, 'composer_output_too_large', 'Composer audit output was too large.');
        }

        $stdout = trim($result->stdout);

        if ($stdout === '' || ! str_starts_with($stdout, '{')) {
            return $this->unavailable($options, 'composer_failed', 'Composer audit did not return a JSON result.');
        }

        try {
            $document = $this->parser->parse($stdout);
        } catch (ComposerScanFailure $failure) {
            return $this->unavailableFromParse($options, $context, $result, $failure);
        }

        return $this->findings->build($context, $options, $inventory, $document, $policy);
    }

    /**
     * @return list<string>
     */
    private function command(bool $includeDev, string $root): array
    {
        $command = [
            'composer',
            '--no-interaction',
            '--no-plugins',
            '--no-scripts',
            '--no-ansi',
            '--working-dir='.$root,
            'audit',
            '--locked',
            '--format=json',
        ];

        if (! $includeDev) {
            $command[] = '--no-dev';
        }

        return $command;
    }

    /**
     * @return array{COMPOSER_POLICY: ?string, COMPOSER_AUDIT_ABANDONED: ?string}
     */
    private function environment(): array
    {
        if ($this->environment !== null) {
            return [
                'COMPOSER_POLICY' => $this->environment['COMPOSER_POLICY'] ?? null,
                'COMPOSER_AUDIT_ABANDONED' => $this->environment['COMPOSER_AUDIT_ABANDONED'] ?? null,
            ];
        }

        $policy = getenv('COMPOSER_POLICY');
        $abandoned = getenv('COMPOSER_AUDIT_ABANDONED');

        return [
            'COMPOSER_POLICY' => is_string($policy) && $policy !== '' ? $policy : null,
            'COMPOSER_AUDIT_ABANDONED' => is_string($abandoned) && $abandoned !== '' ? $abandoned : null,
        ];
    }

    /**
     * @param  list<string>  $allowed
     */
    private function policyFactor(?string $value, array $allowed): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return in_array($value, $allowed, true) ? $value : 'unrecognized';
    }

    /**
     * @return array<string, string>
     */
    private function processEnvironment(string $root): array
    {
        $environment = getenv();
        $policy = $this->environment();

        foreach (['COMPOSER_POLICY', 'COMPOSER_AUDIT_ABANDONED'] as $key) {
            if ($policy[$key] === null) {
                unset($environment[$key]);
            } else {
                $environment[$key] = $policy[$key];
            }
        }

        $environment['COMPOSER'] = $root.DIRECTORY_SEPARATOR.'composer.json';

        return $environment;
    }

    private function contents(string $root, string $name, string $code): ?string
    {
        $path = $root.DIRECTORY_SEPARATOR.$name;

        if (! file_exists($path) && ! is_link($path)) {
            return null;
        }

        if (is_link($path)) {
            $resolved = realpath($path);
            $prefix = $root.DIRECTORY_SEPARATOR;

            if ($resolved === false || ! str_starts_with($resolved, $prefix) || ! is_file($resolved)) {
                throw new ComposerScanFailure($code, $name.' is not inside the project.');
            }

            $path = $resolved;
        }

        if (! is_file($path)) {
            throw new ComposerScanFailure($code, $name.' is not a file.');
        }

        $size = filesize($path);

        if ($size === false || $size > 8388608) {
            throw new ComposerScanFailure($code, $name.' could not be read.');
        }

        $contents = file_get_contents($path);

        if (! is_string($contents)) {
            throw new ComposerScanFailure($code, $name.' could not be read.');
        }

        return $contents;
    }

    private function present(string $root, string $name): bool
    {
        $path = $root.DIRECTORY_SEPARATOR.$name;

        if (! is_file($path) && ! is_link($path)) {
            return false;
        }

        $resolved = realpath($path);
        $prefix = $root.DIRECTORY_SEPARATOR;

        return $resolved !== false && str_starts_with($resolved, $prefix) && is_file($resolved);
    }

    private function unavailable(ComposerAuditOptions $options, string $code, string $message, ?string $verboseDetail = null): CheckResult
    {
        return new CheckResult(
            Completeness::Unavailable,
            [],
            new Coverage($options->scope, $options->includeDev, false),
            [new Diagnostic($code, $message, $verboseDetail)],
            new Source(self::ID),
        );
    }

    private function unavailableFromParse(
        ComposerAuditOptions $options,
        CheckContext $context,
        ProcessResult $result,
        ComposerScanFailure $failure,
    ): CheckResult {
        $verboseDetail = $context->verbose
            ? $this->verboseParseDetail($context->projectRoot, $result, $failure)
            : null;

        return $this->unavailable($options, $failure->diagnosticCode, $failure->getMessage(), $verboseDetail);
    }

    private function verboseParseDetail(string $root, ProcessResult $result, ComposerScanFailure $failure): string
    {
        $version = $this->composerVersion($root);
        $parts = [
            'composer_version='.($version ?? 'unknown'),
            'process_exit_code='.$result->exitCode,
            'validation='.($failure->detail ?? 'unspecified'),
        ];

        return implode(' ', $parts);
    }

    private function composerVersion(string $root): ?string
    {
        $probe = $this->processes->run(
            ['composer', '--version', '--no-ansi', '--working-dir='.$root],
            $root,
            10,
            $this->processEnvironment($root),
        );

        if ($probe->notFound) {
            return null;
        }

        $lines = explode("\n", trim($probe->stdout));
        $line = trim($lines[0]);

        if ($line === '' || ! str_starts_with($line, 'Composer version ')) {
            return null;
        }

        return $line;
    }
}
