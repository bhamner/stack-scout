<?php

declare(strict_types=1);

namespace StackScout\Http;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

final class SymfonyHttpTransport implements HttpTransport
{
    private const MAX_BODY_BYTES = 2097152;

    private readonly HttpClientInterface $client;

    public function __construct(?HttpClientInterface $client = null)
    {
        $this->client = $client ?? HttpClient::create([
            'max_redirects' => 0,
        ]);
    }

    public function send(HttpRequest $request): HttpExchange
    {
        try {
            $response = $this->client->request($request->method, $request->url, [
                'headers' => $request->headers,
                'timeout' => $request->timeoutSeconds,
                'max_duration' => $request->timeoutSeconds,
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
            $responseHeaders = $response->getHeaders(false);
            $retryAfter = $this->retryAfter($responseHeaders);
            $headers = $this->cacheHeaders($responseHeaders);
            $body = $response->getContent(false);

            if (strlen($body) > self::MAX_BODY_BYTES) {
                return new HttpExchange($status, '', false, false, true, $retryAfter, $headers);
            }

            return new HttpExchange($status, $body, false, false, false, $retryAfter, $headers);
        } catch (TimeoutExceptionInterface) {
            return new HttpExchange(timedOut: true);
        } catch (TransportExceptionInterface) {
            return new HttpExchange(failed: true);
        } catch (Throwable) {
            return new HttpExchange(failed: true);
        }
    }

    /**
     * @param  array<string, list<string>>  $headers
     */
    private function retryAfter(array $headers): ?int
    {
        $value = $headers['retry-after'][0] ?? null;

        if (! is_string($value) || preg_match('/^\d{1,6}$/', $value) !== 1) {
            return null;
        }

        return (int) $value;
    }

    /**
     * @param  array<string, list<string>>  $headers
     * @return array<string, string>
     */
    private function cacheHeaders(array $headers): array
    {
        $selected = [];

        foreach (['etag', 'last-modified'] as $name) {
            $value = $headers[$name][0] ?? null;

            if (! is_string($value) || $value === '' || strlen($value) > 256 || preg_match('/^[\x20-\x7e]+$/', $value) !== 1) {
                continue;
            }

            $selected[$name] = $value;
        }

        return $selected;
    }
}
