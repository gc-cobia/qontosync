<?php
/*
 * QontoSync lab : configuration de base de Dolibarr après l'installation et activation des modules.
 * Lancé par dev/lab/up.sh avec le PHP local (dev/php/php), jamais par le serveur web.
 *
 * Usage : php configure.php <htdocs Dolibarr> <login admin> <module> [<module>...]
 * Exemple : php configure.php dev/lab/var/dolibarr/htdocs admin modBanque modQontosync modEInvoicing
 */

if (PHP_SAPI !== 'cli') {
	echo "Ce script se lance en ligne de commande.\n";
	exit(1);
}
if ($argc < 4) {
	echo "Usage : php ".basename(__FILE__)." <htdocs Dolibarr> <login admin> <module> [<module>...]\n";
	exit(1);
}

define('NOSESSION', '1');
define('NOREQUIREMENU', '1');
define('NOREQUIREHTML', '1');

$htdocs = rtrim($argv[1], '/');
$adminLogin = $argv[2];
$modules = array_slice($argv, 3);

require_once $htdocs.'/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';

/** @var DoliDB $db */
/** @var Conf $conf */
/** @var User $user */

$user->fetch(0, $adminLogin);
if (empty($user->id)) {
	echo "❌ Utilisateur administrateur introuvable : ".$adminLogin."\n";
	exit(1);
}
$user->loadRights();

// Société du lab : nécessaire aux modules qui dépendent du pays (TVA, facturation électronique française)
if (getDolGlobalString('MAIN_INFO_SOCIETE_NOM') === '') {
	dolibarr_set_const($db, 'MAIN_INFO_SOCIETE_NOM', 'QontoSync Lab', 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'MAIN_INFO_SOCIETE_COUNTRY', '1:FR:France', 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'MAIN_MONNAIE', 'EUR', 'chaine', 0, '', $conf->entity);
	echo "✅ Société du lab configurée (France, EUR)\n";
}

$error = 0;
foreach ($modules as $module) {
	// modQontosync -> qontosync, modEInvoicing -> einvoicing
	$key = strtolower(preg_replace('/^mod/', '', $module));
	if (isModEnabled($key)) {
		echo "✅ Module ".$module." déjà actif\n";
		continue;
	}
	$result = activateModule($module);
	if (!empty($result['errors'])) {
		$error++;
		echo "❌ Activation de ".$module." impossible : ".implode(' ; ', $result['errors'])."\n";
		continue;
	}
	echo "✅ Module ".$module." activé\n";
}

exit($error ? 1 : 0);
