<?php

declare(strict_types=1);

namespace Fixroom\Transport;

/**
 * Posts with ext-curl. The handle is kept, so a long-running worker reuses
 * the connection to Fixroom between batches.
 */
final class CurlTransport implements Transport
{
    public const CONNECT_TIMEOUT = 2.0;

    /** @var \CurlHandle|null */
    private $handle = null;

    public function post(string $url, string $body, array $headers, float $timeout): Response
    {
        try {
            $handle = $this->handle ??= curl_init();
            if ($handle === false) {
                $this->handle = null;
                return Response::unreachable('curl_init failed');
            }
            curl_reset($handle);
            $received = [];
            $lines = [];
            foreach ($headers as $name => $value) {
                $lines[] = $name . ': ' . $value;
            }
            $lines[] = 'Expect:'; // no "100-continue" round trip for large batches
            curl_setopt_array($handle, [
                CURLOPT_URL => $url,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $lines,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT_MS => (int) (min(self::CONNECT_TIMEOUT, $timeout) * 1000),
                CURLOPT_TIMEOUT_MS => max(1, (int) ($timeout * 1000)),
                CURLOPT_NOSIGNAL => true,
                CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$received): int {
                    $parts = explode(':', $line, 2);
                    if (count($parts) === 2) {
                        $received[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                    return strlen($line);
                },
            ]);
            $answer = curl_exec($handle);
            if ($answer === false) {
                $error = curl_error($handle) ?: 'curl error ' . curl_errno($handle);
                return Response::unreachable($error);
            }
            return new Response((int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), (string) $answer, $received);
        } catch (\Throwable $error) {
            return Response::unreachable($error->getMessage());
        }
    }
}
