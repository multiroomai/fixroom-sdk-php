<?php

declare(strict_types=1);

namespace Fixroom;

use Fixroom\Transport\CurlTransport;
use Fixroom\Transport\Response;
use Fixroom\Transport\StreamTransport;
use Fixroom\Transport\Transport;

/**
 * Sends a PHP app's records to one Fixroom project.
 *
 * PHP has no background thread, and under PHP-FPM a process lives for one
 * request. So records wait in memory and are sent synchronously: when
 * `max_batch_size` records wait, on `flush()`, and at the end of the request
 * (a shutdown function that runs after the app's own, and after
 * `fastcgi_finish_request()` so the visitor does not wait). Timeouts are
 * short (connect 2 s, request 5 s) and failures never reach the app: one
 * warning goes to `error_log()`, never to the app's logger, which may be the
 * one sending here.
 *
 * In a long-running worker (Laravel queue workers, Octane, RoadRunner,
 * Swoole) a batch that could not be sent is kept for the next flush, within
 * `max_queue_size`, and the next attempt waits out the backoff (1 s doubling
 * to 60 s, or `Retry-After`). At the end of an FPM request, whatever could not
 * be sent is dropped with the process's memory.
 */
final class Client extends Logger
{
    public const SDK_NAME = 'fixroom-php';
    public const SDK_VERSION = '0.1.1';

    private const REQUEST_TIMEOUT = 5.0;
    private const EXIT_FLUSH_TIMEOUT = 2.0;
    private const MAX_BACKOFF = 60.0;
    private const DEDUPE_WINDOW = 60.0;
    /** Distinct errors tracked for dedupe; past it the oldest is reported and forgotten. */
    private const MAX_REPEAT_KEYS = 200;
    /** The API refuses a body over 1 MB, or with more than 1000 records. */
    private const MAX_BODY_BYTES = 1_000_000;
    private const MAX_RECORDS_PER_BODY = 1000;
    private const FATAL_ERRORS = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR;
    /** Kept free until shutdown, so a fatal "out of memory" can still be reported. */
    private const RESERVED_MEMORY = 32 * 1024;

    /** @var \WeakMap<\Throwable, true>|null Throwables already reported, process-wide. */
    private static ?\WeakMap $reported = null;

    private readonly bool $enabled;
    private readonly string $key;
    private readonly string $endpoint;
    private readonly int $minRank;
    private readonly bool $captureErrors;
    private readonly bool $captureWarnings;
    private readonly int $maxBatchSize;
    private readonly int $maxQueueSize;
    private readonly ?float $flushInterval;
    private readonly float $dedupeWindow;
    /** @var (callable(array<string, mixed>): (array<string, mixed>|null|false))|null */
    private $beforeSend;
    private readonly bool $debug;
    private readonly Transport $transport;
    /** @var array<string, mixed> */
    private readonly array $resource;

    /** @var list<array<string, mixed>> */
    private array $queue = [];
    private ?float $firstQueuedAt = null;
    private float $backoff = 0.0;
    private float $retryAt = 0.0;
    private bool $sending = false;
    private bool $stopped = false;
    /** @var array{sent: int, dropped: int, failed: int, repeated: int} */
    private array $counters = ['sent' => 0, 'dropped' => 0, 'failed' => 0, 'repeated' => 0];
    private ?string $lastError = null;
    /** @var array<string, true> */
    private array $warned = [];
    /** @var array<string, mixed> `attributes` from the options, then `setAttributes()`. Already normalized. */
    private array $context;
    /** @var array<string, mixed> */
    private array $user = [];
    /** @var array<string, array{until: float, count: int, record: array<string, mixed>}> */
    private array $repeats = [];
    /** @var array<string, true> "file(line)\0message" of recent exceptions, so a fatal error reported elsewhere is not sent twice. */
    private array $recentExceptions = [];

    /** @var callable|null */
    private $previousExceptionHandler = null;
    /** @var callable|null */
    private $previousErrorHandler = null;
    private bool $uncaughtSeen = false;
    private bool $inErrorHandler = false;
    private ?string $reservedMemory = null;

