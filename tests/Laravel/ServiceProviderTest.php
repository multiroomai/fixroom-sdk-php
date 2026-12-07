<?php

declare(strict_types=1);

namespace Fixroom\Tests\Laravel;

use Fixroom\Client;
use Fixroom\Fixroom;
use Fixroom\Laravel\Facades\Fixroom as FixroomFacade;
use Fixroom\Laravel\FixroomServiceProvider;
use Fixroom\Laravel\Integration;
use Fixroom\Tests\Support\MemoryTransport;
use Fixroom\Transport\Transport;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Log;
use Orchestra\Testbench\TestCase;

final class ServiceProviderTest extends TestCase
{
    private MemoryTransport $transport;

    protected function setUp(): void
    {
        Fixroom::reset();
        $this->transport = new MemoryTransport();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Fixroom::reset();
    }

    protected function getPackageProviders($app): array
    {
        return [FixroomServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.name', 'Shop');
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app['config']->set('fixroom.key', 'fxk_laravel');
        $app['config']->set('fixroom.host', 'https://fixroom.test');
        $app['config']->set('fixroom.release', 'abc123');
        // PHPUnit flags tests that leave global error handlers behind.
        $app['config']->set('fixroom.capture_errors', false);
        $app['config']->set('fixroom.flush_interval', null);
        $app['config']->set('logging.channels.fixroom', ['driver' => 'fixroom', 'level' => 'info']);
        $app['config']->set('queue.default', 'sync');
        $app->instance(Transport::class, $this->transport);
    }

    protected function defineRoutes($router): void
    {
        $router->middleware('web')->get('/orders/{order}', static function (string $order) {
            Fixroom::info('loading order', ['order.id' => $order]);
            return 'order ' . $order;
        });
        $router->middleware('web')->get('/missing', static fn () => abort(404));
        $router->middleware('web')->get('/boom', static fn () => throw new \RuntimeException('controller broke'));
        $router->middleware('web')->get('/up', static fn () => 'ok');
        $router->middleware('api')->post('/api/ping', static fn () => ['pong' => true]);
    }

    public function testTheClientIsConfiguredFromConfigAndShared(): void
    {
        $client = $this->app->make(Client::class);
        $this->assertTrue($client->isEnabled());
        $this->assertSame($client, Fixroom::getClient());
        $this->assertSame($client, $this->app->make('fixroom'));
        $resource = $client->getResource();
        $this->assertSame('Shop', $resource['service.name']);
        $this->assertSame('testing', $resource['deployment.environment']);
        $this->assertSame('abc123', $resource['service.version']);

        FixroomFacade::info('via the facade');
        FixroomFacade::flush();
        $this->assertSame('https://fixroom.test/api/sdk/v1/logs', $this->transport->requests[0]['url']);
        $this->assertSame('Bearer fxk_laravel', $this->transport->requests[0]['headers']['Authorization']);
        $this->assertSame(['via the facade'], array_column($this->transport->logs(), 'message'));
    }

    public function testTheLogDriverSendsRecordsThroughMonolog(): void
    {
        $error = new \RuntimeException('card declined');
        Log::channel('fixroom')->debug('below the channel level');
        Log::channel('fixroom')->warning('slow query', ['ms' => 1200]);
        Log::channel('fixroom')->error('payment failed', ['exception' => $error, 'order' => 7]);
        // Reported already: the reportable callback and the log channel send it once.
        Fixroom::captureException($error);
        Fixroom::flush();
        $logs = $this->transport->logs();
        $this->assertSame(['slow query', 'payment failed'], array_column($logs, 'message'));
        $this->assertSame('warn', $logs[0]['level']);
        $this->assertSame(1200, $logs[0]['attributes']['ms']);
        $this->assertSame('RuntimeException', $logs[1]['exception']['type']);
        $this->assertSame(7, $logs[1]['attributes']['order']);
        $this->assertSame('testing', $logs[1]['attributes']['log.logger']);
    }

    public function testTheMiddlewareLogsEachRequestAndTagsItsRecords(): void
    {
        $response = $this->get('/orders/42', ['X-Request-ID' => 'req-abc.1']);
        $response->assertOk();
        $response->assertHeader('X-Request-ID', 'req-abc.1');

        // Sent when the request terminated, without a flush by hand.
        $logs = $this->transport->logs();
        $this->assertCount(2, $logs);
        [$inside, $request] = $logs;
        $this->assertSame('loading order', $inside['message']);
        $this->assertSame('req-abc.1', $inside['attributes']['request.id']);

        $this->assertSame('GET /orders/{order} 200', $request['message']);
        $this->assertSame('info', $request['level']);
        $this->assertSame('http.request', $request['event']);
        $attributes = $request['attributes'];
        $this->assertSame('req-abc.1', $attributes['request.id']);
        $this->assertSame('GET', $attributes['http.request.method']);
        $this->assertSame('/orders/42', $attributes['url.path']);
        $this->assertSame('/orders/{order}', $attributes['http.route']);
        $this->assertSame(200, $attributes['http.response.status_code']);
        $this->assertIsNumeric($attributes['http.server.request.duration_ms']);

        // The id does not leak past the request.
        Fixroom::info('after the request');
        Fixroom::flush();
        $this->assertArrayNotHasKey('attributes', $this->transport->logs()[2]);
    }

    public function testRequestLevelsIgnoredPathsAndGeneratedIds(): void
    {
        $this->get('/missing?token=secret')->assertNotFound();
        $this->get('/up')->assertOk();
        $this->postJson('/api/ping', [], ['X-Request-ID' => 'not a sensible id!'])->assertOk();
        $logs = $this->transport->logs();
        $this->assertCount(2, $logs);
        $this->assertSame('GET /missing 404', $logs[0]['message']);
        $this->assertSame('warn', $logs[0]['level']);
        $this->assertSame('/missing', $logs[0]['attributes']['url.path']);
        $this->assertSame('POST /api/ping 200', $logs[1]['message']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $logs[1]['attributes']['request.id']);
    }

    public function testExceptionsReachFixroomThroughTheReportableHelper(): void
    {
        Integration::handles($this->app->make(ExceptionHandler::class));
        $this->get('/boom')->assertStatus(500);
        $logs = $this->transport->logs();
        $exceptions = array_values(array_filter($logs, static fn ($r) => ($r['event'] ?? null) === 'exception'));
        $requests = array_values(array_filter($logs, static fn ($r) => ($r['event'] ?? null) === 'http.request'));
        $this->assertCount(1, $exceptions);
        $this->assertSame('RuntimeException: controller broke', $exceptions[0]['message']);
        $this->assertSame('error', $exceptions[0]['level']);
        $this->assertCount(1, $requests);
        $this->assertSame('GET /boom 500', $requests[0]['message']);
        $this->assertSame('error', $requests[0]['level']);
    }

    public function testTheSignedInUserIsOnRecords(): void
    {
        event(new Authenticated('web', new GenericUser(['id' => 5, 'email' => 'ana@example.com', 'name' => 'Ana', 'password' => 'x'])));
        Fixroom::info('as ana');
        Fixroom::flush();
        $this->assertSame(['user.id' => '5', 'user.email' => 'ana@example.com', 'user.name' => 'Ana'], $this->transport->logs()[0]['attributes']);
    }

    public function testQueuedJobsAreTaggedAndFlushed(): void
    {
        dispatch(static function (): void {
            Fixroom::info('inside the job');
        });
        // JobProcessed flushed it.
        $logs = $this->transport->logs();
        $this->assertSame(['inside the job'], array_column($logs, 'message'));
        $this->assertStringStartsWith('Closure', $logs[0]['attributes']['queue.job']);
        $this->assertSame('sync', $logs[0]['attributes']['queue.connection']);
    }

    public function testAFailedJobIsReportedWithItsName(): void
    {
        $job = new SyncJob($this->app, (string) json_encode(['displayName' => 'App\\Jobs\\SendInvoice', 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'data' => []]), 'sync', 'default');
        $error = new \RuntimeException('job broke');
        event(new JobFailed('sync', $job, $error));
        // Laravel's worker reports it afterwards too: not sent twice.
        Fixroom::captureException($error);
        Fixroom::flush();
        $logs = $this->transport->logs();
        $this->assertCount(1, $logs);
        $this->assertSame('RuntimeException: job broke', $logs[0]['message']);
        $this->assertSame('App\\Jobs\\SendInvoice', $logs[0]['attributes']['queue.job']);
        $this->assertSame('sync', $logs[0]['attributes']['queue.name']);
    }

    public function testTheTestCommandReportsWhatFixroomAccepted(): void
    {
        $this->artisan('fixroom:test')
            ->expectsOutputToContain('Fixroom accepted 2 record(s)')
            ->assertExitCode(0);
        $logs = $this->transport->logs();
        $this->assertSame(['Fixroom test record from php artisan fixroom:test', 'RuntimeException: Fixroom test exception from php artisan fixroom:test'], array_column($logs, 'message'));
    }

    public function testTheTestCommandSaysWhenFixroomRefuses(): void
    {
        $this->transport->answer(new \Fixroom\Transport\Response(401, '{"error":"Unknown key."}'));
        if (method_exists($this, 'expectErrorLog')) {
            $this->expectErrorLog();
        }
        $this->artisan('fixroom:test')
            ->expectsOutputToContain('Fixroom did not accept them: Fixroom refused 2 record(s) (401): Unknown key.')
            ->assertExitCode(1);
    }

    public function testWithoutAKeyEverythingIsAQuietNoOp(): void
    {
        $this->app['config']->set('fixroom.key', null);
        $this->app->forgetInstance(Client::class);
        $client = $this->app->make(Client::class);
        $this->assertFalse($client->isEnabled());
        Fixroom::error('nothing');
        Log::channel('fixroom')->error('nothing either');
        $this->assertSame([], $this->transport->requests);
        $this->artisan('fixroom:test')->assertExitCode(1);
    }
}
