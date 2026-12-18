<?php

declare(strict_types=1);

namespace StackScout\Console;

use DateTimeImmutable;
use InvalidArgumentException;
use StackScout\Configuration\InvalidConfiguration;
use StackScout\Configuration\ParseProjectConfiguration;
use StackScout\Contracts\Clock;
use StackScout\Lifecycle\ModelLifecycleOptions;
use StackScout\Registry\IntegrationRegistry;
use StackScout\Registry\RegistryLibrary;
use StackScout\Registry\RegistryRejected;
use StackScout\Registry\RegistrySnapshot;
use StackScout\Registry\RegistryUpdate;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class RegistryCommand extends Command
{
    public function __construct(
        private readonly RegistryLibrary $registries,
        private readonly Clock $clock,
    ) {
        parent::__construct('registry');
    }

    protected function configure(): void
    {
        $this->setDescription('Show or update the AI integration registry.');
        $this->addArgument('action', InputArgument::REQUIRED, 'list, status, update, or reset');
        $this->addOption('project', null, InputOption::VALUE_REQUIRED, 'Project directory whose package overrides are included');
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'text or json');
        $this->addOption('offline', null, InputOption::VALUE_NONE, 'Do not contact the registry distribution');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = $input->getArgument('action');
        $format = $input->getOption('format');
        $format = is_string($format) && $format !== '' ? $format : 'text';
        $offline = $input->getOption('offline');
        $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        if (! is_string($action) || ! in_array($action, ['list', 'status', 'update', 'reset'], true)) {
            $error->writeln('Registry action must be list, status, update, or reset.');

            return 3;
        }

        if ($format !== 'text' && $format !== 'json') {
            $error->writeln('Format must be text or json.');

            return 3;
        }

        if (! is_bool($offline)) {
            $error->writeln('Registry options are invalid.');

            return 3;
        }

        try {
            $update = match ($action) {
                'update' => $this->registries->refresh($this->clock->now(), $offline, true),
                'reset' => new RegistryUpdate($this->registries->reset(), 'reset', 'Removed the downloaded AI integration registry.'),
                default => new RegistryUpdate($this->registries->current(), 'current', 'AI integration registry is ready.'),
            };
            $registry = $this->withProject($input->getOption('project'), $update->snapshot->registry);
        } catch (InvalidConfiguration|InvalidArgumentException|RegistryRejected $exception) {
            $error->writeln($exception->getMessage());

            return 3;
        }

        $failed = $update->status === 'rejected' || $update->status === 'unavailable';
        $payload = $this->payload($update, $registry, $action === 'list');

        if ($format === 'json') {
            $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $output->writeln($encoded, OutputInterface::VERBOSITY_QUIET | OutputInterface::OUTPUT_RAW);

            return $failed ? 3 : 0;
        }

        if ($failed) {
            $error->writeln($update->message);
        }

        foreach ($this->lines($payload, $action === 'list', $failed ? null : $update->message) as $line) {
            $output->writeln($line);
        }

        return $failed ? 3 : 0;
    }

    private function withProject(mixed $project, IntegrationRegistry $registry): IntegrationRegistry
    {
        if (! is_string($project) || $project === '') {
            return $registry;
        }

        $configuration = (new ParseProjectConfiguration)->parseFile($project);

        foreach ($configuration->checks as $check) {
            if ($check->provider !== 'model-lifecycle' || ! $check->enabled) {
                continue;
            }

            return ModelLifecycleOptions::from($check->options)->apply($registry);
        }

        return $registry;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(RegistryUpdate $update, IntegrationRegistry $registry, bool $detailed): array
    {
        $payload = [
            'source' => $update->snapshot->source,
            'version' => $registry->version,
            'retrieved_at' => $this->retrieved($update->snapshot),
            'status' => $update->status,
            'message' => $update->message,
        ];

        if (! $detailed) {
            return $payload;
        }

        $providers = [];

        foreach ($registry->providers as $provider) {
            $providers[] = [
                'id' => $provider->id,
                'name' => $provider->name,
                'model_variables' => $provider->modelVariables,
                'model_example' => $provider->modelExample,
            ];
        }

        $packages = [];

        foreach ($registry->packages as $package) {
            $packages[] = [
                'ecosystem' => $package->ecosystem,
                'name' => $package->name,
                'kind' => $package->kind->value,
                'origin' => $package->origin->value,
                'providers' => $package->providers,
                'legacy' => $package->legacy,
            ];
        }

        $payload['providers'] = $providers;
        $payload['packages'] = $packages;

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function lines(array $payload, bool $detailed, ?string $message): array
    {
        $retrieved = $payload['retrieved_at'];
        $lines = [];

        if (is_string($message) && $message !== '') {
            $lines[] = $message;
        }

        $lines[] = 'Source: '.(is_string($payload['source']) ? $payload['source'] : 'bundled');
        $lines[] = 'Version: '.(is_string($payload['version']) ? $payload['version'] : '');
        $lines[] = 'Refreshed: '.(is_string($retrieved) ? $retrieved : 'never');
        $lines[] = 'Status: '.(is_string($payload['status']) ? $payload['status'] : '');

        if (! $detailed) {
            return $lines;
        }

        $lines[] = '';
        $lines[] = 'Providers';
        $providers = $payload['providers'] ?? null;

        if (is_array($providers)) {
            foreach ($providers as $provider) {
                if (! is_array($provider)) {
                    continue;
                }

                $name = is_string($provider['name'] ?? null) ? $provider['name'] : '';
                $id = is_string($provider['id'] ?? null) ? $provider['id'] : '';
                $lines[] = '  '.$name.' ('.$id.')  '.$this->names($provider['model_variables'] ?? null);
            }
        }

        $lines[] = '';
        $lines[] = 'Packages';
        $packages = $payload['packages'] ?? null;

        if (is_array($packages)) {
            foreach ($packages as $package) {
                if (! is_array($package)) {
                    continue;
                }

                $ecosystem = is_string($package['ecosystem'] ?? null) ? $package['ecosystem'] : '';
                $name = is_string($package['name'] ?? null) ? $package['name'] : '';
                $origin = is_string($package['origin'] ?? null) ? $package['origin'] : '';
                $legacy = ($package['legacy'] ?? false) === true ? ' legacy' : '';
                $lines[] = '  '.$ecosystem.'  '.$name.'  '.$origin.'  '.$this->names($package['providers'] ?? null).$legacy;
            }
        }

        return $lines;
    }

    private function names(mixed $value): string
    {
        if (! is_array($value)) {
            return '';
        }

        $names = [];

        foreach ($value as $item) {
            if (is_string($item)) {
                $names[] = $item;
            }
        }

        return implode(', ', $names);
    }

    private function retrieved(RegistrySnapshot $snapshot): ?string
    {
        return $snapshot->retrievedAt instanceof DateTimeImmutable
            ? $snapshot->retrievedAt->format(DateTimeImmutable::ATOM)
            : null;
    }
}
