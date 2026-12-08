<?php

declare(strict_types=1);

use StackScout\Npm\NpmScanFailure;
use StackScout\Npm\ParseNpmAudit;

function npmFixture(string $name): string
{
    $contents = file_get_contents(dirname(__DIR__).'/Fixtures/npm/'.$name);

    expect($contents)->toBeString();

    return is_string($contents) ? $contents : '';
}

it('reads an npm audit report version 2 document', function () {
    $clean = (new ParseNpmAudit)->parse(npmFixture('audit-clean.json'));
    $document = (new ParseNpmAudit)->parse(npmFixture('audit-findings.json'));
    $critical = $document->advisories[1];

    expect($clean->advisories)->toBe([])
        ->and($document->advisories)->toHaveCount(6)
        ->and($critical->advisoryId)->toBe('1001')
        ->and($critical->severity)->toBe('critical')
        ->and($critical->affectedVersions)->toBe('>=1.0.0 <1.2.3')
        ->and($critical->aliases)->toBe(['CVE-2024-0001', 'GHSA-example-http'])
        ->and($critical->score)->toBe('9.8')
        ->and($critical->fix->available)->toBeFalse()
        ->and($document->chains)->toHaveCount(1)
        ->and($document->chains[0]->dependent)->toBe('example-http')
        ->and($document->chains[0]->through)->toBe('example-logger');
});

it('rejects malformed, unsupported, and failed npm audit documents', function () {
    expect(fn () => (new ParseNpmAudit)->parse(npmFixture('audit-malformed.txt')))
        ->toThrow(NpmScanFailure::class)
        ->and(fn () => (new ParseNpmAudit)->parse(npmFixture('audit-v1.json')))
        ->toThrow(NpmScanFailure::class);
    $network = fn () => (new ParseNpmAudit)->parse(npmFixture('audit-network.json'));
    $failed = fn () => (new ParseNpmAudit)->parse(npmFixture('audit-error.json'));

    expect($network)->toThrow(fn (NpmScanFailure $failure) => $failure->diagnosticCode === 'npm_network')
        ->and($failed)->toThrow(fn (NpmScanFailure $failure) => $failure->diagnosticCode === 'npm_failed');
});
