<?php

declare(strict_types=1);

namespace StackScout\Findings;

use InvalidArgumentException;

final readonly class Observation
{
    public function __construct(
        public string $kind,
        public string $provider,
        public string $modelId,
        public string $platform,
        public string $status,
        public ?string $retirementDate,
        string $datePrecision,
        public ?string $owner,
        public bool $listed,
        public Source $source,
        public ?string $replacement = null,
    ) {
        if ($datePrecision === 'date') {
            $datePrecision = 'confirmed';
        }

        $this->token($kind, 'Observation kind');
        $this->token($provider, 'Observation provider');
        $this->token($status, 'Observation status');
        $this->label($modelId, 'Model id');
        $this->label($platform, 'Platform');

        if (! in_array($datePrecision, ['confirmed', 'tentative', 'earliest', 'unknown'], true)) {
            throw new InvalidArgumentException('Date precision must be confirmed, tentative, earliest, or unknown.');
        }

        if ($owner !== null) {
            $this->label($owner, 'Owner');
        }

        if ($retirementDate === null && $datePrecision !== 'unknown') {
            throw new InvalidArgumentException('A missing retirement date uses unknown precision.');
        }

        if ($retirementDate !== null && ($datePrecision === 'unknown' || ! $this->date($retirementDate))) {
            throw new InvalidArgumentException('Retirement date must be a calendar date.');
        }

        if ($replacement !== null) {
            $this->label($replacement, 'Replacement');
        }

        $this->datePrecision = $datePrecision;
    }

    public string $datePrecision;

    private function token(string $value, string $label): void
    {
        if (preg_match('/^[a-z0-9_]+$/', $value) !== 1) {
            throw new InvalidArgumentException($label.' must be a lowercase token.');
        }
    }

    private function label(string $value, string $name): void
    {
        if (preg_match('/^[^\s[:cntrl:]]{1,256}$/', $value) !== 1) {
            throw new InvalidArgumentException($name.' must not be empty.');
        }
    }

    private function date(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches) !== 1) {
            return false;
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }
}
