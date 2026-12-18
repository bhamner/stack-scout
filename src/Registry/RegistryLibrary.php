<?php

declare(strict_types=1);

namespace StackScout\Registry;

use DateTimeImmutable;
use JsonException;
use StackScout\Findings\UtcInstant;
use StackScout\Http\HttpExchange;
use StackScout\Http\HttpRequest;
use StackScout\Http\HttpTransport;
use StackScout\Http\SymfonyHttpTransport;
use Throwable;

final class RegistryLibrary
{
    public const URL = 'https://raw.githubusercontent.com/bhamner/stack-scout/main/resources/registries/ai-integrations.json';

    public const REFRESH_SECONDS = 604800;

    private const MAX_HEADER = 256;

    private readonly ParseIntegrationRegistry $parser;

    private ?IntegrationRegistry $bundled = null;

    public function __construct(
        private readonly string $directory,
        private readonly HttpTransport $http = new SymfonyHttpTransport,
        private readonly ?string $bundledPath = null,
    ) {
        $this->parser = new ParseIntegrationRegistry;
    }

    public static function shared(): self
    {
        return new self(RegistryHome::defaultDirectory());
    }

    public function current(): RegistrySnapshot
    {
        if (! is_dir($this->directory)) {
            return new RegistrySnapshot($this->bundled(), 'bundled', null, null);
        }

        return $this->locked(function (): RegistrySnapshot {
            $downloaded = $this->readDownloaded();

            if ($downloaded instanceof RegistrySnapshot) {
                return $downloaded;
            }

            return new RegistrySnapshot($this->bundled(), 'bundled', null, null);
        });
    }

    public function refresh(DateTimeImmutable $now, bool $offline, bool $force, int $intervalSeconds = self::REFRESH_SECONDS): RegistryUpdate
    {
        $now = UtcInstant::normalize($now);

        if ($offline || (! $force && ! is_file($this->directory.DIRECTORY_SEPARATOR.'ai-integrations.json'))) {
            $snapshot = $this->current();

            return new RegistryUpdate(
                $snapshot,
                $offline ? 'offline' : 'current',
                $offline ? 'Registry update did not run offline.' : 'Bundled AI integration registry is in use.',
            );
        }

        return $this->locked(function () use ($now, $force, $intervalSeconds): RegistryUpdate {
            $downloaded = $this->readDownloaded();
            $current = $downloaded ?? new RegistrySnapshot($this->bundled(), 'bundled', null, null);

            if (! $force && $downloaded instanceof RegistrySnapshot && $this->fresh($downloaded, $now, $intervalSeconds)) {
                return new RegistryUpdate($downloaded, 'current', 'AI integration registry is current.');
            }

            $headers = ['Accept' => 'application/json'];

            if ($downloaded?->etag !== null) {
                $headers['If-None-Match'] = $downloaded->etag;
            }

            try {
                $exchange = $this->http->send(new HttpRequest('GET', self::URL, $headers, 15));
            } catch (Throwable) {
                return new RegistryUpdate($current, 'unavailable', 'Registry download failed. The last valid registry remains in use.');
            }

            if ($exchange->status === 304 && $downloaded instanceof RegistrySnapshot) {
                try {
                    $this->writeMeta($downloaded->registry, $now, $downloaded->etag, $this->header($exchange, 'last-modified'));
                } catch (JsonException|RegistryRejected) {
                    return new RegistryUpdate($downloaded, 'unavailable', 'Registry download failed. The last valid registry remains in use.');
                }

                return new RegistryUpdate(
                    new RegistrySnapshot($downloaded->registry, 'downloaded', $now, $downloaded->etag),
                    'not_modified',
                    'AI integration registry is unchanged.',
                );
            }

            if ($exchange->failed || $exchange->timedOut || $exchange->tooLarge || $exchange->status !== 200) {
                return new RegistryUpdate($current, 'unavailable', 'Registry download failed. The last valid registry remains in use.');
            }

            try {
                $registry = $this->parser->parse($exchange->body);
            } catch (RegistryRejected) {
                return new RegistryUpdate($current, 'rejected', 'Registry download was rejected. The last valid registry remains in use.');
            }

            $etag = $this->header($exchange, 'etag');

            try {
                $this->install($registry, $now, $etag, $this->header($exchange, 'last-modified'));
            } catch (JsonException|RegistryRejected) {
                return new RegistryUpdate($current, 'unavailable', 'Registry download failed. The last valid registry remains in use.');
            }

            return new RegistryUpdate(
                new RegistrySnapshot($registry, 'downloaded', $now, $etag),
                'downloaded',
                'Updated AI integration registry to '.$registry->version.'.',
            );
        });
    }

