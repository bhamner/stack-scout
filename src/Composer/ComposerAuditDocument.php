<?php

declare(strict_types=1);

namespace StackScout\Composer;

final readonly class ComposerAuditDocument
{
    /**
     * @param  list<RawAdvisory>  $advisories
     * @param  list<RawAbandoned>  $abandoned
     * @param  list<string>  $unreachable
     */
    public function __construct(
        public bool $vulnerabilitiesReported,
        public array $advisories,
        public bool $abandonedReported,
        public array $abandoned,
        public bool $ignoredListed,
        public array $unreachable,
    ) {}
}
