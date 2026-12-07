<?php

declare(strict_types=1);

namespace Fixroom\Transport;

/**
 * Posts with PHP's HTTP stream wrapper, for a PHP built without ext-curl.
 * The client picks it only when `curl_init` does not exist.
 */
final class StreamTransport implements Transport
{
    public function post(string $url, string $body, array $headers, float $timeout): Response
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $lines),
                'content' => $body,
                'timeout' => $timeout,
                'ignore_errors' => true, // read 4xx/5xx bodies instead of failing
                'follow_location' => 0,
            ],
        ]);
        $errors = null;
        set_error_handler(static function (int $type, string $message) use (&$errors): bool {
            $errors = $message;
            return true;
        });
        try {
            $answer = @file_get_contents($url, false, $context);
        } catch (\Throwable $error) {
            $answer = false;
            $errors = $error->getMessage();
        } finally {
            restore_error_handler();
        }
        /** @var list<string> $responseHeaders */
        $responseHeaders = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        if ($answer === false && $responseHeaders === []) {
            return Response::unreachable($errors ?? 'request failed');
        }
        $status = 0;
        $parsed = [];
        foreach ($responseHeaders as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match)) {
                $status = (int) $match[1];
                $parsed = [];
                continue;
            }
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $parsed[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
        }
        return new Response($status, (string) $answer, $parsed);
    }
}
