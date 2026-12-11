<?php
/*
 * QontoSync dolibarr module
 * @file       tpl/bankaccount_card.tpl.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

/**
 * Button "Update from Qonto" of the bank account card, with its dialog and scripts. Printed in the action bar of the
 * card by ActionsQontosync::addMoreActionsButtons(), which loads qontosync.lib.php and qontosync@qontosync.
 *
 * @var Translate $langs
 * @var Account   $object Bank account of the card, linked to Qonto
 */

?>
<!-- A link, like the other buttons of the card: the theme aligns only the links of the action bar -->
<a href="#" role="button" class="butAction" id="btn_qonto_update"
   data-account-id="<?php print (int) $object->id; ?>"
   data-card-url="<?php print dol_escape_htmltag(DOL_URL_ROOT . '/compta/bank/card.php?id=' . (int) $object->id); ?>"><?php print dol_escape_htmltag($langs->transnoentities('QontoUpdateFromQonto')); ?></a>

<!-- Dialog listing the values to update from Qonto -->
<div id="dialog-qonto-update"
     title="<?php print dol_escape_htmltag($langs->trans('QontoUpdateTitle')); ?>"
     data-yes="<?php print dol_escape_htmltag($langs->transnoentities('Validate')); ?>"
     data-no="<?php print dol_escape_htmltag($langs->transnoentities('Cancel')); ?>"
     style="display: none;">
    <div class="opacitymedium marginbottomonly"><?php print $langs->trans('QontoUpdateQuestion'); ?></div>
    <div class="updates-table"></div>
</div>

<!-- Token, translations and router URL of the shared engine (js/core.js) -->
<input type="hidden" name="token" value="<?php print newToken(); ?>">
<div id="qontosync-js-translations" style="display:none;"
     data-router-url="<?php print dol_escape_htmltag(dol_buildpath('/qontosync/ajax/router.php', 1)); ?>"
     data-ajax-error="<?php print dol_escape_htmltag($langs->transnoentities('QontoSyncAjaxError')); ?>"
     data-processing="<?php print dol_escape_htmltag($langs->transnoentities('QontoSyncProcessingBatch')); ?>"
     data-error-permission-denied="<?php print dol_escape_htmltag($langs->transnoentities('PermissionDenied')); ?>"
     data-error-bank-account-not-found="<?php print dol_escape_htmltag($langs->transnoentities('BankAccountNotFound')); ?>"
     data-error-bank-account-not-linked="<?php print dol_escape_htmltag($langs->transnoentities('BankAccountNotLinked')); ?>"
     data-error-qonto-account-not-found="<?php print dol_escape_htmltag($langs->transnoentities('QontoAccountNotFound')); ?>"
     data-error-qonto-bank-accounts-not-retrieved="<?php print dol_escape_htmltag($langs->transnoentities('QontoBankAccountsNotRetrieved')); ?>"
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
<?php foreach (qontosyncVersionedAssets(array('/qontosync/js/core.js', '/qontosync/js/bankaccount.js')) as $script) { ?>
<script nonce="<?php print getNonce(); ?>" src="<?php print dol_escape_htmltag(dol_buildpath($script, 1)); ?>"></script>
<?php } ?>
