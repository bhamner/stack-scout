<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use StackScout\Findings\Observation;
use StackScout\Findings\Source;
use StackScout\Findings\UtcInstant;
use StackScout\Storage\StorageFailure;

final class LifecycleMetadataStore
{
    public const MAX_BYTES = 1048576;

    public function __construct(private readonly string $projectRoot) {}

    public function load(string $provider, string $credentialHash): ?LifecycleCatalog
    {
        $path = $this->path($provider, false);

        if ($path === null || is_link($path) || ! is_file($path)) {
            return null;
        }

        $size = filesize($path);

        if ($size === false || $size < 1 || $size > self::MAX_BYTES) {
            return null;
        }

        $contents = file_get_contents($path);

        if (! is_string($contents)) {
            return null;
        }

        try {
            $decoded = json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($decoded) || ($decoded['schema_version'] ?? null) !== 1 || ($decoded['provider'] ?? null) !== $provider) {
            return null;
        }

        $hash = $decoded['credential_hash'] ?? null;
        $retrieved = $decoded['retrieved_at'] ?? null;
        $rows = $decoded['observations'] ?? null;

        if (! is_string($hash) || ! hash_equals($credentialHash, $hash) || ! is_string($retrieved) || ! is_array($rows) || ! array_is_list($rows)) {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat(DateTimeImmutable::ATOM, $retrieved);

        if (! $parsed instanceof DateTimeImmutable) {
            return null;
        }

        $observations = [];

        foreach ($rows as $row) {
            $observation = $this->observation($row);

            if (! $observation instanceof Observation) {
                return null;
            }

            $observations[] = $observation;
        }

        return new LifecycleCatalog(UtcInstant::normalize($parsed), $hash, $observations);
    }

    /**
     * @param  list<Observation>  $observations
     */
    public function save(string $provider, string $credentialHash, DateTimeImmutable $retrievedAt, array $observations): void
    {
        $path = $this->path($provider, true);

        if ($path === null) {
            throw new StorageFailure('Lifecycle metadata path is invalid.');
        }

        $rows = [];

        foreach ($observations as $observation) {
            $rows[] = [
                'date_precision' => $observation->datePrecision,
                'kind' => $observation->kind,
                'listed' => $observation->listed,
                'model_id' => $observation->modelId,
                'owner' => $observation->owner,
                'platform' => $observation->platform,
                'provider' => $observation->provider,
                'retirement_date' => $observation->retirementDate,
                'source' => [
                    'name' => $observation->source->name,
                    'url' => $observation->source->url,
                ],
                'status' => $observation->status,
                ...($observation->replacement === null ? [] : ['replacement' => $observation->replacement]),
            ];
        }

        $source = $observations[0]->source ?? new Source('provider-api');

        try {
            $encoded = json_encode([
                'credential_hash' => $credentialHash,
                'observations' => $rows,
                'provider' => $provider,
                'retrieved_at' => UtcInstant::normalize($retrievedAt)->format(DateTimeImmutable::ATOM),
                'schema_version' => 1,
                'source' => [
                    'name' => $source->name,
                    'url' => $source->url,
                ],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new StorageFailure('Lifecycle metadata could not be encoded.', previous: $exception);
        }

        if (strlen($encoded) > self::MAX_BYTES) {
            throw new StorageFailure('Lifecycle metadata is too large.');
        }

        $this->locked($provider, function () use ($path, $encoded): void {
            $this->atomic($path, $encoded."\n");
        });
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function locked(string $provider, callable $callback): mixed
    {
        $directory = $this->path($provider, true);

        if ($directory === null) {
            throw new StorageFailure('Lifecycle metadata path is invalid.');
        }

        $lock = dirname($directory).DIRECTORY_SEPARATOR.$provider.'.lock';

        if (is_link($lock)) {
            throw new StorageFailure('Lifecycle metadata lock must not be a symlink.');
        }

        $handle = fopen($lock, 'c');

        if ($handle === false) {
            throw new StorageFailure('Lifecycle metadata lock could not be opened.');
        }

        try {
            if (! flock($handle, LOCK_EX)) {
                throw new StorageFailure('Lifecycle metadata lock could not be acquired.');
            }

            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function path(string $provider, bool $create): ?string
    {
        if (preg_match('/^[a-z][a-z0-9-]{0,31}$/', $provider) !== 1) {
            return null;
        }

        $root = realpath($this->projectRoot);

        if ($root === false || ! is_dir($root)) {
            throw new StorageFailure('Project root must be an existing directory.');
        }

        $directory = $root;

        foreach (['.stack-scout', 'lifecycle', 'v1'] as $segment) {
            $directory .= DIRECTORY_SEPARATOR.$segment;

            if (is_link($directory)) {
                throw new StorageFailure('Lifecycle metadata path must not be a symlink.');
            }

            if (is_dir($directory)) {
                continue;
            }

            if (! $create || is_file($directory)) {
                return null;
            }

            if (! mkdir($directory, 0700) && ! is_dir($directory)) {
                throw new StorageFailure('Lifecycle metadata directory could not be created.');
            }
        }

        return $directory.DIRECTORY_SEPARATOR.$provider.'.json';
    }

    private function observation(mixed $row): ?Observation
    {
        if (! is_array($row)) {
            return null;
        }

        $source = $row['source'] ?? null;

        if (! is_array($source) || ! is_string($source['name'] ?? null) || $source['name'] === '') {
            return null;
        }

        $url = $source['url'] ?? null;

        if ($url !== null && ! is_string($url)) {
            return null;
        }

        try {
            return new Observation(
                is_string($row['kind'] ?? null) ? $row['kind'] : '',
                is_string($row['provider'] ?? null) ? $row['provider'] : '',
                is_string($row['model_id'] ?? null) ? $row['model_id'] : '',
                is_string($row['platform'] ?? null) ? $row['platform'] : '',
                is_string($row['status'] ?? null) ? $row['status'] : '',
                is_string($row['retirement_date'] ?? null) ? $row['retirement_date'] : null,
                is_string($row['date_precision'] ?? null) ? $row['date_precision'] : '',
                is_string($row['owner'] ?? null) ? $row['owner'] : null,
                ($row['listed'] ?? null) === true,
                new Source($source['name'], $url),
                is_string($row['replacement'] ?? null) ? $row['replacement'] : null,
            );
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function atomic(string $path, string $contents): void
    {
        if (is_link($path)) {
            throw new StorageFailure('Lifecycle metadata path must not be a symlink.');
        }

        $temporary = $path.'.'.bin2hex(random_bytes(8)).'.tmp';
        $handle = fopen($temporary, 'x');

        if ($handle === false) {
            throw new StorageFailure('Lifecycle metadata could not be written.');
        }

        $written = fwrite($handle, $contents);
        fflush($handle);
        fclose($handle);

        if ($written !== strlen($contents)) {
            unlink($temporary);

            throw new StorageFailure('Lifecycle metadata could not be written.');
        }

        chmod($temporary, 0600);

        if (! rename($temporary, $path)) {
            unlink($temporary);

            throw new StorageFailure('Lifecycle metadata could not be written.');
        }
    }
}
