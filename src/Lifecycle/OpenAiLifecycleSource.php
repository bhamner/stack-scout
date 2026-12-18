<?php

declare(strict_types=1);

namespace StackScout\Lifecycle;

use StackScout\Engine\Diagnostic;
use StackScout\Http\HttpExchange;
use StackScout\Http\HttpRequest;
use StackScout\Http\HttpTransport;

final class OpenAiLifecycleSource implements ModelLifecycleSource
{
    public const URL = 'https://api.openai.com/v1/models';

    public function __construct(
        private readonly HttpTransport $http,
        private readonly ParseOpenAiModelList $parser = new ParseOpenAiModelList,
    ) {}

    public function provider(): string
    {
        return 'openai';
    }

    public function retrieve(LifecycleQuery $query): LifecycleRetrieval
    {
        if ($query->credential === null || preg_match('/^\S{1,4096}$/', $query->credential) !== 1) {
            return new LifecycleRetrieval(
                LifecycleOutcome::CredentialsMissing,
                [],
                new Diagnostic('credentials_missing', 'OpenAI lifecycle data was not requested because no credential is configured.'),
            );
        }

        $slice = max(1, intdiv(max(1, $query->timeoutSeconds), 2));
        $exchange = $this->once($query->credential, $slice);

        if ($this->retryable($exchange)) {
            $exchange = $this->once($query->credential, $slice);
        }

        return $this->interpret($exchange);
    }

    private function once(string $credential, int $timeout): HttpExchange
    {
        return $this->http->send(new HttpRequest(
            'GET',
            self::URL,
            [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer '.$credential,
            ],
            $timeout,
        ));
    }

    private function retryable(HttpExchange $exchange): bool
    {
        if ($exchange->tooLarge) {
            return false;
        }

        if ($exchange->timedOut || $exchange->failed) {
            return true;
        }

        return $exchange->status === 429 || $exchange->status >= 500;
    }

    private function interpret(HttpExchange $exchange): LifecycleRetrieval
    {
        if ($exchange->timedOut) {
            return $this->failure(LifecycleOutcome::Unavailable, 'lifecycle_timeout', 'OpenAI model listing timed out.', $exchange->retryAfterSeconds);
        }

        if ($exchange->failed) {
            return $this->failure(LifecycleOutcome::Unavailable, 'lifecycle_network', 'OpenAI model listing could not be reached.', $exchange->retryAfterSeconds);
        }

        if ($exchange->tooLarge) {
            return $this->failure(LifecycleOutcome::Invalid, 'lifecycle_response_invalid', 'OpenAI model listing did not match the supported schema.');
        }

        if ($exchange->status === 401 || $exchange->status === 403) {
            return $this->failure(LifecycleOutcome::AuthenticationFailed, 'authentication_failed', 'OpenAI rejected the configured credential.');
        }

        if ($exchange->status !== 200) {
            return $this->failure(LifecycleOutcome::Unavailable, 'lifecycle_unavailable', 'OpenAI model listing did not return lifecycle data.', $exchange->retryAfterSeconds);
        }

        try {
            return new LifecycleRetrieval(LifecycleOutcome::Succeeded, $this->parser->parse($exchange->body), null);
        } catch (OpenAiListFailure $failure) {
            $outcome = $failure->diagnosticCode === 'lifecycle_coverage_incomplete'
                ? LifecycleOutcome::Incomplete
                : LifecycleOutcome::Invalid;

            return $this->failure($outcome, $failure->diagnosticCode, $failure->getMessage());
        }
    }

    private function failure(LifecycleOutcome $outcome, string $code, string $message, ?int $retryAfter = null): LifecycleRetrieval
    {
        return new LifecycleRetrieval($outcome, [], new Diagnostic($code, $message), $retryAfter);
    }
}
