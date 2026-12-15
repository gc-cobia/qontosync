<?php
/*
 * QontoSync dolibarr module
 * @file       admin/accounts.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

use QontoSync\Api;
use QontoSync\BankAccountLinker;

$res = 0;
if (file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (! $res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (! $res && file_exists("../../../../main.inc.php")) $res = @include "../../../../main.inc.php";
if (! $res && preg_match('/\/custom\//', $_SERVER["PHP_SELF"])) $res = @include "../../../../main.inc.php";

if (!function_exists('qontosyncAdminPrepareHead')) dol_include_once('/qontosync/lib/qontosync.lib.php');
if (!class_exists('ExtraFields')) require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
if (!class_exists(Api::class)) dol_include_once('/qontosync/class/api.class.php', Api::class);
if (!class_exists(BankAccountLinker::class)) dol_include_once('/qontosync/class/bankaccount/bankaccountlinker.class.php', BankAccountLinker::class);

$langs->loadLangs(array("admin", "banks", "bills", "qontosync@qontosync", "qontoadmin@qontosync"));

// Check if user is admin
if (!$user->admin) {
	accessforbidden();
}

// The link is stored in an extrafield created when the module is enabled: it is missing after an update of the
// module files until the module is disabled and enabled again
$extrafields = new ExtraFields($db);
$extrafields->fetch_name_optionals_label('bank_account');
$extrafield_ok = !empty($extrafields->attributes['bank_account']['label'][BankAccountLinker::EXTRAFIELD]);

$api = new Api();

// Load javascript files
$arrayofjs = qontosyncVersionedAssets(array(
	'/qontosync/js/core.js',
	'/qontosync/js/admin/accounts.js'
));

llxHeader(qontosyncCssHeadTag(), $langs->trans("QontoSyncSetup"), '', '', 0, 0, $arrayofjs);

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans("BackToModuleList").'</a>';
print load_fiche_titre($langs->trans("QontoSyncSetup"), $linkback, 'title_setup');

$head = qontosyncAdminPrepareHead();

print dol_get_fiche_head(
	$head,
	'accounts',
	'QontoSync',
	-1,
	'bank'
);

print '<span class="opacitymedium">'.$langs->trans('QontoBankAccountsHelp').'</span><br><br>';

if (!$extrafield_ok) {
	print info_admin($langs->trans('QontoAccountExtrafieldMissing'), 0, 0, 'error');
} elseif (!$api->isConfigured()) {
	print info_admin($langs->trans('NoParameters'), 0, 0, 'warning');
} else {
	// List of the bank accounts and synchronization, by AJAX (js/admin/accounts.js, ajax/admin.ctrl.php)
	include dol_buildpath('/qontosync/tpl/accounts.tpl.php');
}

print dol_get_fiche_end();

llxFooter();
