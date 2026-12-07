<?php

declare(strict_types=1);

namespace Fixroom\Transport;

/**
 * How the client posts to Fixroom. `CurlTransport` is the default; pass your
 * own as the `transport` option (tests, an HTTP client you already pool).
 * Implementations never throw: a network failure is `Response::unreachable()`.
 */
interface Transport
{
    /**
     * @param array<string, string> $headers
     * @param float $timeout seconds the whole request may take
     */
    public function post(string $url, string $body, array $headers, float $timeout): Response;
}
