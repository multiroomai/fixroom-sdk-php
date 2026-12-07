<?php

declare(strict_types=1);

namespace Fixroom\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * The client the service provider made.
 *
 * @method static void trace(string $message, array $attributes = [])
 * @method static void debug(string $message, array $attributes = [])
 * @method static void info(string $message, array $attributes = [])
 * @method static void warn(string $message, array $attributes = [])
 * @method static void warning(string $message, array $attributes = [])
 * @method static void error(string|\Throwable $message, array $attributes = [])
 * @method static void fatal(string|\Throwable $message, array $attributes = [])
 * @method static void log(string $level, string|\Throwable $message, array $attributes = [])
 * @method static void captureException(\Throwable $error, array $attributes = [], string $level = 'error')
 * @method static \Fixroom\Logger child(array $attributes)
 * @method static void setUser(?array $user)
 * @method static void setAttributes(array $attributes)
 * @method static \Fixroom\FeedbackResult feedback(string $message, ?string $subject = null, ?string $email = null, ?string $name = null)
 * @method static bool flush(?float $timeout = null)
 * @method static bool isEnabled()
 * @method static array stats()
 *
 * @see \Fixroom\Client
 */
class Fixroom extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Fixroom\Client::class;
    }
}
