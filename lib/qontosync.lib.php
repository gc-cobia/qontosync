<?php
/*
 * QontoSync dolibarr module 
 * @file       lib/qontosync.lib.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

function qontosyncAdminPrepareHead()
{
    global $langs;

    $langs->load("qontosync@qontosync");

    $h = 0;
    $head = array();

    $head[$h][0] = dol_buildpath('/qontosync/admin/setup.php', 2);
    $head[$h][1] = $langs->trans("Setup");
    $head[$h][2] = 'setup';
    $h++;

    $head[$h][0] = dol_buildpath('/qontosync/admin/reconciliation.php', 2);
    $head[$h][1] = $langs->trans("Reconciliation");
    $head[$h][2] = 'reconciliation';
    $h++;

    return $head;
}

/**
 * Bank statement reference of a date, built from the statement format of the setup (QONTOSYNC_STATEMENT_FORMAT).
 *
 * The single place that formats it: the reference written on the bank lines, the names of the imported PDF statements
 * and the check of the setup page must all give the same value.
 *
 * Everything inside {} is a PHP date() format applied to the timestamp. The result is cleaned as a file name, stripped
 * of control and invisible format characters and of the spaces around it, and cut to 50 characters. A format that
 * gives nothing (an empty setup, a format made only of characters that the cleaning removes, or only of dots) falls
 * back to the default format '{Y}-{m}'.
 *
 * @param  int         $timestamp Date of the reference (settlement date of a transaction, month of a statement)
 * @param  string|null $format    Format to use, null for the one of the setup, '' for the default one
 * @return string                 Statement reference, never empty
 */
function qontosyncStatementRef(int $timestamp, ?string $format = null): string
{
    $default_format = '{Y}-{m}';
    $format = $format ?? getDolGlobalString('QONTOSYNC_STATEMENT_FORMAT');

    foreach (array($format, $default_format) as $candidate) {
        $raw_ref = preg_replace_callback('/\{([^}]+)\}/', static fn(array $m): string => date($m[1], $timestamp), $candidate);
        $clean_ref = dol_sanitizeFileName((string) $raw_ref);
        // Control characters and invisible format characters (zero width, right-to-left override...): not valid in a name
        $clean_ref = preg_replace('/[\x00-\x1F\x7F\p{Cf}]+/u', '', $clean_ref) ?? '';
        $ref = trim(dol_substr(trim($clean_ref), 0, 50));

        // A reference of dots only is a folder of the path ('.'), not a name
        if (trim($ref, '. ') !== '') {
            return $ref;
        }
    }

    return '';
}

/**
 * Append a cache-busting query parameter (?v=<mtime>) to a relative asset path.
 *
 * @param  string $relativePath Relative path to CSS or JS asset
 * @return string               Versioned relative path
 */
function qontosyncVersionedAsset($relativePath)
{
    if (!function_exists('dol_filemtime')) require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';

    $cleanPath = explode('?', $relativePath, 2)[0];
    $filepath = dol_buildpath($cleanPath, 0);
    $mtime = dol_filemtime($filepath);

    $version = ($mtime !== false && $mtime > 0) ? (string) ((int) $mtime) : (defined('DOL_VERSION') ? DOL_VERSION : '');
    if ($version === '') {
        return $relativePath;
    }

    $separator = (strpos($relativePath, '?') === false) ? '?' : '&';
    return $relativePath . $separator . 'v=' . rawurlencode($version);
}

/**
 * Append a cache-busting query parameter to an array of relative asset paths.
 *
 * @param  string[] $relativePaths Array of relative paths to CSS or JS assets
 * @return string[]                Array of versioned relative paths
 */
function qontosyncVersionedAssets(array $relativePaths)
{
    return array_map('qontosyncVersionedAsset', $relativePaths);
}

/**
 * Build the HTML <link> tag for QontoSync stylesheet with cache-busting parameter.
 *
 * @return string
 */
function qontosyncCssHeadTag()
{
    $cssUrl = dol_buildpath(qontosyncVersionedAsset('/qontosync/css/qontosync.css'), 1);
    return '<link rel="stylesheet" type="text/css" href="'.dol_escape_htmltag($cssUrl).'">'."\n";
}