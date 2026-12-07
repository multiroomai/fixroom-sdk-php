<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

// The SDK warns through error_log(); keep that out of PHPUnit's output and
// let tests read it.
define('FIXROOM_TEST_ERROR_LOG', sys_get_temp_dir() . '/fixroom-sdk-php-tests-' . getmypid() . '.log');
@unlink(FIXROOM_TEST_ERROR_LOG);
ini_set('error_log', FIXROOM_TEST_ERROR_LOG);
register_shutdown_function(static fn () => @unlink(FIXROOM_TEST_ERROR_LOG));
