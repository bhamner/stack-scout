<?php

declare(strict_types=1);

namespace StackScout;

use InvalidArgumentException;
use StackScout\Composer\ComposerAuditProvider;
use StackScout\Composer\ComposerAuditTemplate;
use StackScout\Configuration\InitializeProject;
use StackScout\Console\CheckCommand;
use StackScout\Console\InitCommand;
use StackScout\Console\RegistryCommand;
use StackScout\Console\StatusCommand;
use StackScout\Contracts\Clock;
use StackScout\Engine\ProviderRegistry;
use StackScout\Engine\SystemClock;
use StackScout\Http\HttpTransport;
use StackScout\Http\SymfonyHttpTransport;
use StackScout\Lifecycle\ModelLifecycleProvider;
use StackScout\Lifecycle\ModelLifecycleTemplate;
use StackScout\Npm\NpmAuditProvider;
use StackScout\Npm\NpmAuditTemplate;
use StackScout\Registry\RegistryHome;
use StackScout\Registry\RegistryLibrary;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final class Application extends ConsoleApplication
{
    public const VERSION = '0.0.1-dev';

    public function __construct(
        private readonly ProviderRegistry $providers = new ProviderRegistry([new ComposerAuditProvider, new NpmAuditProvider, new ModelLifecycleProvider]),
        private readonly Clock $clock = new SystemClock,
        private readonly int $lockWaitSeconds = 5,
        private readonly ?string $registryHome = null,
        private readonly ?HttpTransport $registryHttp = null,
    ) {
        parent::__construct('Stack Scout', self::VERSION);

        if ($this->lockWaitSeconds < 0) {
            throw new InvalidArgumentException('Lock wait must not be negative.');
        }

        $registries = new RegistryLibrary(
            $this->registryHome ?? RegistryHome::defaultDirectory(),
            $this->registryHttp ?? new SymfonyHttpTransport,
        );

        $this->addCommand(new InitCommand(new InitializeProject($this->providers, [new ComposerAuditTemplate, new NpmAuditTemplate, new ModelLifecycleTemplate])));
        $this->addCommand(new CheckCommand($this->providers, $this->clock, $this->lockWaitSeconds));
        $this->addCommand(new StatusCommand($this->providers, $this->clock, $this->lockWaitSeconds));
        $this->addCommand(new RegistryCommand($registries, $this->clock));
    }

    public function run(?InputInterface $input = null, ?OutputInterface $output = null): int
    {
        $this->setCatchExceptions(false);

        try {
            return parent::run($input, $output);
        } catch (Throwable $throwable) {
            $message = trim($throwable->getMessage());

            if ($message === '') {
                $message = 'The command failed.';
            }

            if ($output instanceof ConsoleOutputInterface) {
                $output->getErrorOutput()->writeln($message, OutputInterface::VERBOSITY_QUIET | OutputInterface::OUTPUT_RAW);
            } elseif ($output instanceof OutputInterface) {
                $output->writeln($message, OutputInterface::VERBOSITY_QUIET | OutputInterface::OUTPUT_RAW);
            } else {
                fwrite(STDERR, $message."\n");
            }

            $code = $throwable->getCode();

            if (is_int($code) && $code >= 1 && $code <= 3) {
                return $code;
            }

            return 3;
        }
    }
}
