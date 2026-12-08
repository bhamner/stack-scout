<?php

declare(strict_types=1);

namespace StackScout\Npm;

final readonly class NpmAuditDocument
{
    /**
     * @param  list<RawNpmAdvisory>  $advisories
     */
    public function __construct(public array $advisories) {}
}
