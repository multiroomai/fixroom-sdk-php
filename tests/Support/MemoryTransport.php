<?php

declare(strict_types=1);

namespace Fixroom\Tests\Support;

use Fixroom\Transport\Response;
use Fixroom\Transport\Transport;

/** A fake Fixroom in memory: records each request, answers what the test queued (200 by default). */
final class MemoryTransport implements Transport
{
    /** @var list<array{url: string, body: array<string, mixed>, raw: string, headers: array<string, string>, timeout: float}> */
    public array $requests = [];
    /** @var list<Response> */
    private array $answers = [];

    public function answer(Response ...$responses): void
    {
        array_push($this->answers, ...$responses);
    }

    public function post(string $url, string $body, array $headers, float $timeout): Response
    {
        $decoded = json_decode($body, true);
        $this->requests[] = ['url' => $url, 'body' => is_array($decoded) ? $decoded : [], 'raw' => $body, 'headers' => $headers, 'timeout' => $timeout];
        $answer = array_shift($this->answers);
        if ($answer !== null) {
            return $answer;
        }
        $count = is_array($decoded['logs'] ?? null) ? count($decoded['logs']) : 0;
        return new Response(200, (string) json_encode(['accepted' => $count, 'dropped' => 0]));
    }

    /** @return list<array<string, mixed>> every record sent to the logs endpoint, in order */
    public function logs(): array
    {
        $logs = [];
        foreach ($this->requests as $request) {
            if (str_ends_with($request['url'], '/logs')) {
                array_push($logs, ...$request['body']['logs']);
            }
        }
        return $logs;
    }
}
