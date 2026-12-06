<?php
/*
 * Bootstrap of the unit tests: loads the module classes without Dolibarr.
 *
 * Defines only what the classes need at load time (DOL_DOCUMENT_ROOT guard, dol_include_once, dol_syslog and the
 * log level constants). Tests that need a real Dolibarr (database, payments) belong to the lab suite, not here.
 */

declare(strict_types=1);

define('DOL_DOCUMENT_ROOT', dirname(__DIR__) . '/dolibarr/htdocs');
define('QONTOSYNC_ROOT', dirname(__DIR__, 2));

foreach (['LOG_ERR' => 3, 'LOG_WARNING' => 4, 'LOG_INFO' => 6, 'LOG_DEBUG' => 7] as $name => $value) {
    defined($name) || define($name, $value);
}

if (!function_exists('dol_syslog')) {
    function dol_syslog($message, $level = LOG_INFO): void {}
}

if (!function_exists('dol_include_once')) {
    /** Loads a module file (relative to the custom/ folder, e.g. '/qontosync/class/x.php') from the working tree. */
    function dol_include_once(string $relpath, string $classname = ''): bool
    {
        $file = QONTOSYNC_ROOT . preg_replace('#^/qontosync#', '', $relpath);
        if (!is_file($file)) {
            return false;
        }
        require_once $file;
        return true;
    }
}

if (!function_exists('getDolGlobalInt')) {
    /** Settings of the test, set by $GLOBALS['conf_test'] */
    function getDolGlobalInt(string $key, int $default = 0): int
    {
        return (int) ($GLOBALS['conf_test'][$key] ?? $default);
    }
}

dol_include_once('/qontosync/class/qontotransaction.class.php');
dol_include_once('/qontosync/class/qontoupdater.class.php');
