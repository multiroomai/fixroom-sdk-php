<?php

declare(strict_types=1);

namespace Fixroom;

/**
 * Logs with a set of attributes attached. `child()` makes one that adds more.
 *
 * The methods are PSR-3's (`warning`, `notice`, `critical`, … map onto
 * Fixroom's six levels) plus Fixroom's own (`trace`, `warn`, `fatal`), but the
 * class does not implement `Psr\Log\LoggerInterface`, so the SDK needs no
 * dependency. Wrap one in `Psr3Logger` where a PSR-3 logger is expected.
 *
 * A logger finds its client when it logs: one made by `Fixroom::child()`
 * before `Fixroom::init()` ran still logs once the app has started the SDK.
 */
class Logger
{
    /** @var \Closure(): ?Client */
    private \Closure $resolve;

    /**
     * @internal Use `Fixroom::child()` or `$logger->child()`.
     * @param \Closure(): ?Client $resolve
     * @param array<string, mixed> $bound
     */
    public function __construct(\Closure $resolve, protected array $bound = [])
    {
        $this->resolve = $resolve;
    }

    /** @param array<array-key, mixed> $attributes */
    public function trace(string|\Stringable $message, array $attributes = []): void
    {
        $this->log(Level::TRACE, $message, $attributes);
    }

    /** @param array<array-key, mixed> $attributes */
    public function debug(string|\Stringable $message, array $attributes = []): void
    {
        $this->log(Level::DEBUG, $message, $attributes);
    }

    /** @param array<array-key, mixed> $attributes */
    public function info(string|\Stringable $message, array $attributes = []): void
    {
        $this->log(Level::INFO, $message, $attributes);
    }

    /** @param array<array-key, mixed> $attributes */
    public function notice(string|\Stringable $message, array $attributes = []): void
    {
        $this->log(Level::INFO, $message, $attributes);
    }

    /** @param array<array-key, mixed> $attributes */
    public function warn(string|\Stringable $message, array $attributes = []): void
    {
        $this->log(Level::WARN, $message, $attributes);
    }

    /** @param array<array-key, mixed> $attributes */
    public function warning(string|\Stringable $message, array $attributes = []): void
    {
        $this->log(Level::WARN, $message, $attributes);
    }

    /** @param array<array-key, mixed> $attributes */
    public function error(string|\Stringable|\Throwable $message, array $attributes = []): void
    {
        $this->log(Level::ERROR, $message, $attributes);
    }

    /** @param array<array-key, mixed> $attributes */
    public function critical(string|\Stringable|\Throwable $message, array $attributes = []): void
    {
        $this->log(Level::FATAL, $message, $attributes);
    }

    /** @param array<array-key, mixed> $attributes */
    public function alert(string|\Stringable|\Throwable $message, array $attributes = []): void
    {
        $this->log(Level::FATAL, $message, $attributes);
    }

    /** @param array<array-key, mixed> $attributes */
    public function emergency(string|\Stringable|\Throwable $message, array $attributes = []): void
    {
        $this->log(Level::FATAL, $message, $attributes);
    }

    /** @param array<array-key, mixed> $attributes */
    public function fatal(string|\Stringable|\Throwable $message, array $attributes = []): void
    {
        $this->log(Level::FATAL, $message, $attributes);
    }

    /**
     * A record at any level. A Throwable as the message, or the first one among
     * the attributes (PSR-3's `exception` key), becomes the record's exception.
     *
     * @param array<array-key, mixed> $attributes
     */
    public function log(string $level, string|\Stringable|\Throwable $message, array $attributes = []): void
    {
        if ($message instanceof \Throwable) {
            $this->captureException($message, $attributes, $level);
            return;
        }
        $this->emit(['level' => $level, 'message' => (string) $message, 'attributes' => $attributes]);
    }

    /**
     * A Throwable with its trace and previous exceptions, like Sentry's
     * `captureException`. The same Throwable is reported once, so a controller,
     * Laravel's exception handler and the log channel that all see it send one
     * record.
     *
     * @param array<array-key, mixed> $attributes
     */
    public function captureException(\Throwable $error, array $attributes = [], string $level = Level::ERROR): void
    {
        $this->emit(['level' => $level, 'attributes' => $attributes, 'exception' => $error]);
    }

    /**
     * A record built elsewhere, e.g. by the Monolog handler, with its own time.
     *
     * Keys: `level`, `message`, `timestamp` (ms, now when left out),
     * `attributes`, `exception` (a Throwable, or an already-described
     * `{type, message, stacktrace}`), `event`, `traceId`, `spanId`. With a
     * Throwable and no `message`, the message is `"<type>: <message>"` and the
     * event `exception`. A Throwable already reported is not sent again.
     *
     * @param array<string, mixed> $input
     * @return bool whether the record was taken
     */
    public function emit(array $input): bool
    {
        $client = ($this->resolve)();
        if ($client === null) {
            return false;
        }
        [$attributes, $lifted] = Serializer::prepare(array_replace($this->bound, is_array($input['attributes'] ?? null) ? $input['attributes'] : []));
        $exception = $input['exception'] ?? $lifted;
        $throwable = $exception instanceof \Throwable ? $exception : null;
        if ($throwable !== null && Client::wasReported($throwable)) {
            return false;
        }
        $record = [
            'timestamp' => is_int($input['timestamp'] ?? null) ? $input['timestamp'] : Client::now(),
            'level' => Level::normalize((string) ($input['level'] ?? Level::INFO)),
            'message' => '',
        ];
        if ($throwable !== null) {
            $described = Serializer::describe($throwable);
            $record['message'] = isset($input['message']) && $input['message'] !== ''
                ? Serializer::truncate((string) $input['message'])
                : ($described['message'] !== '' ? $described['type'] . ': ' . $described['message'] : $described['type']);
            $record['exception'] = $described;
            if (!isset($input['message'])) {
                $record['event'] = 'exception';
            }
        } else {
            $record['message'] = Serializer::truncate((string) ($input['message'] ?? ''));
            if (is_array($exception) && isset($exception['type'])) {
                $record['exception'] = $exception;
            }
        }
        if ($attributes !== []) {
            $record['attributes'] = $attributes;
        }
        foreach (['event', 'traceId', 'spanId'] as $key) {
            if (isset($input[$key]) && is_string($input[$key]) && $input[$key] !== '') {
                $record[$key] = $input[$key];
            }
        }
        $taken = $client->enqueue($record);
        if ($taken && $throwable !== null) {
            Client::markReported($throwable);
        }
        return $taken;
    }

    /**
     * A logger that adds these attributes to everything it logs, e.g. a job id.
     *
     * @param array<string, mixed> $attributes
     */
    public function child(array $attributes): Logger
    {
        return new Logger($this->resolve, array_replace($this->bound, $attributes));
    }
}
