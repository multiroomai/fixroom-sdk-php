<?php

declare(strict_types=1);

namespace Fixroom\Laravel;

use Fixroom\Client;
use Fixroom\Fixroom;
use Fixroom\Laravel\Console\TestCommand;
use Fixroom\Laravel\Http\Middleware\LogRequests;
use Fixroom\Monolog\FixroomHandler;
use Fixroom\Transport\Transport;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\Logout;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Support\ServiceProvider;

/**
 * Fixroom for Laravel 10, 11 and 12, auto-discovered.
 *
 * - Starts the client from `config/fixroom.php` (FIXROOM_KEY, FIXROOM_HOST, …)
 *   and binds it, so `Fixroom\Fixroom::*`, the `Fixroom` facade and injected
 *   `Fixroom\Client` are one client.
 * - Adds the `fixroom` log driver for config/logging.php.
 * - Logs each request on the `web` and `api` groups (`log_requests`).
 * - Adds the signed-in user to records, sends what is queued when a request
 *   or a queued job ends, and reports a failed job's exception.
 *
 * Reporting exceptions is one line in bootstrap/app.php (see `Integration`).
 */
class FixroomServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/fixroom.php', 'fixroom');
        $this->app->singleton(Client::class, static fn (Application $app): Client => self::makeClient($app));
        $this->app->alias(Client::class, 'fixroom');
        $this->callAfterResolving('log', static function ($log): void {
            // LogManager binds the callback to itself, so it must not be static
            // and must name this class in full.
            $log->extend('fixroom', function ($app, array $config) {
                return FixroomServiceProvider::createLogger($app, $config);
            });
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../../config/fixroom.php' => $this->app->configPath('fixroom.php')], 'fixroom-config');
            $this->commands([TestCommand::class]);
        }
        // Started now, not on first use, so the static shortcuts work everywhere.
        $client = $this->app->make(Client::class);
        if (!$client->isEnabled()) {
            return;
        }
        $events = $this->app->make('events');
        $events->listen(Authenticated::class, static function (Authenticated $event) use ($client): void {
            $client->setUser(self::userOf($event->user));
        });
        $events->listen(Logout::class, static function () use ($client): void {
            $client->setUser(null);
        });

        $events->listen(JobProcessing::class, static function (JobProcessing $event) use ($client): void {
            $client->setAttributes(self::jobAttributes($event->connectionName, $event->job));
        });
        $events->listen(JobProcessed::class, static function () use ($client): void {
            $client->setAttributes(['queue.job' => null, 'queue.name' => null, 'queue.connection' => null]);
            $client->flush();
        });
        $events->listen(JobExceptionOccurred::class, static function () use ($client): void {
            $client->flush();
        });
        $events->listen(JobFailed::class, static function (JobFailed $event) use ($client): void {
            $client->captureException($event->exception, self::jobAttributes($event->connectionName, $event->job));
            $client->setAttributes(['queue.job' => null, 'queue.name' => null, 'queue.connection' => null]);
            $client->flush();
        });

        // After the response is sent (FPM) or at the end of each request (Octane).
        $this->app->terminating(static function () use ($client): void {
            $client->flush();
            $client->setUser(null);
        });

        if (self::flag($this->app['config']->get('fixroom.log_requests', true))) {
            // Through the HTTP kernel: it copies its groups onto the router when
            // it is resolved, which may come after this provider boots.
            $this->callAfterResolving(HttpKernel::class, static function ($kernel): void {
                self::addRequestLogging($kernel);
            });
        }
    }

    /** Appends LogRequests to the kernel's `web` and `api` groups, where they exist. */
    private static function addRequestLogging(mixed $kernel): void
    {
        if (!is_object($kernel) || !method_exists($kernel, 'appendMiddlewareToGroup') || !method_exists($kernel, 'getMiddlewareGroups')) {
            return;
        }
        $groups = $kernel->getMiddlewareGroups();
        foreach (['web', 'api'] as $group) {
            if (isset($groups[$group])) {
                $kernel->appendMiddlewareToGroup($group, LogRequests::class);
            }
        }
    }

    /** @internal */
    public static function makeClient(Application $app): Client
    {
        /** @var array<string, mixed> $config */
        $config = (array) $app['config']->get('fixroom', []);
        $key = (string) ($config['key'] ?? '');
        $host = (string) ($config['host'] ?? '');
        // Installed but not configured is a quiet no-op, not a warning per request.
        if (!self::flag($config['enabled'] ?? true) || $key === '' || $host === '') {
            return Fixroom::init(['enabled' => false]);
        }
        $options = [
            'key' => $key,
            'host' => $host,
            'service' => ($config['service'] ?? null) ?: $app['config']->get('app.name'),
            'environment' => ($config['environment'] ?? null) ?: $app->environment(),
            'release' => $config['release'] ?? null,
            'resource' => is_array($config['resource'] ?? null) ? $config['resource'] : [],
            'attributes' => is_array($config['attributes'] ?? null) ? $config['attributes'] : [],
            'min_level' => (string) ($config['min_level'] ?? 'debug'),
            'capture_errors' => self::flag($config['capture_errors'] ?? true),
            'capture_warnings' => self::flag($config['capture_warnings'] ?? false),
            'max_batch_size' => (int) ($config['max_batch_size'] ?? 50),
            'max_queue_size' => (int) ($config['max_queue_size'] ?? 1000),
            'dedupe' => $config['dedupe'] ?? 60,
            'debug' => self::flag($config['debug'] ?? false),
        ];
        foreach (['before_send', 'flush_interval'] as $option) {
            if (array_key_exists($option, $config)) {
                $options[$option] = $config[$option];
            }
        }
        if ($app->bound(Transport::class)) {
            $options['transport'] = $app->make(Transport::class);
        }
        return Fixroom::init($options);
    }

    /**
     * The `fixroom` log driver: a Monolog logger with Fixroom's handler.
     *
     * @internal
     * @param array<string, mixed> $config the channel's entry in config/logging.php
     */
    public static function createLogger($app, array $config): \Monolog\Logger
    {
        $level = \Monolog\Logger::toMonologLevel($config['level'] ?? 'debug');
        $handler = new FixroomHandler($app->make(Client::class), $level, (bool) ($config['bubble'] ?? true));
        // Named as Laravel names its other channels: `name`, else the environment.
        $logger = new \Monolog\Logger((string) ($config['name'] ?? $app->environment()), [$handler]);
        if (($config['replace_placeholders'] ?? false) === true) {
            $logger->pushProcessor(new \Monolog\Processor\PsrLogMessageProcessor());
        }
        return $logger;
    }

    /** @return array<string, mixed> */
    private static function userOf(mixed $user): array
    {
        if (!is_object($user)) {
            return [];
        }
        $id = method_exists($user, 'getAuthIdentifier') ? $user->getAuthIdentifier() : null;
        return array_filter([
            'id' => is_scalar($id) ? (string) $id : null,
            'email' => is_string($user->email ?? null) ? $user->email : null,
            'name' => is_string($user->name ?? null) ? $user->name : null,
        ], static fn ($value) => $value !== null);
    }

    /** @return array<string, string> */
    private static function jobAttributes(?string $connection, mixed $job): array
    {
        $attributes = [];
        try {
            if (is_object($job) && method_exists($job, 'resolveName')) {
                $attributes['queue.job'] = (string) $job->resolveName();
            }
            if (is_object($job) && method_exists($job, 'getQueue')) {
                $attributes['queue.name'] = (string) $job->getQueue();
            }
        } catch (\Throwable) {
            // A job whose payload cannot be read still runs.
        }
        if ($connection !== null && $connection !== '') {
            $attributes['queue.connection'] = $connection;
        }
        return $attributes;
    }

    private static function flag(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
    }
}
