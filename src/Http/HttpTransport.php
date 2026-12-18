<?php

declare(strict_types=1);

namespace StackScout\Http;

interface HttpTransport
{
    public function send(HttpRequest $request): HttpExchange;
}
