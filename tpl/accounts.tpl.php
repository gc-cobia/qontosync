<?php
/*
 * QontoSync dolibarr module
 * @file       tpl/accounts.tpl.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

?>

<input type="hidden" name="token" value="<?php print newToken(); ?>">

<!-- Container for AJAX view -->
<div id="qontosync_accounts_container"></div>

<!-- Translation dictionary for JS template rendering, and router URL of the shared engine (js/core.js) -->
<div id="qontosync-js-translations" style="display:none;"
     data-router-url="<?php print dol_escape_htmltag(dol_buildpath('/qontosync/ajax/router.php', 1)); ?>"
     data-ajax-error="<?php print dol_escape_htmltag($langs->transnoentities('QontoSyncAjaxError')); ?>"
     data-loading="<?php print dol_escape_htmltag($langs->transnoentities('QontoAccountsLoading')); ?>"
     data-external="<?php print dol_escape_htmltag($langs->transnoentities('External')); ?>"
     data-open="<?php print dol_escape_htmltag($langs->transnoentities('StatusAccountOpened')); ?>"
     data-closed="<?php print dol_escape_htmltag($langs->transnoentities('StatusAccountClosed')); ?>"
     data-error-api-not-configured="<?php print dol_escape_htmltag($langs->transnoentities('NoParameters')); ?>"
     data-error-api-error="<?php print dol_escape_htmltag($langs->transnoentities('QontoBankAccountsNotRetrieved')); ?>"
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

<!-- ========================================== -->
<!-- HTML5 TEMPLATES FOR CLIENT-SIDE RENDERING -->
<!-- ========================================== -->

<!-- Template Spinner / Loader -->
<template id="tpl-spinner">
    <div class="qonto-loading-container opacitymedium">
        <i class="fas fa-spinner fa-pulse fa-3x"></i><br><br>
        <span class="qonto-spinner-text"></span>
    </div>
</template>

<!-- Template Table of the Qonto bank accounts -->
<template id="tpl-accounts-table">
    <div class="div-table-responsive-no-min">
        <table class="noborder centpercent">
            <thead>
                <tr class="liste_titre">
                    <td><?php print $langs->trans('QontoAccountName'); ?></td>
                    <td>IBAN</td>
                    <td class="center"><?php print $langs->trans('Currency'); ?></td>
                    <td class="center"><?php print $langs->trans('Type'); ?></td>
                    <td class="center"><?php print $langs->trans('Status'); ?></td>
                    <td><?php print $langs->trans('QontoDolibarrAccount'); ?></td>
                </tr>
            </thead>
            <tbody></tbody>
        </table>
    </div>
</template>

<!-- Template Row of a Qonto bank account -->
<template id="tpl-account-row">
    <tr class="oddeven">
        <td class="col-name"></td>
        <td class="col-iban"></td>
        <td class="center col-currency"></td>
        <td class="center col-type"></td>
        <td class="center col-status"></td>
        <td class="nowraponall col-bank-account"></td>
    </tr>
</template>

<!-- Template Row shown when the organization has no bank account -->
<template id="tpl-accounts-empty-row">
    <tr class="oddeven">
        <td colspan="6"><span class="opacitymedium"><?php print $langs->trans('QontoNoQontoAccount'); ?></span></td>
    </tr>
</template>
