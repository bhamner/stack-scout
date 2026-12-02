<?php

declare(strict_types=1);

namespace StackScout\Console;

use StackScout\Configuration\InvalidConfiguration;
use Symfony\Component\Console\Input\InputInterface;

final readonly class ProjectOptions
{
    /**
     * @param  list<string>  $only
     */
    public function __construct(
        public string $project,
        public bool $ci,
        public string $format,
        public array $only,
    ) {}

    public static function read(InputInterface $input): self
    {
        $project = $input->getOption('project');

        if (! is_string($project) || $project === '') {
            $project = getcwd();

            if ($project === false) {
                throw new InvalidConfiguration('Project directory is not available.');
            }
        }

        $format = $input->getOption('format');
        $format = is_string($format) && $format !== '' ? $format : 'text';

        if ($format !== 'text' && $format !== 'json') {
            throw new InvalidConfiguration('Format must be text or json.');
        }

        $only = $input->getOption('only');

        if (! is_array($only)) {
            throw new InvalidConfiguration('Check selection is invalid.');
        }

        $selected = [];

        foreach ($only as $id) {
            if (! is_string($id) || $id === '') {
                throw new InvalidConfiguration('Check id must not be empty.');
            }

            $selected[$id] = $id;
        }

        $ci = $input->getOption('ci');

        if (! is_bool($ci)) {
            throw new InvalidConfiguration('CI mode is invalid.');
        }

        return new self($project, $ci, $format, array_values($selected));
    }
}
