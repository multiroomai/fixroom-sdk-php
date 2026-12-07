<?php

declare(strict_types=1);

namespace Fixroom;

/**
 * Send a PHP app's logs and errors to a Fixroom project.
 *
 * ```php
 * use Fixroom\Fixroom;
 *
 * Fixroom::init(['key' => 'fxk_…', 'host' => 'https://fixroom.example.com', 'service' => 'checkout']);
 * Fixroom::info('order placed', ['order.id' => 42]);
 * try { pay(); } catch (\Throwable $e) { Fixroom::captureException($e, ['order.id' => 42]); }
 * ```
 *
 * The static methods are shortcuts to the client `init()` made, for code that
 * should not have to pass a client around. Before `init()` they do nothing,
 * so a library can log without knowing whether the app set Fixroom up.
 */
final class Fixroom
{
    private static ?Client $current = null;
    /** What the shortcuts were told before (or across) init(), e.g. a user known before the SDK started. */
    private static ?array $savedUser = null;
    /** @var array<string, mixed> */
    private static array $savedAttributes = [];

    private function __construct()
    {
    }

    /**
     * Starts the SDK and makes it the one the shortcuts use. Calling it again
     * replaces the previous client (which is flushed and stopped).
     *
     * Options: `key` and `host` (required), `service`, `environment`,
     * `release`, `resource`, `attributes`, `min_level` (`debug`),
     * `capture_errors` (true), `capture_warnings` (false), `max_batch_size`
     * (50), `max_queue_size` (1000), `flush_interval` (seconds; 2 in CLI,
     * off in web requests), `dedupe` (true, false, or a window in seconds;
     * 60), `before_send` (callable: the record array in, an array or null
     * out), `enabled` (true), `debug` (false), `transport` (a
     * `Fixroom\Transport\Transport`).
     *
     * @param array<string, mixed> $options
     */
    public static function init(array $options): Client
    {
        $previous = self::$current;
        self::$current = new Client($options);
        if (self::$savedUser !== null) {
            self::$current->setUser(self::$savedUser);
        }
        if (self::$savedAttributes !== []) {
            self::$current->setAttributes(self::$savedAttributes);
        }
        $previous?->shutdown();
        return self::$current;
    }

    /** The client `init()` made, if any. */
    public static function getClient(): ?Client
    {
        return self::$current;
    }

    /** @param array<array-key, mixed> $attributes */
    public static function trace(string|\Stringable $message, array $attributes = []): void
    {
        self::$current?->trace($message, $attributes);
    }

    /** @param array<array-key, mixed> $attributes */
    public static function debug(string|\Stringable $message, array $attributes = []): void
    {
        self::$current?->debug($message, $attributes);
    }

    /** @param array<array-key, mixed> $attributes */
    public static function info(string|\Stringable $message, array $attributes = []): void
    {
        self::$current?->info($message, $attributes);
    }

    /** @param array<array-key, mixed> $attributes */
    public static function warning(string|\Stringable $message, array $attributes = []): void
    {
        self::$current?->warn($message, $attributes);
    }

    /** @param array<array-key, mixed> $attributes */
    public static function warn(string|\Stringable $message, array $attributes = []): void
    {
        self::$current?->warn($message, $attributes);
    }

    /** @param array<array-key, mixed> $attributes */
    public static function error(string|\Stringable|\Throwable $message, array $attributes = []): void
    {
        self::$current?->error($message, $attributes);
    }

    /** @param array<array-key, mixed> $attributes */
    public static function fatal(string|\Stringable|\Throwable $message, array $attributes = []): void
    {
        self::$current?->fatal($message, $attributes);
    }

    /** @param array<array-key, mixed> $attributes */
    public static function log(string $level, string|\Stringable|\Throwable $message, array $attributes = []): void
    {
        self::$current?->log($level, $message, $attributes);
    }

    /**
     * A Throwable with its trace and previous exceptions. The same Throwable is
     * reported once, however many layers catch it.
     *
     * @param array<array-key, mixed> $attributes
     */
    public static function captureException(\Throwable $error, array $attributes = [], string $level = Level::ERROR): void
    {
        self::$current?->captureException($error, $attributes, $level);
    }

    /**
     * A logger bound to attributes. It finds the client when it logs, so one
     * made before `init()` ran still logs afterwards.
     *
     * @param array<string, mixed> $attributes
     */
    public static function child(array $attributes = []): Logger
    {
        return new Logger(static fn (): ?Client => self::$current, $attributes);
    }

    /**
     * Who is using the app, on every record from now on; `null` after sign-out.
     *
     * @param array<string, mixed>|null $user `id`, `email`, `username`, anything else as `user.<key>`
     */
    public static function setUser(?array $user): void
    {
        self::$savedUser = $user;
        self::$current?->setUser($user);
    }

    /**
     * Attributes on every record from now on; a `null` value removes one.
     *
     * @param array<string, mixed> $attributes
     */
    public static function setAttributes(array $attributes): void
    {
        foreach ($attributes as $key => $value) {
            if ($value === null) {
                unset(self::$savedAttributes[$key]);
            } else {
                self::$savedAttributes[$key] = $value;
            }
        }
        self::$current?->setAttributes($attributes);
    }

    /**
     * Sends what a user wrote as a ticket, after what is queued. Never throws;
     * before `init()` it answers a failed result.
     */
    public static function feedback(string $message, ?string $subject = null, ?string $email = null, ?string $name = null): FeedbackResult
    {
        return self::$current?->feedback($message, $subject, $email, $name) ?? FeedbackResult::failed('Call Fixroom::init() first.');
    }

    /** Sends what is queued. Returns whether nothing is left. */
    public static function flush(?float $timeout = null): bool
    {
        return self::$current?->flush($timeout) ?? true;
    }

    /** Flushes and stops the client; the shortcuts do nothing afterwards until the next `init()`. */
    public static function shutdown(float $timeout = 2.0): bool
    {
        $client = self::$current;
        self::$current = null;
        return $client?->shutdown($timeout) ?? true;
    }

    /** @internal For tests: forget the client and what the shortcuts were told. */
    public static function reset(): void
    {
        self::$current = null;
        self::$savedUser = null;
        self::$savedAttributes = [];
    }
}
