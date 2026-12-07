# fixroom/sdk

Send logs and errors from PHP apps to a Fixroom project, the way you would
with Sentry or PostHog. Plain PHP, Monolog 2 and 3, and Laravel 10, 11 and
12. No dependencies beyond ext-json and ext-curl.

```php
use Fixroom\Fixroom;

Fixroom::init([
    'key' => getenv('FIXROOM_KEY'),          // fxk_…, from Project → Logs Monitoring → Fixroom SDK
    'host' => 'https://fixroom.example.com',
    'service' => 'checkout-api',
    'release' => getenv('GIT_SHA'),
]);

Fixroom::info('order placed', ['order.id' => 42]);
Fixroom::error('payment failed', ['exception' => $e]); // a Throwable among the attributes becomes the exception
Fixroom::captureException($e, ['order.id' => 42]);     // with its trace and previous exceptions

$log = Fixroom::child(['module' => 'billing']);         // bound attributes; fine before init()
$log->warning('slow query', ['ms' => 1200]);

Fixroom::setUser(['id' => $user->id, 'email' => $user->email]); // on every record from now on; null on sign-out
Fixroom::setAttributes(['tenant' => 'acme']);                     // likewise; a null value removes one
```

## What it does

- Keeps records in memory and posts them as plain JSON to
  `<host>/api/sdk/v1/logs`: when 50 are waiting, when you call
  `Fixroom::flush()`, and when the script ends.
- Sends at the end of a request without making the visitor wait: the last
  batch goes from a shutdown function that runs after your own, and after
  `fastcgi_finish_request()` under PHP-FPM.
- Uses short timeouts (connect 2 s, request 5 s) and never throws into your
  app. A failure is written once to PHP's error log (`error_log()`), never to
  your logger.
- Reports uncaught exceptions and fatal errors, out-of-memory included
  (`capture_errors`, default on). PHP's own behaviour is kept: an exception
  handler you set earlier still runs, and without one PHP prints the error
  and exits 255. Warnings and notices only when asked (`capture_warnings`).
- Sends the same error once a minute (`dedupe`). Repeats are counted and sent
  as one record with `log.repeated` when the minute ends, so an error in a
  loop cannot use up the key's rate limit. The same Throwable is reported
  once, however many layers catch it: your `catch`, Laravel's handler and the
  log channel together send one record.
- Never fails on what you log: cycles, resources, objects whose
  `jsonSerialize()` throws and invalid UTF-8 are all turned into JSON safely.
  Strings stop at 8192 characters, nesting at 5 levels, 50 keys per level.

Every record carries the resource: `service.name`, `deployment.environment`,
`service.version`, `process.runtime.name` (`php`), `process.runtime.version`,
`process.pid`, `host.name` and `php.sapi`.

## Options

| Option | Default | |
| --- | --- | --- |
| `key` | required | The project's SDK key (`fxk_…`). |
| `host` | required | Fixroom's URL. |
| `service` | key name | `service.name` for grouping. |
| `environment` | key's environment | `deployment.environment`. |
| `release` | | `service.version`. |
| `resource` | | More resource attributes, sent once per batch. |
| `attributes` | | Attributes on every record. |
| `min_level` | `debug` | `trace`, `debug`, `info`, `warn`, `error`, `fatal`. |
| `capture_errors` | `true` | Uncaught exceptions and fatal errors. |
| `capture_warnings` | `false` | PHP warnings and notices (deprecations never). |
| `max_batch_size` | `50` | A batch is sent as soon as this many records wait. |
| `max_queue_size` | `1000` | Records kept while Fixroom is unreachable; the oldest are dropped past it. |
| `flush_interval` | `2` in CLI, off on the web | Seconds a record may wait before the next one logged sends the batch. |
| `dedupe` | `true` | `false`, or the window in seconds (default 60), for `error` and `fatal` records. |
| `before_send` | | `fn (array $record): ?array`, to redact or drop (return `null`). |
| `enabled` | `true` | `false` makes every call a no-op. |
| `debug` | `false` | Write what the SDK does to PHP's error log. |
| `transport` | `CurlTransport` | Any `Fixroom\Transport\Transport`, e.g. in tests. |

