<?php
/*
 * Bootstrap of the unit tests.
 *
 * Defines only what the module files require to be loaded and to run: the DOL_DOCUMENT_ROOT guard (the files stop
 * without it), the log level constants and dol_syslog(), which the code calls on its error paths.
 * It loads nothing: each test file requires the file it tests.
 */

declare(strict_types=1);

define('DOL_DOCUMENT_ROOT', dirname(__DIR__) . '/dolibarr/htdocs');

foreach (['LOG_ERR' => 3, 'LOG_WARNING' => 4, 'LOG_INFO' => 6, 'LOG_DEBUG' => 7] as $name => $value) {
    defined($name) || define($name, $value);
}

if (!function_exists('dol_syslog')) {
    function dol_syslog($message, $level = LOG_INFO): void {}
}
