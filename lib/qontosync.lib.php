<?php
/*
 * QontoSync dolibarr module 
 * @file       lib/qontosync.lib.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

use QontoSync\AccountRepo;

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

    $head[$h][0] = dol_buildpath('/qontosync/admin/accounts.php', 2);
    $head[$h][1] = $langs->trans("QontoBankAccounts");
    $head[$h][2] = 'accounts';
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
 * File name of the imported PDF statement of a month: its bank statement reference, see qontosyncStatementRef().
 *
 * The statement format may give the same reference to several months (no month in 'RELEVE-{Y}', no year in '{m}'):
 * their PDF statements are then in the same directory, so the missing year and month are added to the file name. If not,
 * only the first one would be imported, and the others taken for it.
 *
 * @param  int    $year  Year of the statement
 * @param  int    $month Month of the statement (1 to 12)
 * @return string        File name, with its extension
 */
function qontosyncStatementFileName(int $year, int $month): string
{
    $monthRef = static fn(int $y, int $m): string => qontosyncStatementRef(strtotime(sprintf('%04d-%02d-01', $y, $m)));

    $ref = $monthRef($year, $month);
    $name = $ref;

    if ($monthRef($year - 1, $month) === $ref) {
        $name .= sprintf('-%04d', $year);
    }

    for ($m = 1; $m <= 12; $m++) {
        if ($m !== $month && $monthRef($year, $m) === $ref) {
            $name .= sprintf('-%02d', $month);
            break;
        }
    }

    return $name . '.pdf';
}

/**
 * Clean a value that a user or an external source controls, to write it with dol_syslog()
 *
 * dol_syslog() writes the message as is: the control characters (newlines included) are removed so that the value
 * cannot forge log lines, and the value is cut so that it cannot flood the log. A value that is not valid UTF-8 cannot
 * be cleaned: a fixed text is returned in its place.
 *
 * @param  string $value     Value to clean
 * @param  int    $maxLength Maximum length kept, in characters
 * @return string            Cleaned value, '(invalid UTF-8)' if the value is not valid UTF-8
 */
function qontosyncLogValue(string $value, int $maxLength): string
{
    $clean = preg_replace('/\p{Cc}+/u', '', $value);
    if ($clean === null) {
        return '(invalid UTF-8)';
    }

    return dol_substr($clean, 0, $maxLength);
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

/**
 * Build the select_comptes() filter that keeps only the Dolibarr bank accounts linked to a Qonto bank account
 * (extrafield qonto_account_id, set from the Bank accounts tab of the setup). No Qonto API call.
 *
 * When no bank account is linked, a warning asking to link them in the setup is queued (setEventMessages).
 *
 * @param  DoliDB $db Database handler
 * @return string     Universal search filter for Form::select_comptes()
 */
function qontosyncLinkedBankAccountFilter($db): string
{
    global $langs, $user;

    if (!class_exists(AccountRepo::class)) dol_include_once('/qontosync/class/bank/repository.class.php', AccountRepo::class);
    $repository = new AccountRepo($db);
    $rowids = $repository->getLinkedBankAccountIds();

    if (empty($rowids)) {
        $message = $langs->trans('QontoNoLinkedBankAccount') . ' ';
        if ($user->admin) {
            $message .= $langs->trans('QontoNoLinkedBankAccountAdmin', '<a href="' . dol_escape_htmltag(dol_buildpath('/qontosync/admin/accounts.php', 1)) . '">', '</a>');
        } else {
            $message .= $langs->trans('QontoNoLinkedBankAccountUser');
        }
        setEventMessages($message, null, 'warnings');
    }

    // rowid 0 matches no bank account: the list is empty when no bank account is linked (or on SQL error)
    return '(rowid:in:' . (empty($rowids) ? '0' : implode(',', $rowids)) . ')';
}