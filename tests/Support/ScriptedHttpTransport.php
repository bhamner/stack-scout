<?php

declare(strict_types=1);

namespace Tests\Support;

use StackScout\Http\HttpExchange;
use StackScout\Http\HttpRequest;
use StackScout\Http\HttpTransport;

final class ScriptedHttpTransport implements HttpTransport
{
    /**
     * @var list<HttpRequest>
     */
    public array $requests = [];

    /**
     * @param  list<HttpExchange>  $exchanges
     */
    public function __construct(private array $exchanges) {}

    public function send(HttpRequest $request): HttpExchange
    {
        $this->requests[] = $request;

        return array_shift($this->exchanges) ?? new HttpExchange(failed: true);
    }
}
