<?php

declare(strict_types=1);

namespace Fixroom\Laravel;

use Fixroom\Fixroom;

/**
 * Reporting Laravel's exceptions to Fixroom, in one line.
 *
 * Laravel 11 and 12, in bootstrap/app.php:
 *
 * ```php
 * ->withExceptions(function (Exceptions $exceptions) {
 *     \Fixroom\Laravel\Integration::handles($exceptions);
 * })
 * ```
 *
 * Laravel 10, in App\Exceptions\Handler::register():
 *
 * ```php
 * \Fixroom\Laravel\Integration::handles($this);
 * ```
 */
final class Integration
{
    /**
     * Adds a reportable callback: every exception Laravel reports (not the
     * ones in `$dontReport`) goes to Fixroom, and Laravel goes on to log it as
     * before. The same exception arriving again through the `fixroom` log
     * channel is not sent twice.
     *
     * @param object $exceptions `Illuminate\Foundation\Configuration\Exceptions` or Laravel's exception handler
     */
    public static function handles(object $exceptions): void
    {
        if (!method_exists($exceptions, 'reportable')) {
            return;
        }
        $exceptions->reportable(static function (\Throwable $error): void {
            Fixroom::captureException($error);
        });
    }
}
