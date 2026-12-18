<?php

declare(strict_types=1);

use StackScout\Lifecycle\OpenAiListFailure;
use StackScout\Lifecycle\ParseOpenAiModelList;

function openAiFixture(string $name): string
{
    $contents = file_get_contents(dirname(__DIR__).'/Fixtures/openai/'.$name);

    expect($contents)->toBeString();

    return (string) $contents;
}

it('preserves shutdown dates without treating a missing date as active', function () {
    $observations = (new ParseOpenAiModelList)->parse(openAiFixture('models-valid.json'));

    expect($observations)->toHaveCount(2)
        ->and($observations[0]->modelId)->toBe('gpt-4o')
        ->and($observations[0]->platform)->toBe('openai-api')
        ->and($observations[0]->status)->toBe('deprecated')
        ->and($observations[0]->retirementDate)->toBe('2027-01-14')
        ->and($observations[0]->datePrecision)->toBe('confirmed')
        ->and($observations[0]->replacement)->toBeNull()
        ->and($observations[0]->owner)->toBe('system')
        ->and($observations[0]->listed)->toBeTrue()
        ->and($observations[0]->source->name)->toBe('openai-models')
        ->and($observations[1]->modelId)->toBe('gpt-4o-mini')
        ->and($observations[1]->status)->toBe('unknown')
        ->and($observations[1]->retirementDate)->toBeNull()
        ->and($observations[1]->datePrecision)->toBe('unknown')
        ->and($observations[1]->status)->not->toBe('active')
        ->and($observations[1]->status)->not->toBe('deprecated');
});

it('keeps an omitted shutdown date unknown', function () {
    $observations = (new ParseOpenAiModelList)->parse(openAiFixture('models-missing-dates.json'));

    expect($observations)->toHaveCount(1)
        ->and($observations[0]->status)->toBe('unknown')
        ->and($observations[0]->retirementDate)->toBeNull()
        ->and($observations[0]->status)->not->toBe('active');
});

it('accepts an empty catalog without inventing retirements', function () {
    expect((new ParseOpenAiModelList)->parse(openAiFixture('models-empty.json')))->toBe([]);
});

it('rejects a malformed catalog and an incomplete page', function () {
    $parser = new ParseOpenAiModelList;

    expect(fn () => $parser->parse(openAiFixture('models-malformed.json')))
        ->toThrow(OpenAiListFailure::class, 'did not match')
        ->and(fn () => $parser->parse('{"object":"list","data":[{"id":"gpt-4o","shutdown_date":"next week"}]}'))
        ->toThrow(fn (OpenAiListFailure $failure): bool => $failure->diagnosticCode === 'lifecycle_response_invalid')
        ->and(fn () => $parser->parse(openAiFixture('models-incomplete.json')))
        ->toThrow(fn (OpenAiListFailure $failure): bool => $failure->diagnosticCode === 'lifecycle_coverage_incomplete');
});
