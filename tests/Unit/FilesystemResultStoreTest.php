<?php

declare(strict_types=1);

use StackScout\Engine\CheckRecord;
use StackScout\Engine\CheckSnapshot;
use StackScout\Storage\CorruptCache;
use StackScout\Storage\FilesystemResultStore;
use StackScout\Storage\StorageFailure;
use Tests\Support\SampleFinding;

it('round-trips a record and rejects corrupt or linked cache files', function () {
    $root = sys_get_temp_dir().'/stack-scout-'.bin2hex(random_bytes(4));
    $outside = sys_get_temp_dir().'/stack-scout-'.bin2hex(random_bytes(4));
    mkdir($root);
    mkdir($outside);
    $finding = SampleFinding::make();
    $record = (new CheckRecord(null, null, null))->recordAttempt(new CheckSnapshot(
        SampleFinding::completeWith($finding),
        hash('sha256', 'fingerprint'),
        'synthetic-1',
        new DateTimeImmutable('2026-01-01T12:00:00Z'),
    ));

    try {
        $store = new FilesystemResultStore($root);
        $store->save('example.synthetic', $record);
        $loaded = (new FilesystemResultStore($root))->load('example.synthetic');
        $path = $root.'/.stack-scout/cache/v1/'.hash('sha256', 'example.synthetic').'.json';
        file_put_contents($outside.'/secret.json', 'secret');

        expect($loaded?->unresolvedFindings()[0]->id)->toBe($finding->id)
            ->and(file_get_contents($path))->not->toContain('.tmp');

        file_put_contents($path, '{');

        expect(fn () => (new FilesystemResultStore($root))->load('example.synthetic'))
            ->toThrow(CorruptCache::class);

        unlink($path);
        symlink($outside.'/secret.json', $path);

        expect(fn () => (new FilesystemResultStore($root))->load('example.synthetic'))
            ->toThrow(StorageFailure::class, 'symlink')
            ->and(file_get_contents($outside.'/secret.json'))->toBe('secret');
    } finally {
        if (is_link($root.'/.stack-scout/cache/v1/'.hash('sha256', 'example.synthetic').'.json')) {
            unlink($root.'/.stack-scout/cache/v1/'.hash('sha256', 'example.synthetic').'.json');
        }

        $remove = function (string $directory) use (&$remove): void {
            if (! is_dir($directory)) {
                return;
            }

            foreach (scandir($directory) ?: [] as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }

                $path = $directory.'/'.$item;

                if (is_link($path) || is_file($path)) {
                    unlink($path);

                    continue;
                }

                $remove($path);
            }

            rmdir($directory);
        };
        $remove($root);
        $remove($outside);
    }
});
