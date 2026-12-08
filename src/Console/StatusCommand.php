<?php

declare(strict_types=1);

namespace StackScout\Console;

use StackScout\Configuration\InvalidConfiguration;
use StackScout\Console\Presentation\TextPresentationOptions;
use StackScout\Contracts\Clock;
use StackScout\Engine\ProviderRegistry;
use StackScout\Engine\RunConfiguredChecks;
use StackScout\Engine\RunRequest;
use StackScout\Storage\StorageFailure;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Terminal;

final class StatusCommand extends Command
{
    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly Clock $clock,
        private readonly int $lockWaitSeconds,
    ) {
        parent::__construct('status');
    }

    protected function configure(): void
    {
        $this->setDescription('Read the cached project result.');
        $this->addOption('project', null, InputOption::VALUE_REQUIRED, 'Project directory');
        $this->addOption('only', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Configured check id');
        $this->addOption('ci', null, InputOption::VALUE_NONE, 'Use the CI incomplete-coverage policy');
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'text or json');
        $this->addOption('transitive', null, InputOption::VALUE_NONE, 'List transitive vulnerable packages under their introducing direct dependencies');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $options = ProjectOptions::read($input);

            if ($output->isQuiet() && $options->format === 'json') {
                return CommandError::write($output, 'JSON output cannot be combined with quiet.');
            }

            $report = (new RunConfiguredChecks($this->providers, $this->clock, $this->lockWaitSeconds))->execute(
                $options->project,
                new RunRequest(false, false, false, $options->ci, false, $options->only, $output->isVerbose()),
            );
        } catch (InvalidConfiguration|StorageFailure $exception) {
            return CommandError::write($output, $exception->getMessage());
        }

        $transitive = $input->getOption('transitive');

        if (! is_bool($transitive)) {
            return CommandError::write($output, 'Status options are invalid.');
        }

        $verbose = $output->isVerbose();
        $rendered = $options->format === 'json'
            ? (new RenderJsonReport)->render($report, $verbose)
            : (new RenderTextReport($output->isDecorated(), (new Terminal)->getWidth()))->render(
                $report,
                $output->isQuiet(),
                $verbose,
                new TextPresentationOptions($transitive),
            );
        $flags = $options->format === 'json'
            ? OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET
            : OutputInterface::VERBOSITY_QUIET;
        $output->write($rendered, false, $flags);

        return $report->policy->exitCode;
    }
}
