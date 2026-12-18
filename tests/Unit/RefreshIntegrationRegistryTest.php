<?php

declare(strict_types=1);

use StackScout\Http\HttpExchange;
use StackScout\Registry\RegistryLibrary;
use Tests\Support\ScriptedHttpTransport;

function registryHome(): string
{
    $home = sys_get_temp_dir().'/stack-scout-registry-'.bin2hex(random_bytes(4));
    mkdir($home);

    return $home;
}

function registryDocument(string $version): string
{
    $contents = file_get_contents(dirname(__DIR__, 2).'/resources/registries/ai-integrations.json');
    $decoded = json_decode(is_string($contents) ? $contents : '', true, 32, JSON_THROW_ON_ERROR);
    $decoded['version'] = $version;
    $decoded['packages'][] = [
        'ecosystem' => 'composer',
        'kind' => 'provider',
        'name' => 'acme/openai',
        'origin' => 'community',
        'providers' => ['openai'],
    ];

    return json_encode($decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

function removeRegistryHome(string $home): void
{
    if (! is_dir($home)) {
        return;
    }

    $items = scandir($home) ?: [];

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $path = $home.'/'.$item;

        if (is_file($path)) {
            unlink($path);
        }
    }

    rmdir($home);
}

it('uses the bundled registry without a network request', function () {
    $home = registryHome();
    $http = new ScriptedHttpTransport([]);
    $library = new RegistryLibrary($home, $http);

    try {
        $snapshot = $library->current();

        expect($snapshot->source)->toBe('bundled')
            ->and($snapshot->registry->version)->toBe('2026.12.17')
            ->and($snapshot->retrievedAt)->toBeNull()
            ->and($http->requests)->toBe([]);
    } finally {
        removeRegistryHome($home);
    }
});

it('downloads a registry once and reuses the cached copy', function () {
    $home = registryHome();
    $now = new DateTimeImmutable('2026-01-01T12:00:00Z');
    $http = new ScriptedHttpTransport([
        new HttpExchange(200, registryDocument('2026.12.18'), headers: ['etag' => '"registry-1"', 'last-modified' => 'Thu, 01 Jan 2026 12:00:00 GMT']),
        new HttpExchange(200, registryDocument('2026.12.19'), headers: ['etag' => '"registry-2"']),
    ]);
    $library = new RegistryLibrary($home, $http);

    try {
        $downloaded = $library->refresh($now, false, true);
        $again = $library->refresh($now->modify('+1 day'), false, false);
        $cached = $library->current();

        expect($downloaded->status)->toBe('downloaded')
            ->and($downloaded->snapshot->registry->version)->toBe('2026.12.18')
            ->and($downloaded->snapshot->registry->match('composer', 'acme/openai'))->not->toBeNull()
            ->and($again->status)->toBe('current')
            ->and($cached->source)->toBe('downloaded')
            ->and($cached->etag)->toBe('"registry-1"')
            ->and($http->requests)->toHaveCount(1)
            ->and($http->requests[0]->url)->toBe(RegistryLibrary::URL);
    } finally {
        removeRegistryHome($home);
    }
});

it('sends a conditional request and keeps the cached registry when it is unchanged', function () {
    $home = registryHome();
    $now = new DateTimeImmutable('2026-01-01T12:00:00Z');
    $http = new ScriptedHttpTransport([
        new HttpExchange(200, registryDocument('2026.12.18'), headers: ['etag' => '"registry-1"']),
        new HttpExchange(304, '', headers: ['etag' => '"registry-1"']),
    ]);
    $library = new RegistryLibrary($home, $http);

    try {
        $library->refresh($now, false, true);
        $updated = $library->refresh($now->modify('+8 days'), false, false);

        expect($updated->status)->toBe('not_modified')
            ->and($updated->snapshot->registry->version)->toBe('2026.12.18')
            ->and($http->requests[1]->headers['If-None-Match'])->toBe('"registry-1"');
    } finally {
        removeRegistryHome($home);
    }
});

it('preserves the last valid registry when a download is rejected', function () {
    $home = registryHome();
    $now = new DateTimeImmutable('2026-01-01T12:00:00Z');
    $http = new ScriptedHttpTransport([
        new HttpExchange(200, registryDocument('2026.12.18'), headers: ['etag' => '"registry-1"']),
        new HttpExchange(200, file_get_contents(dirname(__DIR__).'/Fixtures/registries/endpoint.json') ?: ''),
        new HttpExchange(500, ''),
        new HttpExchange(200, str_repeat('x', 300000)),
    ]);
    $library = new RegistryLibrary($home, $http);

    try {
        $library->refresh($now, false, true);
        $rejected = $library->refresh($now->modify('+8 days'), false, true);
        $unavailable = $library->refresh($now->modify('+9 days'), false, true);
        $oversized = $library->refresh($now->modify('+10 days'), false, true);

        expect($rejected->status)->toBe('rejected')
            ->and($unavailable->status)->toBe('unavailable')
            ->and($oversized->status)->toBe('rejected')
            ->and($library->current()->registry->version)->toBe('2026.12.18');
    } finally {
        removeRegistryHome($home);
    }
});

it('does not download while offline and falls back to the bundle when the cache is invalid', function () {
    $home = registryHome();
    $http = new ScriptedHttpTransport([new HttpExchange(200, registryDocument('2026.12.18'))]);
    $library = new RegistryLibrary($home, $http);

    try {
        $offline = $library->refresh(new DateTimeImmutable('2026-01-01T12:00:00Z'), true, true);
        file_put_contents($home.'/ai-integrations.json', '{');
        $fallback = $library->current();

        expect($offline->status)->toBe('offline')
            ->and($offline->snapshot->source)->toBe('bundled')
            ->and($http->requests)->toBe([])
            ->and($fallback->source)->toBe('bundled')
            ->and($fallback->registry->version)->toBe('2026.12.17');
    } finally {
        removeRegistryHome($home);
    }
});

it('resets to the bundled registry', function () {
    $home = registryHome();
    $http = new ScriptedHttpTransport([new HttpExchange(200, registryDocument('2026.12.18'))]);
    $library = new RegistryLibrary($home, $http);

    try {
        $library->refresh(new DateTimeImmutable('2026-01-01T12:00:00Z'), false, true);
        $reset = $library->reset();

        expect($reset->source)->toBe('bundled')
            ->and($reset->registry->version)->toBe('2026.12.17')
            ->and(is_file($home.'/ai-integrations.json'))->toBeFalse();
    } finally {
        removeRegistryHome($home);
    }
});