Without `key` and `host` the SDK does nothing and says so once.
`warning`, `notice`, `critical`, `alert` and `emergency` work as level names
too: they map onto `warn`, `info` and `fatal`.

## Monolog

```php
use Fixroom\Monolog\FixroomHandler;

$log = new \Monolog\Logger('app');
$log->pushHandler(new FixroomHandler());                 // through the client Fixroom::init() made
$log->pushHandler(new FixroomHandler(null, 'warning'));    // or from a level up
```

Monolog 2 and 3. DEBUG is `debug`, INFO and NOTICE `info`, WARNING `warn`,
ERROR `error`, CRITICAL, ALERT and EMERGENCY `fatal`. The context's
`exception` becomes the record's exception; the rest of the context and
`extra` become attributes, and the channel `log.logger`.

Where a library wants a PSR-3 logger (with psr/log installed):
`new \Fixroom\Psr3Logger()`, or `new \Fixroom\Psr3Logger(Fixroom::child([...]))`.
It fills in `{placeholders}` from the context.

## Laravel

Laravel discovers the package: once it is installed (see Install), add the key
to `.env`.

```dotenv
FIXROOM_KEY=fxk_…
FIXROOM_HOST=https://fixroom.example.com
FIXROOM_SERVICE=shop        # optional: APP_NAME otherwise
FIXROOM_RELEASE=4f2c9e1     # optional
```

`FIXROOM_ENVIRONMENT` defaults to `APP_ENV`. `php artisan vendor:publish
--tag=fixroom-config` copies `config/fixroom.php` for the other options. The
`Fixroom` facade, `Fixroom\Fixroom::*` and an injected `Fixroom\Client` are
the same client.

Then check it:

```sh
php artisan fixroom:test
```

It sends a test record and a test exception and says whether Fixroom took
them, or what it answered.

### Logs

Add a channel to `config/logging.php`:

```php
'channels' => [
    'fixroom' => [
        'driver' => 'fixroom',
        'level' => env('LOG_LEVEL', 'debug'),
    ],
    // …
],
```

and put it in the stack, so everything you log also goes to Fixroom:
`LOG_STACK=single,fixroom` in `.env` (Laravel 11 and 12), or
`'channels' => ['single', 'fixroom']` in the `stack` channel (Laravel 10).
`Log::withContext()` and the record's context become attributes.

### Exceptions

Laravel catches exceptions before PHP sees them, so tell its handler.
Laravel 11 and 12, in `bootstrap/app.php`:

```php
->withExceptions(function (Exceptions $exceptions) {
    \Fixroom\Laravel\Integration::handles($exceptions);
})
```

Laravel 10, in `App\Exceptions\Handler::register()`:

```php
\Fixroom\Laravel\Integration::handles($this);
```

Both add a reportable callback, so `$dontReport` still applies and Laravel
still logs the exception as before. With the `fixroom` log channel as well,
the exception is sent once.

### Requests

Each request on the `web` and `api` middleware groups is logged when it
finishes: `GET /orders/{order} 200`, with `http.request.method`, `url.path`
(never the query string), `http.route`, `http.response.status_code` and
`http.server.request.duration_ms`; 5xx as `error`, 4xx as `warn`, the rest as
`info`. Every record logged during the request carries its `request.id`: the
caller's `X-Request-ID` when it is a sensible one, otherwise a new one,
answered in the same header. `FIXROOM_LOG_REQUESTS=false` turns this off;
`ignore_paths` in the config leaves out health checks (`up`, `health` by
default). To log a route outside those groups, add
`Fixroom\Laravel\Http\Middleware\LogRequests` to it.

