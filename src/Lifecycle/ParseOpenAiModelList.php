<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use JsonException;
use StackScout\Findings\Observation;
use StackScout\Findings\Source;

final class ParseOpenAiModelList
{
    public const SOURCE_URL = 'https://developers.openai.com/api/reference/resources/models/methods/list/';

    /**
     * @return list<Observation>
     */
    public function parse(string $body): array
    {
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw $this->invalid();
        }

        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw $this->invalid();
        }

        $document = [];

        foreach ($decoded as $key => $value) {
            if (! is_string($key)) {
                throw $this->invalid();
            }

            $document[$key] = $value;
        }

        if (($document['object'] ?? null) !== 'list' || ! isset($document['data']) || ! is_array($document['data']) || ! array_is_list($document['data'])) {
            throw $this->invalid();
        }

        if (($document['has_more'] ?? false) === true) {
            throw new OpenAiListFailure('lifecycle_coverage_incomplete', 'OpenAI model listing did not include the full catalog.');
        }

        $seen = [];
        $observations = [];

        foreach ($document['data'] as $item) {
            $observations[] = $this->model($item, $seen);
        }

        usort($observations, fn (Observation $left, Observation $right): int => $left->modelId <=> $right->modelId);

        return $observations;
    }

    /**
     * @param  array<string, true>  $seen
     */
    private function model(mixed $item, array &$seen): Observation
    {
        if (! is_array($item) || ($item !== [] && array_is_list($item))) {
            throw $this->invalid();
        }

        $model = [];

        foreach ($item as $key => $value) {
            if (! is_string($key)) {
                throw $this->invalid();
            }

            $model[$key] = $value;
        }

        $id = $model['id'] ?? null;

        if (! is_string($id) || preg_match('/^[^\s[:cntrl:]]{1,256}$/', $id) !== 1 || isset($seen[$id])) {
            throw $this->invalid();
        }

        $seen[$id] = true;

        if (array_key_exists('object', $model) && $model['object'] !== 'model') {
            throw $this->invalid();
        }

        if (array_key_exists('created', $model) && ! is_int($model['created'])) {
            throw $this->invalid();
        }

        $owner = null;

        if (array_key_exists('owned_by', $model)) {
            if (! is_string($model['owned_by']) || preg_match('/^[^\s[:cntrl:]]{1,256}$/', $model['owned_by']) !== 1) {
                throw $this->invalid();
            }

            $owner = $model['owned_by'];
        }

        $retirement = null;

        if (array_key_exists('shutdown_date', $model) && $model['shutdown_date'] !== null) {
            if (! is_string($model['shutdown_date']) || ! $this->date($model['shutdown_date'])) {
                throw $this->invalid();
            }

            $retirement = $model['shutdown_date'];
        }

        return new Observation(
            'model_lifecycle',
            'openai',
            $id,
            'openai-api',
            $retirement === null ? 'unknown' : 'deprecated',
            $retirement,
            $retirement === null ? 'unknown' : 'confirmed',
            $owner,
            true,
            new Source('openai-models', self::SOURCE_URL),
        );
    }

    private function date(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches) !== 1) {
            return false;
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }

    private function invalid(): OpenAiListFailure
    {
        return new OpenAiListFailure('lifecycle_response_invalid', 'OpenAI model listing did not match the supported schema.');
    }
}
