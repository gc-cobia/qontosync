<?php
/*
 * QontoSync dolibarr module
 * @file       tpl/setup.tpl.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

?>

<!-- Translation dictionary for js/admin/setup.js, and router URL of the shared engine (js/core.js) -->
<div id="qontosync-js-translations" style="display:none;"
     data-router-url="<?php print dol_escape_htmltag(dol_buildpath('/qontosync/ajax/router.php', 1)); ?>"
     data-ajax-error="<?php print dol_escape_htmltag($langs->transnoentities('QontoSyncAjaxError')); ?>"
     data-processing="<?php print dol_escape_htmltag($langs->transnoentities('QontoSyncProcessingBatch')); ?>"
     data-connected="<?php print dol_escape_htmltag($langs->transnoentities('Connected')); ?>"
     data-error-api-not-configured="<?php print dol_escape_htmltag($langs->transnoentities('NoParameters')); ?>"
     data-error-api-connection-error="<?php print dol_escape_htmltag($langs->transnoentities('ConnectionError')); ?>"
     data-error-permission-denied="<?php print dol_escape_htmltag($langs->transnoentities('PermissionDenied')); ?>"
     data-error-invalid-token="<?php print dol_escape_htmltag($langs->transnoentities('InvalidToken')); ?>"
     data-error-session-expired="<?php print dol_escape_htmltag($langs->transnoentities('ErrorSessionExpired')); ?>"
     data-error-module-is-not-enabled="<?php print dol_escape_htmltag($langs->transnoentities('ErrorModuleNotEnabled')); ?>"
     data-error-malformed-json="<?php print dol_escape_htmltag($langs->transnoentities('ErrorMalformedRequest')); ?>"
     data-error-internal-server-error="<?php print dol_escape_htmltag($langs->transnoentities('ErrorInternalServer')); ?>"
     data-error-controller-not-found="<?php print dol_escape_htmltag($langs->transnoentities('ErrorUnknownRequest')); ?>"
     data-error-action-not-found="<?php print dol_escape_htmltag($langs->transnoentities('ErrorUnknownRequest')); ?>"
     data-error-class-not-found="<?php print dol_escape_htmltag($langs->transnoentities('ErrorUnknownRequest')); ?>"
     data-error-server-unreachable="<?php print dol_escape_htmltag($langs->transnoentities('ErrorServerUnreachable')); ?>">
</div>
