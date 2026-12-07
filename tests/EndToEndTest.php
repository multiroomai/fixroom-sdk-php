<?php

declare(strict_types=1);

namespace Fixroom\Tests;

use Fixroom\Fixroom;
use Fixroom\Tests\Support\FakeServer;
use Fixroom\Transport\CurlTransport;
use Fixroom\Transport\StreamTransport;
use PHPUnit\Framework\TestCase;

/** Through the real transports, against `php -S` running a fake Fixroom. */
final class EndToEndTest extends TestCase
{
    private FakeServer $server;

    protected function setUp(): void
    {
        Fixroom::reset();
        $this->server = new FakeServer();
    }

    protected function tearDown(): void
    {
        Fixroom::reset();
        $this->server->stop();
    }

    public function testCurlTransportDeliversLogsAndFeedback(): void
    {
        $client = Fixroom::init(['key' => 'fxk_e2e', 'host' => $this->server->host, 'service' => 'e2e', 'capture_errors' => false]);
        Fixroom::info('hello', ['n' => 1]);
        Fixroom::captureException(new \RuntimeException('over the wire'));
        $this->assertTrue($client->flush());
        $requests = $this->server->requests();
        $this->assertCount(1, $requests);
        $this->assertSame('POST', $requests[0]['method']);
        $this->assertSame('/api/sdk/v1/logs', $requests[0]['path']);
        $this->assertSame('Bearer fxk_e2e', $requests[0]['headers']['authorization']);
        $this->assertSame('application/json', $requests[0]['headers']['content-type']);
        $this->assertSame('e2e', $requests[0]['body']['resource']['service.name']);
        $this->assertSame(['hello', 'RuntimeException: over the wire'], array_column($this->server->logs(), 'message'));
        $this->assertSame(2, $client->stats()['sent']);

        $result = Fixroom::feedback('It broke', 'Broken');
        $this->assertTrue($result->ok);
        $this->assertSame('tk_test', $result->id);
        $this->assertSame('/api/sdk/v1/feedback', $this->server->requests()[1]['path']);
    }

    public function testRetryAfterOverTheWire(): void
    {
        if (method_exists($this, 'expectErrorLog')) {
            $this->expectErrorLog();
        }
        $client = Fixroom::init(['key' => 'fxk_e2e', 'host' => $this->server->host, 'capture_errors' => false]);
        $this->server->answerWith(503, '{"error":"restarting"}', ['Retry-After' => '30']);
        Fixroom::error('kept for later');
        $this->assertFalse($client->flush());
        $this->assertSame('Fixroom answered 503: restarting', $client->lastError());
        $this->server->answerNormally();
        $this->assertFalse($client->flush(), 'waits out Retry-After');
        $this->assertTrue($client->flush(null, true));
        $this->assertSame(['kept for later', 'kept for later'], array_column($this->server->logs(), 'message'));
    }

    public function testStreamTransportFallback(): void
    {
        if (method_exists($this, 'expectErrorLog')) {
            $this->expectErrorLog();
        }
        $client = Fixroom::init(['key' => 'fxk_e2e', 'host' => $this->server->host, 'capture_errors' => false, 'transport' => new StreamTransport()]);
        Fixroom::warn('via streams');
        $this->assertTrue($client->flush());
        $this->assertSame(['via streams'], array_column($this->server->logs(), 'message'));
        $this->server->answerWith(401, '{"error":"Unknown key."}');
        Fixroom::warn('refused');
        $this->assertTrue($client->flush());
        $this->assertSame(1, $client->stats()['failed']);
    }

    public function testUnreachableHostFailsFast(): void
    {
        $started = microtime(true);
        $response = (new CurlTransport())->post('http://127.0.0.1:1/api/sdk/v1/logs', '{}', [], 5.0);
        $this->assertSame(0, $response->status);
        $this->assertNotNull($response->error);
        $this->assertLessThan(2.5, microtime(true) - $started);
    }

