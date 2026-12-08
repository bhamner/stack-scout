<?php

declare(strict_types=1);

use StackScout\Composer\ComposerScanFailure;
use StackScout\Composer\ParseComposerAudit;

function composerFixture(string $name): string
{
    $contents = file_get_contents(dirname(__DIR__).'/Fixtures/composer/'.$name);

    expect($contents)->toBeString();

    return is_string($contents) ? $contents : '';
}

it('reads composer 2.4 advisories without inventing severity or abandonment', function () {
    $document = (new ParseComposerAudit)->parse(composerFixture('audit-2.4-findings.json'));
    $client = $document->advisories[0];

    expect($document->vulnerabilitiesReported)->toBeTrue()
        ->and($document->abandonedReported)->toBeFalse()
        ->and($document->advisories)->toHaveCount(2)
        ->and($client->advisoryId)->toBe('PKSA-example-0001')
        ->and($client->severity)->toBeNull()
        ->and($client->affectedVersions)->toBe('>=1.0.0,<1.2.3')
        ->and($client->link)->toBe('https://github.com/advisories/GHSA-example-0001')
        ->and($client->cve)->toBe('CVE-2024-0001')
        ->and($client->aliases)->toBe(['GHSA-example-0001'])
        ->and($document->advisories[1]->severity)->toBe('critical');
});

it('reads composer 2.11 abandonment, ignored advisories, and unreachable sources', function () {
    $abandoned = (new ParseComposerAudit)->parse(composerFixture('audit-2.11-abandoned.json'));
    $ignored = (new ParseComposerAudit)->parse(composerFixture('audit-2.11-ignored.json'));
    $disabled = (new ParseComposerAudit)->parse(composerFixture('audit-disabled.json'));

    expect($abandoned->abandonedReported)->toBeTrue()
        ->and($abandoned->abandoned[0]->package)->toBe('example/legacy')
        ->and($abandoned->abandoned[0]->replacement)->toBe('example/modern')
        ->and($ignored->ignoredListed)->toBeTrue()
        ->and($ignored->advisories[0]->ignored)->toBeTrue()
        ->and($ignored->unreachable)->toBe(['https://example.invalid/advisories'])
        ->and($disabled->vulnerabilitiesReported)->toBeFalse()
        ->and($disabled->abandonedReported)->toBeTrue();
});

it('rejects malformed audit output', function () {
    expect(fn () => (new ParseComposerAudit)->parse(composerFixture('audit-malformed.txt')))
        ->toThrow(ComposerScanFailure::class);
});
