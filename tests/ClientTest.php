<?php

declare(strict_types=1);

namespace Fixroom\Tests;

use Fixroom\Client;
use Fixroom\Fixroom;
use Fixroom\Psr3Logger;
use Fixroom\Tests\Support\MemoryTransport;
use Fixroom\Transport\Response;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    private MemoryTransport $transport;

    protected function setUp(): void
    {
        Fixroom::reset();
        $this->transport = new MemoryTransport();
        // PHPUnit 12 points error_log at a capture file per test; older ones use the bootstrap's.
        $log = (string) ini_get('error_log');
        if ($log !== '' && is_file($log)) {
            file_put_contents($log, '');
        }
    }

    protected function tearDown(): void
    {
        Fixroom::reset();
    }

    /** @param array<string, mixed> $options */
    private function client(array $options = []): Client
    {
        return Fixroom::init($options + [
            'key' => 'fxk_test',
            'host' => 'https://fixroom.test/',
            'service' => 'billing',
            'environment' => 'production',
            'release' => '4f2c9e1',
            'capture_errors' => false,
            'flush_interval' => null,
            'transport' => $this->transport,
        ]);
    }

    /** What the SDK wrote with error_log() during this test; also tells PHPUnit 12 not to print it. */
    private function errorLog(): string
    {
        $log = (string) ini_get('error_log');
        return $log !== '' && is_file($log) ? (string) file_get_contents($log) : '';
    }

    private function expectWarnings(): void
    {
        if (method_exists($this, 'expectErrorLog')) {
            $this->expectErrorLog();
        }
    }

    public function testSendsTheWireFormat(): void
    {
        $client = $this->client(['resource' => ['region' => 'eu']]);
        Fixroom::info('order placed', ['order.id' => 'o_1', 'amount' => 12.5]);
        $this->assertSame([], $this->transport->requests, 'nothing is sent before a flush');
        $this->assertTrue($client->flush());

        $request = $this->transport->requests[0];
        $this->assertSame('https://fixroom.test/api/sdk/v1/logs', $request['url']);
        $this->assertSame('Bearer fxk_test', $request['headers']['Authorization']);
        $this->assertSame('application/json', $request['headers']['Content-Type']);
        $this->assertSame(5.0, $request['timeout']);
        $this->assertSame(['name' => 'fixroom-php', 'version' => Client::SDK_VERSION], $request['body']['sdk']);
        $resource = $request['body']['resource'];
        $this->assertSame('billing', $resource['service.name']);
        $this->assertSame('production', $resource['deployment.environment']);
        $this->assertSame('4f2c9e1', $resource['service.version']);
        $this->assertSame('php', $resource['process.runtime.name']);
        $this->assertSame(PHP_VERSION, $resource['process.runtime.version']);
        $this->assertSame(getmypid(), $resource['process.pid']);
        $this->assertSame(gethostname(), $resource['host.name']);
        $this->assertSame(PHP_SAPI, $resource['php.sapi']);
        $this->assertSame('eu', $resource['region']);

        $record = $request['body']['logs'][0];
        $this->assertSame('info', $record['level']);
        $this->assertSame('order placed', $record['message']);
        $this->assertSame(['order.id' => 'o_1', 'amount' => 12.5], $record['attributes']);
        $this->assertEqualsWithDelta(Client::now(), $record['timestamp'], 5000);
        $this->assertStringContainsString('"amount":12.5', $request['raw']);
        $this->assertSame(['queued' => 0, 'sent' => 1, 'dropped' => 0, 'failed' => 0, 'repeated' => 0], $client->stats());
    }

    public function testVersionMatchesComposerJson(): void
    {
        $composer = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true);
        $this->assertSame($composer['version'], Client::SDK_VERSION);
        $this->assertSame('fixroom/sdk', $composer['name']);
    }

    public function testLevelsAndMinLevel(): void
    {
        $client = $this->client(['min_level' => 'info', 'dedupe' => false]);
        Fixroom::trace('t');
        Fixroom::debug('d');
        Fixroom::info('i');
        Fixroom::warning('w1');
        Fixroom::warn('w2');
        Fixroom::error('e');
        Fixroom::fatal('f');
        $client->notice('n');
        $client->critical('c');
        Fixroom::log('emergency', 'em');
        $client->flush();
        $this->assertSame(
            [['info', 'i'], ['warn', 'w1'], ['warn', 'w2'], ['error', 'e'], ['fatal', 'f'], ['info', 'n'], ['fatal', 'c'], ['fatal', 'em']],
            array_map(static fn ($r) => [$r['level'], $r['message']], $this->transport->logs()),
        );
    }

    public function testAttributePrecedence(): void
    {
        $client = $this->client(['attributes' => ['a' => 'init', 'b' => 'init', 'c' => 'init', 'd' => 'init']]);
        $client->setUser(['id' => 9, 'email' => 'ana@example.com', 'username' => 'ana', 'plan' => 'pro', 'gone' => null]);
        $client->setAttributes(['b' => 'set', 'c' => 'set', 'd' => 'set', 'user.email' => 'context@example.com']);
        $child = $client->child(['c' => 'child', 'd' => 'child']);
        $child->info('hi', ['d' => 'record']);
        $client->setAttributes(['a' => null]);
        $client->setUser(null);
        $client->info('after');
        $client->flush();
        [$first, $second] = $this->transport->logs();
        $this->assertSame([
            'user.id' => '9',
            'user.email' => 'context@example.com',
            'user.name' => 'ana',
            'user.plan' => 'pro',
            'a' => 'init',
            'b' => 'set',
            'c' => 'child',
            'd' => 'record',
        ], $first['attributes']);
        $this->assertSame(['b' => 'set', 'c' => 'set', 'd' => 'set', 'user.email' => 'context@example.com'], $second['attributes']);
    }

    public function testChildMadeBeforeInitLogsOnceInitRuns(): void
    {
        $early = Fixroom::child(['module' => 'billing']);
        $early->info('before init');            // no client yet: nothing happens
        Fixroom::setUser(['id' => 'u_1']);       // remembered across init
        Fixroom::setAttributes(['tenant' => 'acme']);
        $client = $this->client();
        $early->warning('after init', ['ms' => 1200]);
        $client->flush();
        $logs = $this->transport->logs();
        $this->assertCount(1, $logs);
        $this->assertSame(['user.id' => 'u_1', 'tenant' => 'acme', 'module' => 'billing', 'ms' => 1200], $logs[0]['attributes']);
    }

    public function testShortcutsBeforeInitDoNothing(): void
    {
        Fixroom::info('nobody listens');
        Fixroom::captureException(new \RuntimeException('x'));
        $this->assertTrue(Fixroom::flush());
        $result = Fixroom::feedback('hello');
        $this->assertFalse($result->ok);
        $this->assertSame('Call Fixroom::init() first.', $result->error);
    }

    public function testCaptureException(): void
    {
        $client = $this->client();
        $cause = new \InvalidArgumentException('bad amount');
        $error = new \RuntimeException('payment failed', 0, $cause);
        $line = __LINE__ - 1;
        Fixroom::captureException($error, ['order.id' => 'o_1']);
        $client->flush();
        $record = $this->transport->logs()[0];
        $this->assertSame('error', $record['level']);
        $this->assertSame('exception', $record['event']);
        $this->assertSame('RuntimeException: payment failed', $record['message']);
        $this->assertSame('RuntimeException', $record['exception']['type']);
        $this->assertSame('payment failed', $record['exception']['message']);
        $trace = $record['exception']['stacktrace'];
        $this->assertStringStartsWith(__FILE__ . '(' . $line . ")\n#0 ", $trace);
        $this->assertStringContainsString("\nCaused by: InvalidArgumentException: bad amount\n" . __FILE__ . '(', $trace);
        $this->assertSame(['order.id' => 'o_1'], $record['attributes']);
    }

    public function testTheSameThrowableIsReportedOnce(): void
    {
        $client = $this->client(['dedupe' => false]);
        $error = new \LogicException('once');
        $client->captureException($error);
        Fixroom::captureException($error, [], 'fatal');
        $client->error('payment failed', ['exception' => $error]);
        (new Psr3Logger())->error('again', ['exception' => $error]);
        $client->flush();
        $this->assertCount(1, $this->transport->logs());
    }

    public function testAThrowableAmongTheAttributesBecomesTheException(): void
    {
        $client = $this->client();
        $client->error('payment failed', ['exception' => new \DomainException('declined'), 'order.id' => 7]);
        $client->error(new \UnexpectedValueException('as the message'));
        $client->flush();
        [$first, $second] = $this->transport->logs();
        $this->assertSame('payment failed', $first['message']);
        $this->assertSame('DomainException', $first['exception']['type']);
        $this->assertSame(['order.id' => 7], $first['attributes']);
        $this->assertArrayNotHasKey('event', $first);
        $this->assertSame('UnexpectedValueException: as the message', $second['message']);
        $this->assertSame('exception', $second['event']);
    }

    public function testDedupeCountsRepeatsAndSendsThemWhenTheWindowEnds(): void
    {
        $client = $this->client(['dedupe' => 0.2]);
        for ($i = 0; $i < 5; $i++) {
            $client->captureException(new \RuntimeException('loop'));   // same type, message and line
        }
        $client->warn('not deduped');
        $client->warn('not deduped');
        $client->flush();
        $this->assertCount(3, $this->transport->logs());
        $this->assertSame(4, $client->stats()['repeated']);
        usleep(250_000);
        $client->flush();
        $logs = $this->transport->logs();
        $this->assertCount(4, $logs);
        $this->assertSame(4, $logs[3]['attributes']['log.repeated']);
        $this->assertSame(200, $logs[3]['attributes']['log.repeated_window_ms']);
        $this->assertSame('RuntimeException: loop', $logs[3]['message']);
    }

    public function testShutdownSendsPendingRepeats(): void
    {
        $client = $this->client();
        $client->error('same');
        $client->error('same');
        $client->shutdown();
        $logs = $this->transport->logs();
        $this->assertCount(2, $logs);
        $this->assertSame(1, $logs[1]['attributes']['log.repeated']);
        $client->info('after shutdown');
        $client->flush();
        $this->assertCount(2, $this->transport->logs());
    }

    public function testSendsAtMaxBatchSize(): void
    {
        $client = $this->client(['max_batch_size' => 3]);
        $client->info('1');
        $client->info('2');
        $this->assertCount(0, $this->transport->requests);
        $client->info('3');
        $this->assertCount(1, $this->transport->requests);
        $this->assertCount(3, $this->transport->requests[0]['body']['logs']);
    }

    public function testFlushIntervalSendsAnOverdueBatch(): void
    {
        $client = $this->client(['flush_interval' => 0.05]);
        $client->info('first');
        $this->assertCount(0, $this->transport->requests);
        usleep(80_000);
        $client->info('second');
        $this->assertCount(1, $this->transport->requests);
        $this->assertCount(2, $this->transport->logs());
    }

    public function testMaxQueueSizeDropsTheOldest(): void
    {
        $this->expectWarnings();
        $client = $this->client(['max_queue_size' => 3, 'max_batch_size' => 100]);
        foreach (['1', '2', '3', '4', '5'] as $message) {
            $client->info($message);
        }
        $this->assertSame(2, $client->stats()['dropped']);
        $client->flush();
        $this->assertSame(['3', '4', '5'], array_column($this->transport->logs(), 'message'));
        $this->assertStringContainsString('[fixroom] the queue is full (3)', $this->errorLog());
    }

    public function testKeepsABatchForRetryAndBacksOff(): void
    {
        $this->expectWarnings();
        $client = $this->client();
        $this->transport->answer(new Response(503, '{"error":"busy"}'));
        $client->info('kept');
        $this->assertFalse($client->flush());
        $this->assertSame(1, $client->stats()['queued']);
        // Backing off: the next flush waits instead of sending.
        $this->assertFalse($client->flush());
        $this->assertCount(1, $this->transport->requests);
        // Forced (as at shutdown), it goes.
        $this->assertTrue($client->flush(null, true));
        $this->assertCount(2, $this->transport->requests);
        $this->assertSame('kept', $this->transport->requests[1]['body']['logs'][0]['message']);
        $this->assertSame(['queued' => 0, 'sent' => 1, 'dropped' => 0, 'failed' => 0, 'repeated' => 0], $client->stats());
        $this->assertSame(1, substr_count($this->errorLog(), 'Fixroom answered 503: busy'));
    }

    public function testHonoursRetryAfter(): void
    {
        $this->expectWarnings();
        $client = $this->client();
        $this->transport->answer(new Response(429, '{}', ['retry-after' => '1']));
        $client->info('later');
        $client->flush();
        usleep(300_000);
        $this->assertFalse($client->flush(), 'still inside Retry-After');
        usleep(800_000);
        $this->assertTrue($client->flush());
        $this->assertCount(2, $this->transport->requests);
    }

    public function testUnreachableKeepsTheBatchAndWarnsOnce(): void
    {
        $this->expectWarnings();
        $client = $this->client();
        $this->transport->answer(Response::unreachable('Connection refused'), Response::unreachable('Connection refused'));
        $client->info('a');
        $client->flush();
        $client->flush(null, true);
        $this->assertSame(1, $client->stats()['queued']);
        $this->assertSame(1, substr_count($this->errorLog(), 'Fixroom is unreachable: Connection refused'));
        $this->assertSame('Fixroom is unreachable: Connection refused', $client->lastError());
    }

    public function testARefusedBatchIsDropped(): void
    {
        $this->expectWarnings();
        $client = $this->client();
        $this->transport->answer(new Response(401, '{"error":"Unknown key."}'));
        $client->info('a');
        $client->info('b');
        $this->assertTrue($client->flush());
        $this->assertSame(2, $client->stats()['failed']);
        $this->assertStringContainsString('Fixroom refused 2 record(s) (401): Unknown key.', $this->errorLog());
    }

    public function testCountsWhatFixroomDropped(): void
    {
        $client = $this->client();
        $this->transport->answer(new Response(200, '{"accepted":1,"dropped":2}'));
        $client->info('a');
        $client->info('b');
        $client->info('c');
        $client->flush();
        $this->assertSame(1, $client->stats()['sent']);
        $this->assertSame(2, $client->stats()['dropped']);
    }

    public function testSplitsBodiesOverOneMegabyte(): void
    {
        $client = $this->client(['max_batch_size' => 100]);
        $big = str_repeat('x', 8000);
        for ($i = 0; $i < 200; $i++) {
            $client->info('r' . $i, ['a' => $big, 'b' => $big, 'c' => $big]);
        }
        $client->flush();
        $this->assertGreaterThan(2, count($this->transport->requests));
        foreach ($this->transport->requests as $request) {
            $this->assertLessThanOrEqual(1_000_000, strlen($request['raw']));
        }
        $this->assertCount(200, $this->transport->logs());
    }

    public function testBeforeSendChangesOrDropsRecords(): void
    {
        $client = $this->client(['before_send' => static function (array $record): ?array {
            if ($record['message'] === 'drop me') {
                return null;
            }
            $record['attributes']['redacted'] = true;
            return $record;
        }]);
        $client->info('drop me');
        $client->info('keep me');
        $client->flush();
        $logs = $this->transport->logs();
        $this->assertCount(1, $logs);
        $this->assertTrue($logs[0]['attributes']['redacted']);
    }

    public function testABeforeSendThatThrowsSendsTheRecordUnchanged(): void
    {
        $client = $this->client(['before_send' => static fn () => throw new \RuntimeException('oops')]);
        $client->info('still sent');
        $client->flush();
        $this->assertCount(1, $this->transport->logs());
    }

    public function testDisabledClientIsANoOp(): void
    {
        $client = $this->client(['enabled' => false]);
        $client->info('nothing');
        $this->assertFalse($client->isEnabled());
        $this->assertTrue($client->flush());
        $this->assertSame([], $this->transport->requests);
        $this->assertSame('', $this->errorLog(), 'enabled: false does not warn');
        $this->assertFalse($client->feedback('hello')->ok);
    }

    public function testMissingKeyDisablesWithOneWarning(): void
    {
        $this->expectWarnings();
        $client = new Client(['host' => 'https://fixroom.test', 'capture_errors' => false]);
        $client->info('nothing');
        $this->assertFalse($client->isEnabled());
        $this->assertStringContainsString('[fixroom] `key` and `host` are required; the SDK is disabled.', $this->errorLog());
    }

    public function testFeedbackSendsTheQueueFirst(): void
    {
        $client = $this->client();
        $client->setUser(['id' => 'u_9', 'email' => 'ana@example.com']);
        $client->info('right before');
        $this->transport->answer(new Response(200, '{"accepted":1}'), new Response(201, '{"id":"tk_1"}'));
        $result = Fixroom::feedback('  The invoice page shows the wrong total ', 'Wrong total', 'ana@example.com', 'Ana');
        $this->assertTrue($result->ok);
        $this->assertSame('tk_1', $result->id);
        $this->assertCount(2, $this->transport->requests);
        $this->assertStringEndsWith('/api/sdk/v1/logs', $this->transport->requests[0]['url']);
        $feedback = $this->transport->requests[1];
        $this->assertSame('https://fixroom.test/api/sdk/v1/feedback', $feedback['url']);
        $this->assertSame('Bearer fxk_test', $feedback['headers']['Authorization']);
        $this->assertSame('The invoice page shows the wrong total', $feedback['body']['message']);
        $this->assertSame('Wrong total', $feedback['body']['subject']);
        $this->assertSame('ana@example.com', $feedback['body']['email']);
        $this->assertSame('Ana', $feedback['body']['name']);
        $this->assertSame(['user.id' => 'u_9', 'user.email' => 'ana@example.com'], $feedback['body']['user']);
        $this->assertSame('billing', $feedback['body']['resource']['service.name']);
        $this->assertSame('fixroom-php', $feedback['body']['sdk']['name']);
    }

    public function testFeedbackErrors(): void
    {
        $client = $this->client();
        $this->assertSame('Feedback needs a message.', $client->feedback('  ')->error);
        $this->transport->answer(new Response(403, '{"error":"This project does not accept in-app feedback."}'));
        $refused = $client->feedback('hi');
        $this->assertFalse($refused->ok);
        $this->assertSame(403, $refused->status);
        $this->assertSame('This project does not accept in-app feedback.', $refused->error);
        $this->transport->answer(Response::unreachable('timeout'));
        $this->assertSame('Fixroom is unreachable.', $client->feedback('hi')->error);
    }

    public function testInitAgainReplacesAndFlushesThePreviousClient(): void
    {
        $first = $this->client();
        $first->info('from the first');
        $second = $this->client(['service' => 'second']);
        $this->assertNotSame($first, $second);
        $this->assertSame($second, Fixroom::getClient());
        $this->assertSame(['from the first'], array_column($this->transport->logs(), 'message'));
        $first->info('ignored');
        Fixroom::info('to the second');
        Fixroom::shutdown();
        $this->assertSame(['from the first', 'to the second'], array_column($this->transport->logs(), 'message'));
        $this->assertNull(Fixroom::getClient());
    }

    public function testPsr3LoggerInterpolatesAndLiftsTheException(): void
    {
        $client = $this->client();
        $logger = new Psr3Logger(Fixroom::child(['module' => 'psr']));
        $this->assertInstanceOf(\Psr\Log\LoggerInterface::class, $logger);
        $logger->warning('user {id} paid {amount}', ['id' => 7, 'amount' => 1.5]);
        $logger->critical('failed', ['exception' => new \RuntimeException('down')]);
        $logger->log(\Psr\Log\LogLevel::NOTICE, 'notice');
        $client->flush();
        $logs = $this->transport->logs();
        $this->assertSame('user 7 paid 1.5', $logs[0]['message']);
        $this->assertSame('warn', $logs[0]['level']);
        $this->assertSame(['module' => 'psr', 'id' => 7, 'amount' => 1.5], $logs[0]['attributes']);
        $this->assertSame('fatal', $logs[1]['level']);
        $this->assertSame('RuntimeException', $logs[1]['exception']['type']);
        $this->assertSame('info', $logs[2]['level']);
    }
}
