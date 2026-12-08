<?php

declare(strict_types=1);

namespace StackScout\Console\Presentation;

final readonly class TextPresentationOptions
{
    public function __construct(public bool $showTransitive = false) {}
}