The signed-in user is added to records (`user.id`, `user.email`,
`user.name`) when Laravel authenticates them.

### Queues

Records logged in a job carry `queue.job`, `queue.name` and
`queue.connection`, and are sent when the job finishes. A job that fails for
good is reported with its exception and those attributes.

### Tests

Turn the SDK off in `phpunit.xml`, so test runs send nothing and leave PHP's
error handlers alone:

```xml
<env name="FIXROOM_ENABLED" value="false"/>
```

## Feedback

Let users report a problem from inside the app, and it arrives in Fixroom as a
ticket linked to your logs:

```php
$result = Fixroom::feedback($request->input('message'), subject: 'Wrong total', email: $user->email, name: $user->name);
if (!$result->ok) {
    return back()->withErrors($result->error);
}
```

What is queued is sent first, so the ticket finds the latest logs, and the
user from `setUser()` goes with it. It never throws: `$result->ok` and
`$result->id`, or `$result->status` and `$result->error`. The project must
accept in-app feedback first (Project Settings → Tickets Room → In-app
feedback), and each key may open 30 tickets an hour; past that, the answer is
429.

## Long-running workers

Queue workers, Octane, RoadRunner, Swoole and daemons keep one process for
many jobs or requests. The Laravel integration flushes after each request
and job. Elsewhere, call `Fixroom::flush()` where a unit of work ends; in a
CLI process a record that has waited 2 s (`flush_interval`) is also sent with
the next record logged.

A batch Fixroom could not take (unreachable, 429, 5xx) is kept for the next
flush, within `max_queue_size`, and the next attempt waits 1 s, doubling to
60 s, or what `Retry-After` says. A 400, 401 or 413 would get the same answer
again, so that batch is dropped. Under PHP-FPM a process lives for one
request: what could not be sent by its end is dropped.

`Fixroom::shutdown()` sends what is left and stops the client.

## Keys

A key belongs to one Fixroom project, and it alone decides where records are
stored. It can only add logs to that project, under its rate limit. Rotate it
from the project's Logs Monitoring tab if it leaks; the old key stops at
once. Use a separate key per service: each has its own rate limit and shows
as its own service.

## Install

From Packagist:

```sh
composer require fixroom/sdk
```

Or from your own Fixroom host, which serves the SDK it was built with from
its own Composer repository at `<FIXROOM_PUBLIC_URL>/sdk/composer` (the
project's Logs Monitoring tab → Setup guide shows the commands with the
address filled in):

```sh
composer config repositories.fixroom composer https://fixroom.example.com/sdk/composer
composer require fixroom/sdk
```

PHP 8.1 or newer, with ext-json and ext-curl. Without ext-curl (installed
with `--ignore-platform-req=ext-curl`) the SDK falls back to PHP's HTTP
streams.

### Releasing a version

`version` in `composer.json` and `Client::SDK_VERSION` must match (a test
checks). Bump both, then push a `v<version>` tag: the release workflow
tests the package and checks the tag, and Packagist picks the tag up from
GitHub. A version never changes once released. `composer install &&
composer test` runs the tests.

## Wire format

The SDK posts the body every Fixroom SDK posts ([PROTOCOL.md](PROTOCOL.md)):

```sh
curl -X POST https://fixroom.example.com/api/sdk/v1/logs \
  -H 'Authorization: Bearer fxk_…' -H 'Content-Type: application/json' \
  -d '{"sdk":{"name":"fixroom-php","version":"0.1.1"},"resource":{"service.name":"worker"},"logs":[{"timestamp":1760000000123,"level":"error","message":"RuntimeException: timeout","event":"exception","exception":{"type":"RuntimeException","message":"timeout","stacktrace":"/app/src/Sync.php(41)\n#0 …"}}]}'
```

A stack trace starts with where the exception was thrown, `file(line)`,
then PHP's own `#0 file(line): call` frames, then each previous exception as
`Caused by: Type: message` with its own trace.