    public function testShutdownSendsWhatIsQueuedIncludingLateShutdownFunctions(): void
    {
        [$code, , $stderr] = $this->runScript(<<<'PHP'
            \Fixroom\Fixroom::init(['key' => 'fxk_e2e', 'host' => getenv('FAKE_HOST'), 'service' => 'cli']);
            register_shutdown_function(static fn () => \Fixroom\Fixroom::warn('from a later shutdown function'));
            \Fixroom\Fixroom::info('never flushed by hand');
            echo "done\n";
            PHP);
        $this->assertSame(0, $code, $stderr);
        $this->assertSame(['never flushed by hand', 'from a later shutdown function'], array_column($this->server->logs(), 'message'));
    }

    public function testUncaughtExceptionIsReportedOnceAndPhpStillFails(): void
    {
        [$code, $stdout, $stderr] = $this->runScript(<<<'PHP'
            \Fixroom\Fixroom::init(['key' => 'fxk_e2e', 'host' => getenv('FAKE_HOST')]);
            \Fixroom\Fixroom::info('before the crash');
            throw new \DomainException('nobody caught me');
            PHP);
        $this->assertSame(255, $code);
        $this->assertStringContainsString('Uncaught DomainException: nobody caught me', $stdout . $stderr);
        $logs = $this->server->logs();
        $this->assertSame(['before the crash', 'DomainException: nobody caught me'], array_column($logs, 'message'));
        $this->assertSame('fatal', $logs[1]['level']);
        $this->assertSame('uncaught_exception', $logs[1]['attributes']['error.source']);
    }

    public function testUncaughtExceptionChainsToThePreviousHandler(): void
    {
        [, $stdout] = $this->runScript(<<<'PHP'
            set_exception_handler(static function (\Throwable $e) { echo 'app handler: ' . $e->getMessage() . "\n"; });
            \Fixroom\Fixroom::init(['key' => 'fxk_e2e', 'host' => getenv('FAKE_HOST')]);
            throw new \RuntimeException('handled by the app');
            PHP);
        $this->assertStringContainsString('app handler: handled by the app', $stdout);
        $this->assertSame(['RuntimeException: handled by the app'], array_column($this->server->logs(), 'message'));
    }

    public function testFatalErrorIsReported(): void
    {
        [$code, $stdout, $stderr] = $this->runScript(<<<'PHP'
            ini_set('memory_limit', '24M');
            \Fixroom\Fixroom::init(['key' => 'fxk_e2e', 'host' => getenv('FAKE_HOST')]);
            $hog = [];
            while (true) { $hog[] = str_repeat('x', 1024 * 1024); }
            PHP);
        $this->assertSame(255, $code);
        $this->assertStringContainsString('Allowed memory size', $stdout . $stderr);
        $logs = $this->server->logs();
        $this->assertCount(1, $logs);
        $this->assertSame('fatal', $logs[0]['level']);
        $this->assertSame('E_ERROR', $logs[0]['exception']['type']);
        $this->assertStringStartsWith('E_ERROR: Allowed memory size', $logs[0]['message']);
        $this->assertSame('fatal_error', $logs[0]['attributes']['error.source']);
    }

    public function testWarningsAreCapturedOnlyWhenAsked(): void
    {
        [$code] = $this->runScript(<<<'PHP'
            \Fixroom\Fixroom::init(['key' => 'fxk_e2e', 'host' => getenv('FAKE_HOST'), 'capture_warnings' => true]);
            echo $undefined;                 // E_WARNING, still printed by PHP
            @file_get_contents('/nonexistent/fixroom');   // silenced: not captured
            PHP);
        $this->assertSame(0, $code);
        $logs = $this->server->logs();
        $this->assertCount(1, $logs);
        $this->assertSame('warn', $logs[0]['level']);
        $this->assertStringContainsString('E_WARNING: Undefined variable $undefined', $logs[0]['message']);
    }

    /** @return array{0: int, 1: string, 2: string} exit code, stdout, stderr */
    private function runScript(string $body): array
    {
        $file = sys_get_temp_dir() . '/fixroom-script-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($file, "<?php\nrequire " . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ";\n" . $body . "\n");
        try {
            $process = proc_open(
                [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', $file],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                ['FAKE_HOST' => $this->server->host, 'PATH' => getenv('PATH') ?: '/usr/bin:/bin'],
            );
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($process);
            return [$code, (string) $stdout, (string) $stderr];
        } finally {
            @unlink($file);
        }
    }
}