    /**
     * @param array<string, mixed> $options see `Fixroom::init()`
     */
    public function __construct(array $options = [])
    {
        // Options attributes live in the context rather than in `bound`, so
        // loggers made before init and crash reports carry them too.
        parent::__construct(fn (): Client => $this, []);
        $key = is_string($options['key'] ?? null) ? trim($options['key']) : '';
        $host = is_string($options['host'] ?? null) ? rtrim(trim($options['host']), '/') : '';
        $wanted = ($options['enabled'] ?? true) !== false;
        $this->enabled = $wanted && $key !== '' && $host !== '';
        $this->key = $key;
        $this->endpoint = $host . '/api/sdk/v1/logs';
        $this->minRank = Level::rank(is_string($options['min_level'] ?? null) ? $options['min_level'] : Level::DEBUG);
        $this->captureErrors = ($options['capture_errors'] ?? true) !== false;
        $this->captureWarnings = ($options['capture_warnings'] ?? false) === true;
        $this->maxBatchSize = max(1, min(self::MAX_RECORDS_PER_BODY, (int) ($options['max_batch_size'] ?? 50)));
        $this->maxQueueSize = max(1, (int) ($options['max_queue_size'] ?? 1000));
        $this->flushInterval = self::flushIntervalFrom($options);
        $this->dedupeWindow = self::dedupeWindowFrom($options['dedupe'] ?? true);
        $this->beforeSend = is_callable($options['before_send'] ?? null) ? $options['before_send'] : null;
        $this->debug = ($options['debug'] ?? false) === true;
        $transport = $options['transport'] ?? null;
        $this->transport = $transport instanceof Transport ? $transport : (function_exists('curl_init') ? new CurlTransport() : new StreamTransport());
        $attributes = Serializer::normalize(is_array($options['attributes'] ?? null) ? $options['attributes'] : []);
        $this->context = is_array($attributes) ? $attributes : [];
        $this->resource = self::resourceFrom($options);
        if ($wanted && !$this->enabled) {
            $this->warnOnce('config', '`key` and `host` are required; the SDK is disabled.');
        }
        if ($this->enabled) {
            $this->install();
        }
    }

    // ── public API ─────────────────────────────────────────────────────────

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Who is using the app, on every record from now on (`user.id`,
     * `user.email`, `user.name` for `username` or `name`, `user.<key>` for
     * anything else); `null` after they sign out. Keep it to what you need to
     * find their errors: these are stored with the logs.
     *
     * @param array<string, mixed>|null $user
     */
    public function setUser(?array $user): void
    {
        $this->user = $user === null ? [] : self::userAttributes($user);
    }

    /**
     * Adds attributes to every record from now on, e.g. `['tenant' => 'acme']`.
     * A `null` value removes one.
     *
     * @param array<string, mixed> $attributes
     */
    public function setAttributes(array $attributes): void
    {
        foreach ($attributes as $key => $value) {
            if ($value === null) {
                unset($this->context[(string) $key]);
            } else {
                $this->context[(string) $key] = Serializer::normalize($value, 1);
            }
        }
    }

