<?php

/*
 * Fixroom: send this app's logs and errors to a Fixroom project.
 * The key and host come from the project's Logs Monitoring tab → Fixroom SDK.
 */

return [

    // The project's SDK key (fxk_…). Without a key and a host, the SDK does nothing.
    'key' => env('FIXROOM_KEY'),

    // Where Fixroom is, e.g. https://fixroom.example.com.
    'host' => env('FIXROOM_HOST'),

    // service.name; config('app.name') when left empty.
    'service' => env('FIXROOM_SERVICE'),

    // deployment.environment; app()->environment() when left empty.
    'environment' => env('FIXROOM_ENVIRONMENT'),

    // service.version: a version or commit.
    'release' => env('FIXROOM_RELEASE'),

    // false turns every call into a no-op, e.g. in tests.
    'enabled' => env('FIXROOM_ENABLED', true),

    // Records below this level are not sent: trace, debug, info, warn, error, fatal.
    'min_level' => env('FIXROOM_MIN_LEVEL', 'debug'),

    // Report uncaught exceptions and fatal errors that Laravel's handler never sees.
    'capture_errors' => env('FIXROOM_CAPTURE_ERRORS', true),

    // Also report PHP warnings and notices (Laravel turns most into exceptions already).
    'capture_warnings' => env('FIXROOM_CAPTURE_WARNINGS', false),

    // One record per request on the web and api middleware groups.
    'log_requests' => env('FIXROOM_LOG_REQUESTS', true),

    // Paths left out of request logging ($request->is() patterns).
    'ignore_paths' => ['up', 'health', 'healthz', 'telescope*', 'horizon*', '_debugbar*'],

    // Attributes on every record, and more resource attributes.
    'attributes' => [],
    'resource' => [],

    'max_batch_size' => 50,
    'max_queue_size' => 1000,

    // The same error is sent once per window (seconds); false to send every one.
    'dedupe' => 60,

    // Print what the SDK does to the PHP error log.
    'debug' => env('FIXROOM_DEBUG', false),

];
