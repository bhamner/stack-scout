<?php

declare(strict_types=1);

namespace StackScout\Console;

use StackScout\Configuration\InitializeProject;
use StackScout\Configuration\InvalidConfiguration;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class InitCommand extends Command
{
    public function __construct(private readonly InitializeProject $initialize)
    {
        parent::__construct('init');
    }

    protected function configure(): void
    {
        $this->setDescription('Write stack-scout.yaml for the project.');
        $this->addOption('project', null, InputOption::VALUE_REQUIRED, 'Project directory');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $project = $input->getOption('project');
        $directory = is_string($project) && $project !== '' ? $project : getcwd();

        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        if ($directory === false) {
            $errorOutput->writeln('Project directory is not available.');

            return 3;
        }

        try {
            $initialization = $this->initialize->execute($directory);
        } catch (InvalidConfiguration $exception) {
            $errorOutput->writeln($exception->getMessage());

            return 3;
        }

        $output->writeln($initialization->message);

        return 0;
    }
}
