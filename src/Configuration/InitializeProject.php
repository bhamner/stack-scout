<?php

declare(strict_types=1);

namespace StackScout\Configuration;

use StackScout\Contracts\ProjectCheckTemplate;
use StackScout\Engine\ProviderRegistry;
use StackScout\Findings\Severity;

final class InitializeProject
{
    /**
     * @param  list<ProjectCheckTemplate>  $templates
     */
    public function __construct(
        private readonly ProviderRegistry $registry,
        private readonly array $templates = [],
    ) {}

    public function execute(string $projectRoot): ProjectInitialization
    {
        $root = realpath($projectRoot);

        if ($root === false || ! is_dir($root)) {
            throw new InvalidConfiguration('Project root must be an existing directory.');
        }

        $configPath = $root.DIRECTORY_SEPARATOR.'stack-scout.yaml';

        if (file_exists($configPath) || is_link($configPath)) {
            throw new InvalidConfiguration('stack-scout.yaml already exists.');
        }

        $manifests = (new DetectProjectManifests)->detect($root);
        $checks = [];

        foreach ($this->templates as $template) {
            if (! $this->registry->has($template->providerId())) {
                continue;
            }

            $detected = array_intersect($template->manifestNames(), $manifests);

            if ($detected === []) {
                continue;
            }

            $definition = $template->definition();

            if ($definition->provider !== $template->providerId() || $definition->id !== $template->checkId()) {
                throw new InvalidConfiguration('Project check template does not match its definition.');
            }

            $checks[$definition->id] = $definition;
        }

        $configuration = new ProjectConfiguration(1, new Policy(
            Severity::Critical,
            Severity::Critical,
            IncompleteHandling::Warn,
            IncompleteHandling::Fail,
        ), $checks);
        $yaml = (new RenderProjectConfiguration)->render($configuration);
        (new ParseProjectConfiguration)->parse($yaml);
        $this->registry->assertConfigured($configuration);

        $handle = fopen($configPath, 'x');

        if ($handle === false) {
            throw new InvalidConfiguration('stack-scout.yaml already exists.');
        }

        $written = fwrite($handle, $yaml);
        fclose($handle);

        if ($written !== strlen($yaml)) {
            throw new InvalidConfiguration('stack-scout.yaml could not be written.');
        }

        $enabled = array_keys($checks);
        $detected = $manifests === []
            ? 'No Composer or npm manifest was found.'
            : 'Detected '.implode(', ', $manifests).'.';
        $enabledText = $enabled === []
            ? 'No implemented provider was enabled.'
            : 'Enabled '.implode(', ', $enabled).'.';

        return new ProjectInitialization(
            $root,
            $manifests,
            $enabled,
            $detected.' '.$enabledText.' Wrote stack-scout.yaml. Add .stack-scout/ to .gitignore.',
        );
    }
}