    /**
     * Sends what a user wrote as a ticket in the key's project. What is queued
     * is sent first, so the ticket finds the latest logs. The project must
     * accept in-app feedback (Project Settings → Tickets Room). Never throws.
     */
    public function feedback(string $message, ?string $subject = null, ?string $email = null, ?string $name = null): FeedbackResult
    {
        if (!$this->enabled) {
            return FeedbackResult::failed('The SDK is disabled.');
        }
        $message = trim($message);
        if ($message === '') {
            return FeedbackResult::failed('Feedback needs a message.');
        }
        try {
            $this->flush();
            $payload = ['sdk' => self::sdk(), 'message' => $message];
            foreach (['subject' => $subject, 'email' => $email, 'name' => $name] as $field => $value) {
                if ($value !== null && trim($value) !== '') {
                    $payload[$field] = trim($value);
                }
            }
            $payload['resource'] = (object) $this->resource;
            $payload['user'] = (object) $this->user;
            $response = $this->post(substr($this->endpoint, 0, -strlen('/logs')) . '/feedback', self::encode($payload), self::REQUEST_TIMEOUT);
            if ($response->status === 0) {
                $this->debugLog('Fixroom is unreachable; the feedback was not sent: ' . $response->error);
                return FeedbackResult::failed('Fixroom is unreachable.');
            }
            $answer = $response->json();
            if ($response->status >= 200 && $response->status < 300 && is_string($answer['id'] ?? null)) {
                return FeedbackResult::accepted($answer['id']);
            }
            $error = is_string($answer['error'] ?? null) ? $answer['error'] : 'Fixroom answered ' . $response->status . '.';
            return FeedbackResult::failed($error, $response->status);
        } catch (\Throwable $error) {
            $this->debugLog('feedback failed: ' . $error->getMessage());
            return FeedbackResult::failed('The feedback could not be sent.');
        }
    }

    /**
     * Sends everything queued. While Fixroom is backing off (a long-running
     * worker after a failure) it waits for the next flush instead, unless
     * `$force`. Never throws.
     *
     * @param float|null $timeout seconds for the whole flush; each request takes at most 5 s
     * @return bool whether nothing is left queued
     */
    public function flush(?float $timeout = null, bool $force = false): bool
    {
        if (!$this->enabled || $this->sending) {
            return $this->queue === [];
        }
        $this->sending = true;
        try {
            $this->reportRepeats(false);
            $this->drain($timeout === null ? null : microtime(true) + $timeout, $force);
        } catch (\Throwable $error) {
            $this->debugLog('flush failed: ' . $error->getMessage());
        } finally {
            $this->sending = false;
        }
        return $this->queue === [];
    }

    /** Flushes, then stops: later records are ignored and the error handlers only pass errors on. */
    public function shutdown(float $timeout = self::EXIT_FLUSH_TIMEOUT): bool
    {
        if ($this->stopped) {
            return $this->queue === [];
        }
        $this->reportRepeats(true);
        $empty = $this->flush($timeout, true);
        $this->stopped = true;
        return $empty;
    }

    /**
     * `repeated`: errors held back by dedupe (sent as one record per window).
     *
     * @return array{queued: int, sent: int, dropped: int, failed: int, repeated: int}
     */
    public function stats(): array
    {
        return ['queued' => count($this->queue)] + $this->counters;
    }

    /** Why the last send failed, if it did (for `php artisan fixroom:test`). */
    public function lastError(): ?string
    {
        return $this->lastError;
    }

    /** @return array<string, mixed> */
    public function getResource(): array
    {
        return $this->resource;
    }

    /**
     * @internal Called by every logger with a prepared record.
     * @param array<string, mixed> $record
     */
    public function enqueue(array $record): bool
    {
        if (!$this->enabled || $this->stopped || Level::rank((string) $record['level']) < $this->minRank) {
            return false;
        }
        // The record's own attributes win, then setAttributes(), then the user.
        $attributes = array_replace($this->user, $this->context, is_array($record['attributes'] ?? null) ? $record['attributes'] : []);
        if ($attributes !== []) {
            $record['attributes'] = $attributes;
        } else {
            unset($record['attributes']);
        }
        if (isset($record['exception']['stacktrace'], $record['exception']['message'])) {
            $this->rememberException((string) $record['exception']['stacktrace'], (string) $record['exception']['message']);
        }
        if ($this->isRepeat($record)) {
            return true;
        }
        $this->accept($record);
        return true;
    }

    /** @internal */
    public static function wasReported(\Throwable $error): bool
    {
        return isset(self::$reported[$error]);
    }

    /** @internal */
    public static function markReported(\Throwable $error): void
    {
        self::$reported ??= new \WeakMap();
        self::$reported[$error] = true;
    }

