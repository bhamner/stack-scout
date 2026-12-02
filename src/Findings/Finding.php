<?php

declare(strict_types=1);

namespace StackScout\Findings;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class Finding
{
    public function __construct(
        public string $id,
        public string $checkId,
        public Category $category,
        public Severity $severity,
        public Resource $resource,
        public string $title,
        public Evidence $evidence,
        public Source $source,
        public ?Remediation $remediation,
        ?DateTimeImmutable $firstSeenAt,
        DateTimeImmutable $observedAt,
        ?DateTimeImmutable $deadline,
        public ReportState $freshness,
    ) {
        $this->requireText($id, 'Finding id');
        $this->requireText($checkId, 'Check id');
        $this->requireText($title, 'Finding title');
        $this->firstSeenAt = $this->normalize($firstSeenAt);
        $this->observedAt = UtcInstant::normalize($observedAt);
        $this->deadline = $this->normalize($deadline);
    }

    public ?DateTimeImmutable $firstSeenAt;

    public DateTimeImmutable $observedAt;

    public ?DateTimeImmutable $deadline;

    public static function identity(string $checkId, string $rule, string $resourceName, ?string $version = null): string
    {
        foreach (['Check id' => $checkId, 'Rule' => $rule, 'Resource name' => $resourceName] as $label => $part) {
            if ($part === '' || str_contains($part, ':')) {
                throw new InvalidArgumentException($label.' must not be empty or contain a colon.');
            }
        }

        if ($version !== null && str_contains($version, ':')) {
            throw new InvalidArgumentException('Version must not contain a colon.');
        }

        $identity = $checkId.':'.$rule.':'.$resourceName;

        if ($version !== null && $version !== '') {
            $identity .= ':'.$version;
        }

        return $identity;
    }

    public function presented(ReportState $freshness, ?DateTimeImmutable $firstSeenAt = null): self
    {
        return new self(
            $this->id,
            $this->checkId,
            $this->category,
            $this->severity,
            $this->resource,
            $this->title,
            $this->evidence,
            $this->source,
            $this->remediation,
            $firstSeenAt ?? $this->firstSeenAt,
            $this->observedAt,
            $this->deadline,
            $freshness,
        );
    }

    private function requireText(string $value, string $label): void
    {
        if ($value === '') {
            throw new InvalidArgumentException($label.' must not be empty.');
        }
    }

    private function normalize(?DateTimeImmutable $instant): ?DateTimeImmutable
    {
        if ($instant === null) {
            return null;
        }

        return UtcInstant::normalize($instant);
    }
}
