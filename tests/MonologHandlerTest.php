<?php

declare(strict_types=1);

namespace Fixroom\Tests;

use Fixroom\Fixroom;
use Fixroom\Monolog\FixroomHandler;
use Fixroom\Tests\Support\MemoryTransport;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

final class MonologHandlerTest extends TestCase
{
    private MemoryTransport $transport;

    protected function setUp(): void
    {
        Fixroom::reset();
        $this->transport = new MemoryTransport();
    }

    protected function tearDown(): void
    {
        Fixroom::reset();
    }

    public function testMapsLevelsContextExtraAndChannel(): void
    {
        $logger = new Logger('billing');
        $logger->pushHandler(new FixroomHandler());   // made before init: still logs afterwards
        $logger->pushProcessor(static function ($record) {
            $record['extra']['host'] = 'web-1';
            return $record;
        });
        $client = Fixroom::init(['key' => 'fxk_test', 'host' => 'https://fixroom.test', 'capture_errors' => false, 'dedupe' => false, 'transport' => $this->transport]);

        $logger->debug('d');
        $logger->info('i');
        $logger->notice('n');
        $logger->warning('w');
        $logger->error('payment failed', ['exception' => new \RuntimeException('declined'), 'order' => ['id' => 7]]);
        $logger->critical('c');
        $logger->alert('a');
        $logger->emergency('em');
        $client->flush();

        $logs = $this->transport->logs();
        $this->assertSame(['debug', 'info', 'info', 'warn', 'error', 'fatal', 'fatal', 'fatal'], array_column($logs, 'level'));
        $error = $logs[4];
        $this->assertSame('payment failed', $error['message']);
        $this->assertSame('RuntimeException', $error['exception']['type']);
        $this->assertSame('declined', $error['exception']['message']);
        $this->assertSame(['host' => 'web-1', 'order' => ['id' => 7], 'log.logger' => 'billing'], $error['attributes']);
        $this->assertIsInt($error['timestamp']);
        $this->assertEqualsWithDelta(\Fixroom\Client::now(), $error['timestamp'], 5000);
    }

    public function testRespectsTheHandlersLevel(): void
    {
        $client = Fixroom::init(['key' => 'fxk_test', 'host' => 'https://fixroom.test', 'capture_errors' => false, 'transport' => $this->transport]);
        $logger = new Logger('app', [new FixroomHandler($client, Logger::toMonologLevel('warning'))]);
        $logger->info('skipped');
        $logger->warning('kept');
        $client->flush();
        $this->assertSame(['kept'], array_column($this->transport->logs(), 'message'));
    }

    public function testAnExceptionAlreadyCapturedIsNotSentAgain(): void
    {
        $client = Fixroom::init(['key' => 'fxk_test', 'host' => 'https://fixroom.test', 'capture_errors' => false, 'transport' => $this->transport]);
        $logger = new Logger('app', [new FixroomHandler($client)]);
        $error = new \RuntimeException('once');
        Fixroom::captureException($error);
        $logger->error($error->getMessage(), ['exception' => $error]);
        $client->flush();
        $this->assertCount(1, $this->transport->logs());
    }
}
