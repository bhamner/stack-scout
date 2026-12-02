<?php

declare(strict_types=1);

namespace StackScout\Storage;

use StackScout\Contracts\ResultStore;
use StackScout\Engine\CheckRecord;

final class FilesystemResultStore implements ResultStore
{
    public const MAX_BYTES = 1048576;

    private readonly CachePaths $paths;

    private readonly CheckRecordDocument $documents;

    public function __construct(string $projectRoot)
    {
        $this->paths = new CachePaths($projectRoot);
        $this->documents = new CheckRecordDocument;
    }

    public function load(string $checkId): ?CheckRecord
    {
        $path = $this->paths->existingRecord($checkId);

        if ($path === null) {
            return null;
        }

        $size = filesize($path);

        if ($size === false || $size === 0 || $size > self::MAX_BYTES) {
            throw new CorruptCache('corrupt_cache', 'Cached result is missing or too large.');
        }

        $contents = file_get_contents($path);

        if ($contents === false || strlen($contents) !== $size) {
            throw new CorruptCache('corrupt_cache', 'Cached result could not be read.');
        }

        return $this->documents->decode($checkId, $contents);
    }

    public function save(string $checkId, CheckRecord $record): void
    {
        $path = $this->paths->record($checkId);
        $this->rejectSymlink($path);

        $payload = $this->documents->encode($checkId, $record);

        if (strlen($payload) > self::MAX_BYTES) {
            throw new StorageFailure('Cached result is too large.');
        }

        $temporary = $path.'.'.bin2hex(random_bytes(8)).'.tmp';
        $handle = fopen($temporary, 'x');

        if ($handle === false) {
            throw new StorageFailure('Cached result could not be written.');
        }

        $written = fwrite($handle, $payload);
        fflush($handle);
        fclose($handle);

        if ($written !== strlen($payload)) {
            unlink($temporary);

            throw new StorageFailure('Cached result could not be written.');
        }

        chmod($temporary, 0600);
        $this->rejectSymlink($path, $temporary);

        if (! rename($temporary, $path)) {
            unlink($temporary);

            throw new StorageFailure('Cached result could not be written.');
        }
    }

    private function rejectSymlink(string $path, ?string $temporary = null): void
    {
        if (! is_link($path)) {
            return;
        }

        if ($temporary !== null) {
            unlink($temporary);
        }

        throw new StorageFailure('Cache file must not be a symlink.');
    }
}
