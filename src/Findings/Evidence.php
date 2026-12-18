<?php

declare(strict_types=1);

namespace StackScout\Findings;

use InvalidArgumentException;

final readonly class Evidence
{
    /**
     * @param  array<mixed>  $aliases
     */
    public function __construct(
        public ?string $advisoryId = null,
        array $aliases = [],
        public ?string $sourceSeverity = null,
        public ?string $score = null,
        public ?string $vector = null,
        public ?string $affectedVersions = null,
        ?string $datePrecision = null,
    ) {
        $this->requireOptionalText($advisoryId, 'Advisory id');
        $this->requireOptionalText($sourceSeverity, 'Source severity');
        $this->requireOptionalText($score, 'Score');
        $this->requireOptionalText($vector, 'Vector');
        $this->requireOptionalText($affectedVersions, 'Affected versions');

        if ($datePrecision === 'date') {
            $datePrecision = 'confirmed';
        }

        if ($datePrecision !== null && ! in_array($datePrecision, ['confirmed', 'tentative', 'earliest', 'unknown'], true)) {
            throw new InvalidArgumentException('Date precision must be confirmed, tentative, earliest, or unknown.');
        }

        $this->datePrecision = $datePrecision;
        $this->aliases = $this->strings($aliases, 'Alias', 'Aliases');
    }

    /**
     * @var list<string>
     */
    public array $aliases;

    public ?string $datePrecision;

    /**
     * @param  array<mixed>  $values
     * @return list<string>
     */
    private function strings(array $values, string $singular, string $plural): array
    {
        if (! array_is_list($values)) {
            throw new InvalidArgumentException($plural.' must be a list.');
        }

        $validated = [];

        foreach ($values as $value) {
            if (! is_string($value) || $value === '') {
                throw new InvalidArgumentException($singular.' must not be empty.');
            }

            $validated[] = $value;
        }

        return $validated;
    }

    private function requireOptionalText(?string $value, string $label): void
    {
        if ($value === '') {
            throw new InvalidArgumentException($label.' must not be empty.');
        }
    }
}