    /** @internal Milliseconds since the epoch. */
    public static function now(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    // ── queue ──────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $record */
    private function accept(array $record): void
    {
        if ($this->beforeSend !== null) {
            try {
                $changed = ($this->beforeSend)($record);
                if (!is_array($changed)) {
                    return;
                }
                $record = $changed;
            } catch (\Throwable $error) {
                $this->debugLog('before_send threw; the record is sent unchanged: ' . $error->getMessage());
            }
        }
        if ($this->queue === []) {
            $this->firstQueuedAt = microtime(true);
        }
        $this->queue[] = $record;
        if (count($this->queue) > $this->maxQueueSize) {
            $excess = count($this->queue) - $this->maxQueueSize;
            array_splice($this->queue, 0, $excess);
            $this->counters['dropped'] += $excess;
            $this->warnOnce('queue', "the queue is full ({$this->maxQueueSize}); the oldest records are being dropped.");
        }
        $now = microtime(true);
        if ($this->sending || $now < $this->retryAt) {
            return;
        }
        $overdue = $this->flushInterval !== null && $this->firstQueuedAt !== null && $now - $this->firstQueuedAt >= $this->flushInterval;
        if (count($this->queue) >= $this->maxBatchSize || $overdue) {
            $this->flush();
        }
    }

    private function drain(?float $deadline, bool $force): void
    {
        while ($this->queue !== []) {
            $now = microtime(true);
            if (!$force && $now < $this->retryAt) {
                break;
            }
            if ($deadline !== null && $now >= $deadline) {
                break;
            }
            $count = min(count($this->queue), $this->maxBatchSize);
            $body = $this->body(array_slice($this->queue, 0, $count));
            while (strlen($body) > self::MAX_BODY_BYTES && $count > 1) {
                $count = (int) ceil($count / 2);
                $body = $this->body(array_slice($this->queue, 0, $count));
            }
            if (strlen($body) > self::MAX_BODY_BYTES) {
                array_shift($this->queue);
                $this->counters['failed']++;
                $this->warnOnce('too-large', 'a record is over 1 MB once encoded; it was dropped.');
                continue;
            }
            $timeout = $deadline === null ? self::REQUEST_TIMEOUT : max(0.1, min(self::REQUEST_TIMEOUT, $deadline - $now));
            $outcome = $this->send($body, $count, $timeout);
            if ($outcome === 'retry') {
                break;
            }
            array_splice($this->queue, 0, $count);
        }
        $this->firstQueuedAt = $this->queue === [] ? null : microtime(true);
    }

    /** @return 'ok'|'retry'|'dropped' */
    private function send(string $body, int $count, float $timeout): string
    {
        $response = $this->post($this->endpoint, $body, $timeout);
        if ($response->status === 0) {
            $this->lastError = 'Fixroom is unreachable: ' . $response->error;
            $this->warnOnce('unreachable', $this->lastError . '; records are kept for the next flush while this process lives.');
            $this->backOff(null);
            return 'retry';
        }
        if ($response->status >= 200 && $response->status < 300) {
            $answer = $response->json();
            $this->counters['sent'] += is_int($answer['accepted'] ?? null) ? $answer['accepted'] : $count;
            $this->counters['dropped'] += is_int($answer['dropped'] ?? null) ? $answer['dropped'] : 0;
            $this->backoff = 0.0;
            $this->retryAt = 0.0;
            $this->lastError = null;
            return 'ok';
        }
        $detail = $response->json()['error'] ?? '';
        $detail = is_string($detail) && $detail !== '' ? ': ' . $detail : '';
        if ($response->status === 429 || $response->status >= 500) {
            $retryAfter = $response->header('retry-after');
            $this->backOff(is_numeric($retryAfter) && (float) $retryAfter > 0 ? (float) $retryAfter : null);
            $this->lastError = "Fixroom answered {$response->status}{$detail}";
            $this->warnOnce('status-' . $response->status, $this->lastError . '; records are kept for a retry.');
            return 'retry';
        }
        // 400, 401, 413: sending it again would get the same answer.
        $this->counters['failed'] += $count;
        $this->lastError = "Fixroom refused {$count} record(s) ({$response->status}){$detail}";
        $this->warnOnce('status-' . $response->status, $this->lastError);
        return 'dropped';
    }

    private function post(string $url, string $body, float $timeout): Response
    {
        $this->debugLog('POST ' . $url . ' (' . strlen($body) . ' bytes)');
        try {
            return $this->transport->post($url, $body, [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $this->key,
                'User-Agent' => self::SDK_NAME . '/' . self::SDK_VERSION,
            ], $timeout);
        } catch (\Throwable $error) {
            return Response::unreachable($error->getMessage());
        }
    }

    private function backOff(?float $seconds): void
    {
        $this->backoff = $seconds ?? min($this->backoff > 0 ? $this->backoff * 2 : 1.0, self::MAX_BACKOFF);
        $this->retryAt = microtime(true) + $this->backoff;
    }

    /** @param list<array<string, mixed>> $records */
    private function body(array $records): string
    {
        foreach ($records as $index => $record) {
            if (isset($record['attributes']) && is_array($record['attributes'])) {
                $records[$index]['attributes'] = (object) $record['attributes'];
            }
        }
        return self::encode(['sdk' => self::sdk(), 'resource' => (object) $this->resource, 'logs' => $records]);
    }

    /** @param array<string, mixed> $payload */
    private static function encode(array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        return $json === false ? '{}' : $json;
    }

    /** @return array{name: string, version: string} */
    private static function sdk(): array
    {
        return ['name' => self::SDK_NAME, 'version' => self::SDK_VERSION];
    }

    // ── dedupe ─────────────────────────────────────────────────────────────

    /**
     * What makes two errors "the same": level, exception type, message, and
     * the top stack frame (where it was thrown).
     *
     * @param array<string, mixed> $record
     */
    private static function fingerprint(array $record): string
    {
        $exception = is_array($record['exception'] ?? null) ? $record['exception'] : [];
        $frame = strtok((string) ($exception['stacktrace'] ?? ''), "\n");
        return $record['level'] . "\0" . ($exception['type'] ?? '') . "\0" . $record['message'] . "\0" . ($frame === false ? '' : $frame);
    }

    /**
     * True when the record repeats an error already sent in this window; it is
     * counted instead.
     *
     * @param array<string, mixed> $record
     */
    private function isRepeat(array $record): bool
    {
        if ($this->dedupeWindow <= 0 || Level::rank((string) $record['level']) < Level::rank(Level::ERROR)) {
            return false;
        }
        $key = self::fingerprint($record);
        $now = microtime(true);
        $seen = $this->repeats[$key] ?? null;
        if ($seen !== null && $now < $seen['until']) {
            $this->repeats[$key]['count']++;
            $this->counters['repeated']++;
            return true;
        }
        if ($seen !== null) {
            $this->reportRepeat($key);
        }
        if (count($this->repeats) >= self::MAX_REPEAT_KEYS) {
            $this->reportRepeat((string) array_key_first($this->repeats));
        }
        $this->repeats[$key] = ['until' => $now + $this->dedupeWindow, 'count' => 0, 'record' => $record];
        return false;
    }

    /** Sends one record for the repeats of each error whose window has ended (or all of them). */
    private function reportRepeats(bool $all): void
    {
        $now = microtime(true);
        foreach ($this->repeats as $key => $seen) {
            if ($all || $now >= $seen['until']) {
                $this->reportRepeat((string) $key);
            }
        }
    }

    private function reportRepeat(string $key): void
    {
        $seen = $this->repeats[$key] ?? null;
        unset($this->repeats[$key]);
        if ($seen === null || $seen['count'] === 0 || $this->stopped) {
            return;
        }
        $record = $seen['record'];
        $record['timestamp'] = self::now();
        $record['attributes'] = array_replace(is_array($record['attributes'] ?? null) ? $record['attributes'] : [], [
            'log.repeated' => $seen['count'],
            'log.repeated_window_ms' => (int) round($this->dedupeWindow * 1000),
        ]);
        $this->accept($record);
    }

    // ── hooks into the runtime ─────────────────────────────────────────────

    private function install(): void
    {
        $this->reservedMemory = str_repeat("\0", self::RESERVED_MEMORY);
        register_shutdown_function(function (): void {
            $this->reservedMemory = null;
            // Registered from inside a shutdown function, this one runs after
            // every shutdown function the app registered, so what they log
            // (Laravel's fatal error report, say) is sent too.
            register_shutdown_function(function (): void {
                $this->onShutdown();
            });
        });
        if (!$this->captureErrors) {
            return;
        }
        $this->previousExceptionHandler = set_exception_handler(function (\Throwable $error): void {
            if (!$this->stopped) {
                $this->uncaughtSeen = true;
                $this->captureException($error, ['error.source' => 'uncaught_exception'], Level::FATAL);
            }
            if ($this->previousExceptionHandler !== null) {
                ($this->previousExceptionHandler)($error);
                return;
            }
            // Nothing else handles it: PHP's own behaviour, "PHP Fatal error:
            // Uncaught …" and exit status 255. The shutdown function sends it.
            throw $error;
        });
        if ($this->captureWarnings) {
            $this->previousErrorHandler = set_error_handler(function (int $type, string $message, string $file = '', int $line = 0): bool {
                if (!$this->stopped && !$this->inErrorHandler && (error_reporting() & $type) !== 0) {
                    $this->inErrorHandler = true;
                    try {
                        $this->reportPhpError($type, $message, $file, $line);
                    } finally {
                        $this->inErrorHandler = false;
                    }
                }
                if ($this->previousErrorHandler !== null) {
                    return (bool) ($this->previousErrorHandler)($type, $message, $file, $line);
                }
                return false; // PHP's own handling continues
            });
        }
    }

    private function onShutdown(): void
    {
        if ($this->stopped) {
            return;
        }
        if ($this->captureErrors) {
            $this->reportFatalError();
        }
        $this->reportRepeats(true);
        if ($this->queue === []) {
            return;
        }
        // Let the visitor go before talking to Fixroom.
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
        $this->flush(self::EXIT_FLUSH_TIMEOUT, true);
    }

    private function reportFatalError(): void
    {
        $error = error_get_last();
        if ($error === null || ($error['type'] & self::FATAL_ERRORS) === 0) {
            return;
        }
        $message = (string) $error['message'];
        // An exception that reached our exception handler was reported there.
        if ($this->uncaughtSeen && str_starts_with($message, 'Uncaught ')) {
            return;
        }
        $file = (string) $error['file'];
        $line = (int) $error['line'];
        // Reported already, e.g. by Laravel's handler as a FatalError.
        if (isset($this->recentExceptions[$file . '(' . $line . ")\0" . $message])) {
            return;
        }
        if (str_contains($message, 'Allowed memory size')) {
            // Room to build and send the report.
            @ini_set('memory_limit', (string) (memory_get_usage(true) + 8 * 1024 * 1024));
        }
        $type = self::errorName((int) $error['type']);
        $this->emit([
            'level' => Level::FATAL,
            'message' => $type . ': ' . $message,
            'event' => 'exception',
            'exception' => ['type' => $type, 'message' => Serializer::truncate($message), 'stacktrace' => $file . '(' . $line . ')'],
            'attributes' => ['error.source' => 'fatal_error', 'code.filepath' => $file, 'code.lineno' => $line],
        ]);
    }

    private function reportPhpError(int $type, string $message, string $file, int $line): void
    {
        $level = match ($type) {
            E_WARNING, E_USER_WARNING, E_CORE_WARNING, E_COMPILE_WARNING => Level::WARN,
            E_NOTICE, E_USER_NOTICE => Level::INFO,
            E_USER_ERROR, E_RECOVERABLE_ERROR => Level::ERROR,
            default => null, // deprecations: too many, and not failures
        };
        if ($level === null) {
            return;
        }
        $name = self::errorName($type);
        $this->emit([
            'level' => $level,
            'message' => $name . ': ' . $message,
            'attributes' => ['error.source' => 'php_error', 'php.error.type' => $name, 'code.filepath' => $file, 'code.lineno' => $line],
        ]);
    }

    private function rememberException(string $stacktrace, string $message): void
    {
        $frame = strtok($stacktrace, "\n");
        $this->recentExceptions[($frame === false ? '' : $frame) . "\0" . $message] = true;
        if (count($this->recentExceptions) > 20) {
            unset($this->recentExceptions[array_key_first($this->recentExceptions)]);
        }
    }

    private static function errorName(int $type): string
    {
        return match ($type) {
            E_ERROR => 'E_ERROR',
            E_PARSE => 'E_PARSE',
            E_CORE_ERROR => 'E_CORE_ERROR',
            E_COMPILE_ERROR => 'E_COMPILE_ERROR',
            E_WARNING => 'E_WARNING',
            E_USER_WARNING => 'E_USER_WARNING',
            E_CORE_WARNING => 'E_CORE_WARNING',
            E_COMPILE_WARNING => 'E_COMPILE_WARNING',
            E_NOTICE => 'E_NOTICE',
            E_USER_NOTICE => 'E_USER_NOTICE',
            E_USER_ERROR => 'E_USER_ERROR',
            E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
            E_DEPRECATED => 'E_DEPRECATED',
            E_USER_DEPRECATED => 'E_USER_DEPRECATED',
            default => 'E_' . $type,
        };
    }

    // ── options ────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private static function resourceFrom(array $options): array
    {
        $resource = [];
        foreach (['service' => 'service.name', 'environment' => 'deployment.environment', 'release' => 'service.version'] as $option => $name) {
            if (is_scalar($options[$option] ?? null) && (string) $options[$option] !== '') {
                $resource[$name] = (string) $options[$option];
            }
        }
        $resource['process.runtime.name'] = 'php';
        $resource['process.runtime.version'] = PHP_VERSION;
        $pid = getmypid();
        if ($pid !== false) {
            $resource['process.pid'] = $pid;
        }
        $host = gethostname();
        if ($host !== false) {
            $resource['host.name'] = $host;
        }
        $resource['php.sapi'] = PHP_SAPI;
        $extra = Serializer::normalize(is_array($options['resource'] ?? null) ? $options['resource'] : [], 1);
        return array_replace($resource, is_array($extra) ? $extra : []);
    }

    /**
     * In a CLI process (workers, commands) a record that has waited this long
     * is sent with the next record logged. In a web request, nothing is sent
     * early by time: the request is short and ends with a flush.
     *
     * @param array<string, mixed> $options
     */
    private static function flushIntervalFrom(array $options): ?float
    {
        if (array_key_exists('flush_interval', $options)) {
            $value = $options['flush_interval'];
            return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
        }
        return in_array(PHP_SAPI, ['cli', 'phpdbg'], true) ? 2.0 : null;
    }

    private static function dedupeWindowFrom(mixed $dedupe): float
    {
        if ($dedupe === false || $dedupe === null) {
            return 0.0;
        }
        if (is_int($dedupe) || is_float($dedupe)) {
            return max(0.0, (float) $dedupe);
        }
        return self::DEDUPE_WINDOW;
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private static function userAttributes(array $user): array
    {
        $output = [];
        foreach ($user as $key => $value) {
            if ($value === null) {
                continue;
            }
            $key = (string) $key;
            $name = match ($key) {
                'username', 'name' => 'user.name',
                default => 'user.' . $key,
            };
            $output[$name] = $key === 'id' && is_scalar($value) ? (string) $value : Serializer::normalize($value, 1);
        }
        return $output;
    }

    private function warnOnce(string $key, string $message): void
    {
        if (isset($this->warned[$key])) {
            return;
        }
        $this->warned[$key] = true;
        error_log('[fixroom] ' . $message);
    }

    private function debugLog(string $message): void
    {
        if ($this->debug) {
            error_log('[fixroom] ' . $message);
        }
    }
}
