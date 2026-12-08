<?php

declare(strict_types=1);

namespace StackScout\Npm;

use InvalidArgumentException;
use StackScout\Contracts\CheckProvider;
use StackScout\Engine\Applicability;
use StackScout\Engine\CheckContext;
use StackScout\Engine\CheckResult;
use StackScout\Engine\Completeness;
use StackScout\Engine\Coverage;
use StackScout\Engine\Diagnostic;
use StackScout\Findings\Source;
use StackScout\Process\ProcessRunner;
use StackScout\Process\ProcOpenRunner;

final class NpmAuditProvider implements CheckProvider
{
    public const ID = 'npm-audit';

    public const REVISION = 'npm-audit-2';

    /**
     * @param  array<string, string>|null  $environment
     */
    public function __construct(
        private readonly ProcessRunner $processes = new ProcOpenRunner,
        private readonly ParseNpmAudit $parser = new ParseNpmAudit,
        private readonly BuildNpmFindings $findings = new BuildNpmFindings,
        private readonly ?array $environment = null,
        private readonly NpmAuditEnvironment $invocation = new NpmAuditEnvironment,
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
        foreach (['package.json', 'package-lock.json', 'npm-shrinkwrap.json'] as $name) {
            if ($this->present($context->projectRoot, $name)) {
                return Applicability::applicable();
            }
        }

        return Applicability::inapplicable('No package.json, package-lock.json, or npm-shrinkwrap.json file is present.');
    }

    public function inputs(CheckContext $context): array
    {
        return ['package.json', 'package-lock.json', 'npm-shrinkwrap.json'];
    }

    public function factors(CheckContext $context): array
    {
        return $this->invocation->factors($context->projectRoot, $this->environment());
    }

    public function validateOptions(array $options): void
    {
        NpmAuditOptions::from($options);
    }

    public function run(CheckContext $context): CheckResult
    {
        $options = NpmAuditOptions::from($context->definition->options);

        if ($context->offline) {
            return $this->unavailable($options, 'offline', 'npm audit does not run offline.');
        }

        try {
            return $this->scan($context, $options);
        } catch (NpmScanFailure $failure) {
            return $this->unavailable($options, $failure->diagnosticCode, $failure->getMessage());
        } catch (InvalidArgumentException) {
            return $this->unavailable($options, 'npm_output_invalid', 'npm audit output did not match a supported result.');
        }
    }

    private function scan(CheckContext $context, NpmAuditOptions $options): CheckResult
    {
        $manifest = $this->contents($context->projectRoot, 'package.json', 'npm_manifest_invalid');
        $lockName = $this->lockName($context->projectRoot);

        if ($manifest === null) {
            return $this->unavailable($options, 'npm_manifest_missing', 'package.json is required to audit locked versions.');
        }

        if ($lockName === null) {
            return $this->unavailable($options, 'npm_lock_missing', 'A package-lock.json or npm-shrinkwrap.json file is required to audit locked versions.');
        }

        $lock = $this->contents($context->projectRoot, $lockName, 'npm_lock_invalid');

        if ($lock === null) {
            return $this->unavailable($options, 'npm_lock_missing', 'A package-lock.json or npm-shrinkwrap.json file is required to audit locked versions.');
        }

        $inventory = (new ReadNpmLock)->read($lock, $manifest);
        $environment = $this->environment();

        try {
            $workspaceLimited = $this->invocation->workspaceLimited($context->projectRoot, $environment);
        } catch (InvalidArgumentException $exception) {
            return $this->unavailable($options, 'npm_config_invalid', $exception->getMessage());
        }

        $timeout = $context->deadline->getTimestamp() - $context->now->getTimestamp();
        $result = $this->processes->run(
            $this->invocation->command($options->includeDev),
            $context->projectRoot,
            max(1, $timeout),
            $this->invocation->processEnvironment($environment),
        );

        if ($result->notFound) {
            return $this->unavailable($options, 'npm_missing', 'The npm executable was not found.');
        }

        if ($result->timedOut) {
            return $this->unavailable($options, 'npm_timeout', 'npm audit timed out.');
        }

        if ($result->tooLarge) {
            return $this->unavailable($options, 'npm_output_too_large', 'npm audit output was too large.');
        }

        $stdout = trim($result->stdout);

        if ($stdout === '' || ! str_starts_with($stdout, '{')) {
            return $this->unavailable($options, 'npm_failed', 'npm audit did not return a JSON result.');
        }

        $built = $this->findings->build($context, $options, $inventory, $this->parser->parse($stdout));

        if (! $workspaceLimited) {
            return $built;
        }

        return new CheckResult(
            Completeness::Partial,
            $built->findings,
            new Coverage($options->scope, $options->includeDev, false),
            [...$built->diagnostics, new Diagnostic('npm_workspace_filter', 'npm workspace configuration limits this audit, so coverage is incomplete.')],
            $built->source,
        );
    }

    /**
     * @return array<string, string>
     */
    private function environment(): array
    {
        if ($this->environment !== null) {
            return $this->environment;
        }

        return getenv();
    }

    private function lockName(string $root): ?string
    {
        if ($this->exists($root, 'npm-shrinkwrap.json')) {
            return 'npm-shrinkwrap.json';
        }

        if ($this->exists($root, 'package-lock.json')) {
            return 'package-lock.json';
        }

        return null;
    }

    private function exists(string $root, string $name): bool
    {
        $path = $root.DIRECTORY_SEPARATOR.$name;

        return file_exists($path) || is_link($path);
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
                throw new NpmScanFailure($code, $name.' is not inside the project.');
            }

            $path = $resolved;
        }

        if (! is_file($path)) {
            throw new NpmScanFailure($code, $name.' is not a file.');
        }

        $size = filesize($path);

        if ($size === false || $size > 8388608) {
            throw new NpmScanFailure($code, $name.' could not be read.');
        }

        $contents = file_get_contents($path);

        if (! is_string($contents)) {
            throw new NpmScanFailure($code, $name.' could not be read.');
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

    private function unavailable(NpmAuditOptions $options, string $code, string $message): CheckResult
    {
        return new CheckResult(
            Completeness::Unavailable,
            [],
            new Coverage($options->scope, $options->includeDev, false),
            [new Diagnostic($code, $message)],
            new Source(self::ID),
        );
    }
}
