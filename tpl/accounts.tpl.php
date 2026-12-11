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

<!-- Synchronize button, in the action bar at the bottom of the page like the buttons of a card -->
<div class="tabsAction">
    <button type="button" class="butAction" id="btn_sync_accounts" style="border: none; cursor: pointer; font-size: 1em;" disabled><?php print dol_escape_htmltag($langs->transnoentities('QontoSyncAccounts')); ?></button>
</div>

<!-- Dialog of the Synchronize button: Qonto bank accounts without Dolibarr bank account to create, and values of the
     linked bank accounts to update from Qonto -->
<div id="dialog-sync-accounts"
     title="<?php print dol_escape_htmltag($langs->trans('QontoSyncAccounts')); ?>"
     data-yes="<?php print dol_escape_htmltag($langs->transnoentities('Validate')); ?>"
     data-no="<?php print dol_escape_htmltag($langs->transnoentities('Cancel')); ?>"
     style="display: none;">
    <!-- Scrolls in this element: jQuery UI resets the max-height of the dialog itself -->
    <div style="max-height: 65vh; overflow-y: auto;">
        <div class="sync-missing marginbottomonly">
            <div class="titre marginbottomonly"><?php print $langs->trans('QontoCreateMissingTitle'); ?></div>
            <div class="opacitymedium marginbottomonly"><?php print $langs->trans('QontoCreateMissingQuestion', dol_print_date(dol_mktime(12, 0, 0, 1, 1, (int) dol_print_date(dol_now(), '%Y')), 'day')); ?></div>
            <table class="noborder centpercent">
                <thead>
                    <tr class="liste_titre">
                        <td></td>
                        <td><?php print $langs->trans('QontoAccountName'); ?></td>
                        <td><?php print $langs->trans('Ref'); ?></td>
                        <td><?php print $langs->trans('Label'); ?></td>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
        <div class="sync-updates">
            <div class="titre marginbottomonly"><?php print $langs->trans('QontoUpdateTitle'); ?></div>
            <div class="opacitymedium marginbottomonly"><?php print $langs->trans('QontoUpdateQuestion'); ?></div>
            <div class="sync-updates-table"></div>
        </div>
    </div>
</div>

<!-- Translation dictionary for JS template rendering, and router URL of the shared engine (js/core.js) -->
<div id="qontosync-js-translations" style="display:none;"
     data-router-url="<?php print dol_escape_htmltag(dol_buildpath('/qontosync/ajax/router.php', 1)); ?>"
     data-ajax-error="<?php print dol_escape_htmltag($langs->transnoentities('QontoSyncAjaxError')); ?>"
     data-loading="<?php print dol_escape_htmltag($langs->transnoentities('QontoAccountsLoading')); ?>"
     data-processing="<?php print dol_escape_htmltag($langs->transnoentities('QontoSyncProcessingBatch')); ?>"
     data-external="<?php print dol_escape_htmltag($langs->transnoentities('External')); ?>"
     data-open="<?php print dol_escape_htmltag($langs->transnoentities('StatusAccountOpened')); ?>"
     data-closed="<?php print dol_escape_htmltag($langs->transnoentities('StatusAccountClosed')); ?>"
     data-up-to-date="<?php print dol_escape_htmltag($langs->transnoentities('QontoAccountsUpToDate')); ?>"
     data-certificate-progress="<?php print dol_escape_htmltag($langs->transnoentities('QontoIbanCertificateProgress', '%s', '%s')); ?>"
     data-certificates-saved="<?php print dol_escape_htmltag($langs->transnoentities('QontoIbanCertificatesSaved', '%s')); ?>"
     data-error-permission-denied="<?php print dol_escape_htmltag($langs->transnoentities('PermissionDenied')); ?>"
     data-error-qonto-account-extrafield-missing="<?php print dol_escape_htmltag($langs->transnoentities('QontoAccountExtrafieldMissing')); ?>"
     data-error-no-parameters="<?php print dol_escape_htmltag($langs->transnoentities('NoParameters')); ?>"
     data-error-qonto-bank-accounts-not-retrieved="<?php print dol_escape_htmltag($langs->transnoentities('QontoBankAccountsNotRetrieved')); ?>"
     data-error-qonto-account-link-not-read="<?php print dol_escape_htmltag($langs->transnoentities('QontoAccountLinkNotRead')); ?>"
     data-error-bank-account-not-found="<?php print dol_escape_htmltag($langs->transnoentities('BankAccountNotFound')); ?>"
     data-error-bank-account-not-linked="<?php print dol_escape_htmltag($langs->transnoentities('BankAccountNotLinked')); ?>"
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

<!-- Template Alert Box (Info / Warning / Error) -->
<template id="tpl-alert-box">
    <div class="qonto-alert-box" style="margin-bottom: 15px;">
        <span class="qonto-alert-text"></span>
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

<!-- Template Row of a Qonto bank account: its last cell is replaced when a Dolibarr bank account is linked -->
<template id="tpl-account-row">
    <tr class="oddeven">
        <td class="col-name"></td>
        <td class="col-iban"></td>
        <td class="center col-currency"></td>
        <td class="center col-type"></td>
        <td class="center col-status"></td>
        <td class="nowraponall col-bank-account"><span class="opacitymedium"><?php print $langs->trans('QontoNoAccountLinkedByIban'); ?></span></td>
    </tr>
</template>

<!-- Template Row shown when the organization has no bank account -->
<template id="tpl-accounts-empty-row">
    <tr class="oddeven">
        <td colspan="6"><span class="opacitymedium"><?php print $langs->trans('QontoNoQontoAccount'); ?></span></td>
    </tr>
</template>

<!-- Template Table of the Dolibarr bank accounts linked to a Qonto bank account that the organization no longer returns -->
<template id="tpl-orphans-table">
    <br>
    <div class="div-table-responsive-no-min">
        <table class="noborder centpercent">
            <thead>
                <tr class="liste_titre"><td colspan="2"><?php print $langs->trans('QontoOrphanLinks'); ?></td></tr>
            </thead>
            <tbody></tbody>
        </table>
    </div>
</template>

<template id="tpl-orphan-row">
    <tr class="oddeven">
        <td><span class="col-bank-account"></span> <span class="opacitymedium col-qonto-id"></span></td>
        <td class="right"><input type="button" class="button smallpaddingimp btn-unlink-account" value="<?php print dol_escape_htmltag($langs->transnoentities('QontoUnlinkAccount')); ?>"></td>
    </tr>
</template>

<!-- Template Row of a bank account to create, in the synchronization dialog -->
<template id="tpl-missing-row">
    <tr class="oddeven">
        <td><input type="checkbox" class="missing-check"></td>
        <td><span class="missing-name"></span> <span class="opacitymedium missing-closed">(<?php print $langs->trans('StatusAccountClosed'); ?>)</span></td>
        <td><input type="text" maxlength="12" class="maxwidth150 missing-ref"></td>
        <td><input type="text" maxlength="50" class="minwidth200 missing-label"></td>
    </tr>
</template>