    public function reset(): RegistrySnapshot
    {
        return $this->locked(function (): RegistrySnapshot {
            foreach ([$this->bodyPath(), $this->metaPath()] as $path) {
                if (is_link($path)) {
                    throw new RegistryRejected('Registry cache must not be a symlink.');
                }

                if (is_file($path)) {
                    unlink($path);
                }
            }

            return new RegistrySnapshot($this->bundled(), 'bundled', null, null);
        });
    }

    public function bundled(): IntegrationRegistry
    {
        if ($this->bundled instanceof IntegrationRegistry) {
            return $this->bundled;
        }

        $path = $this->bundledPath ?? dirname(__DIR__, 2).'/resources/registries/ai-integrations.json';
        $contents = file_get_contents($path);

        if (! is_string($contents)) {
            throw new RegistryRejected('Bundled registry could not be read.');
        }

        $this->bundled = $this->parser->parse($contents);

        return $this->bundled;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function locked(callable $callback): mixed
    {
        $directory = $this->directory();
        $path = $directory.'/ai-integrations.lock';

        if (is_link($path)) {
            throw new RegistryRejected('Registry lock must not be a symlink.');
        }

        $handle = fopen($path, 'c');

        if ($handle === false) {
            throw new RegistryRejected('Registry lock could not be opened.');
        }

        try {
            if (! flock($handle, LOCK_EX)) {
                throw new RegistryRejected('Registry lock could not be acquired.');
            }

            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function readDownloaded(): ?RegistrySnapshot
    {
        $path = $this->bodyPath();

        if (is_link($path) || ! is_file($path)) {
            return null;
        }

        $size = filesize($path);

        if ($size === false || $size < 1 || $size > ParseIntegrationRegistry::MAX_BYTES) {
            return null;
        }

        $contents = file_get_contents($path);

        if (! is_string($contents)) {
            return null;
        }

        try {
            $registry = $this->parser->parse($contents);
        } catch (RegistryRejected) {
            return null;
        }

        $meta = $this->readMeta();

        return new RegistrySnapshot($registry, 'downloaded', $meta['retrieved_at'], $meta['etag']);
    }

    /**
     * @return array{retrieved_at: ?DateTimeImmutable, etag: ?string}
     */
    private function readMeta(): array
    {
        $path = $this->metaPath();
        $empty = ['retrieved_at' => null, 'etag' => null];

        if (is_link($path) || ! is_file($path)) {
            return $empty;
        }

        $contents = file_get_contents($path);

        if (! is_string($contents)) {
            return $empty;
        }

        try {
            $decoded = json_decode($contents, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $empty;
        }

        if (! is_array($decoded)) {
            return $empty;
        }

        $retrieved = null;
        $raw = $decoded['retrieved_at'] ?? null;

        if (is_string($raw)) {
            $parsed = DateTimeImmutable::createFromFormat(DateTimeImmutable::ATOM, $raw);
            $retrieved = $parsed instanceof DateTimeImmutable ? UtcInstant::normalize($parsed) : null;
        }

        $etag = $decoded['etag'] ?? null;

        return [
            'retrieved_at' => $retrieved,
            'etag' => is_string($etag) && $etag !== '' ? $etag : null,
        ];
    }

    private function install(IntegrationRegistry $registry, DateTimeImmutable $now, ?string $etag, ?string $modified): void
    {
        $encoded = json_encode($this->document($registry), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $this->atomic($this->bodyPath(), $encoded."\n");
        $this->writeMeta($registry, $now, $etag, $modified);
    }

    private function writeMeta(IntegrationRegistry $registry, DateTimeImmutable $now, ?string $etag, ?string $modified): void
    {
        $meta = [
            'etag' => $etag,
            'last_modified' => $modified,
            'retrieved_at' => $now->format(DateTimeImmutable::ATOM),
            'source' => 'downloaded',
            'version' => $registry->version,
        ];
        $encoded = json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->atomic($this->metaPath(), $encoded."\n");
    }

    /**
     * @return array<string, mixed>
     */
    private function document(IntegrationRegistry $registry): array
    {
        $providers = [];

        foreach ($registry->providers as $provider) {
            $providers[] = [
                'id' => $provider->id,
                'model_example' => $provider->modelExample,
                'model_variables' => $provider->modelVariables,
                'name' => $provider->name,
            ];
        }

        $packages = [];

        foreach ($registry->packages as $package) {
            $entry = [
                'ecosystem' => $package->ecosystem,
                'kind' => $package->kind->value,
                'name' => $package->name,
                'origin' => $package->origin->value,
                'providers' => $package->providers,
            ];

            if ($package->additionalProvidersUnmonitored) {
                $entry['additional_providers'] = true;
            }

            if ($package->legacy) {
                $entry['legacy'] = true;
            }

            $packages[] = $entry;
        }

        return [
            'packages' => $packages,
            'providers' => $providers,
            'schema_version' => $registry->schemaVersion,
            'version' => $registry->version,
        ];
    }

    private function atomic(string $path, string $contents): void
    {
        if (is_link($path)) {
            throw new RegistryRejected('Registry cache must not be a symlink.');
        }

        $temporary = $path.'.'.bin2hex(random_bytes(8)).'.tmp';
        $handle = fopen($temporary, 'x');

        if ($handle === false) {
            throw new RegistryRejected('Registry cache could not be written.');
        }

        $written = fwrite($handle, $contents);
        fflush($handle);
        fclose($handle);

        if ($written !== strlen($contents)) {
            unlink($temporary);

            throw new RegistryRejected('Registry cache could not be written.');
        }

        chmod($temporary, 0600);

        if (! rename($temporary, $path)) {
            unlink($temporary);

            throw new RegistryRejected('Registry cache could not be written.');
        }
    }

    private function fresh(RegistrySnapshot $snapshot, DateTimeImmutable $now, int $intervalSeconds): bool
    {
        if (! $snapshot->retrievedAt instanceof DateTimeImmutable) {
            return false;
        }

        return $snapshot->retrievedAt->getTimestamp() + max(1, $intervalSeconds) > $now->getTimestamp();
    }

    private function header(HttpExchange $exchange, string $name): ?string
    {
        $value = $exchange->headers[$name] ?? null;

        if (! is_string($value) || $value === '' || strlen($value) > self::MAX_HEADER || preg_match('/^[\x20-\x7e]+$/', $value) !== 1) {
            return null;
        }

        return $value;
    }

    private function directory(): string
    {
        if (is_link($this->directory)) {
            throw new RegistryRejected('Registry directory must not be a symlink.');
        }

        if (is_dir($this->directory)) {
            return $this->directory;
        }

        if (! mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
            throw new RegistryRejected('Registry directory could not be created.');
        }

        chmod($this->directory, 0700);

        return $this->directory;
    }

    private function bodyPath(): string
    {
        return $this->directory().'/ai-integrations.json';
    }

    private function metaPath(): string
    {
        return $this->directory().'/ai-integrations.meta.json';
    }
}
