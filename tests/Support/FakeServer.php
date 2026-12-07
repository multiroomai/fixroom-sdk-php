<?php

declare(strict_types=1);

namespace Fixroom\Tests\Support;

/** `php -S` running router.php on a free port, for end-to-end tests through the real transport. */
final class FakeServer
{
    public readonly string $host;
    public readonly string $log;
    public readonly string $control;
    /** @var resource */
    private $process;

    public function __construct()
    {
        $dir = sys_get_temp_dir() . '/fixroom-fake-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $this->log = $dir . '/requests.jsonl';
        $this->control = $dir . '/control.json';
        touch($this->log);
        $port = self::freePort();
        $this->host = 'http://127.0.0.1:' . $port;
        $env = ['FIXROOM_FAKE_LOG' => $this->log, 'FIXROOM_FAKE_CONTROL' => $this->control, 'PATH' => getenv('PATH') ?: '/usr/bin:/bin'];
        $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/router.php'], [0 => ['pipe', 'r'], 1 => ['file', $dir . '/server.out', 'a'], 2 => ['file', $dir . '/server.out', 'a']], $pipes, null, $env);
        if (!is_resource($process)) {
            throw new \RuntimeException('could not start php -S');
        }
        $this->process = $process;
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
            if ($socket) {
                fclose($socket);
                return;
            }
            usleep(50_000);
        }
        $this->stop();
        throw new \RuntimeException('php -S did not start');
    }

    /** @param array<string, string> $headers */
    public function answerWith(int $status, string $body = '{}', array $headers = []): void
    {
        file_put_contents($this->control, json_encode(['status' => $status, 'body' => $body, 'headers' => (object) $headers]));
    }

    public function answerNormally(): void
    {
        @unlink($this->control);
    }

    /** @return list<array{method: string, path: string, headers: array<string, string>, body: mixed}> */
    public function requests(): array
    {
        $lines = array_filter(explode("\n", (string) file_get_contents($this->log)));
        return array_values(array_map(static fn (string $line) => json_decode($line, true), $lines));
    }

    /** @return list<array<string, mixed>> */
    public function logs(): array
    {
        $logs = [];
        foreach ($this->requests() as $request) {
            if ($request['path'] === '/api/sdk/v1/logs') {
                array_push($logs, ...$request['body']['logs']);
            }
        }
        return $logs;
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $dir = dirname($this->log);
        foreach ([$this->log, $this->control, $dir . '/server.out'] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        return (int) substr((string) strrchr((string) $name, ':'), 1);
    }
}
