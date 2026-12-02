<?php
/*
 * QontoSync lab : configuration de base de Dolibarr après l'installation, activation des modules et branchement
 * de QontoSync sur le faux serveur Qonto (dev/qonto-mock/) ou sur la vraie API (voir LAB_QONTO_MODE plus bas).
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
$error = 0;

// Société du lab : nécessaire aux modules qui dépendent du pays (TVA, facturation électronique française)
if (getDolGlobalString('MAIN_INFO_SOCIETE_NOM') === '') {
	dolibarr_set_const($db, 'MAIN_INFO_SOCIETE_NOM', 'QontoSync Lab', 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'MAIN_INFO_SOCIETE_COUNTRY', '1:FR:France', 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'MAIN_MONNAIE', 'EUR', 'chaine', 0, '', $conf->entity);
	echo "✅ Société du lab configurée (France, EUR)\n";
}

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

/**
 * Écrire une constante seulement si sa valeur change (les clés et jetons sont chiffrés par dolibarr_set_const).
 *
 * @param string $name  Nom
 * @param string $value Valeur
 * @return bool         Vrai si la constante a changé
 */
function lab_set_const(string $name, string $value): bool
{
	global $db, $conf;
	if (getDolGlobalString($name) === $value) {
		return false;
	}
	dolibarr_set_const($db, $name, $value, 'chaine', 0, '', $conf->entity);
	return true;
}

/*
 * Modes de paiement associés aux types d'opération Qonto (Configuration > Rapprochement) : sans eux, le rapprochement
 * n'affiche aucun type et ne crée pas d'écriture avec un mode de paiement. Seuls les réglages vides sont remplis.
 */
$paymentModes = array(
	'QONTOSYNC_PM_TRANSFER' => 'VIR',
	'QONTOSYNC_PM_CARD' => 'CB',
	'QONTOSYNC_PM_DD' => 'PRE',
	'QONTOSYNC_PM_CHECK' => 'CHQ',
);
$changed = false;
foreach ($paymentModes as $name => $code) {
	if (getDolGlobalString($name) !== '') {
		continue;
	}
	$id = (int) dol_getIdFromCode($db, $code, 'c_paiement', 'code', 'id', 1);
	if ($id > 0) {
		$changed = lab_set_const($name, (string) $id) || $changed;
	} else {
		echo "⚠️  Mode de paiement ".$code." introuvable pour ".$name."\n";
	}
}
echo $changed ? "✅ Modes de paiement du rapprochement renseignés\n" : "✅ Modes de paiement du rapprochement déjà renseignés\n";

/*
 * Accès à l'API Qonto (variables d'environnement passées par up.sh) :
 *   - LAB_QONTO_MODE=mock : le faux serveur de dev/qonto-mock/ sert l'API. Dolibarr passe par son proxy
 *     (MAIN_PROXY_*), QontoSync reçoit les identifiants de la fausse base et les comptes bancaires de la fausse base
 *     sont créés (rapprochés par IBAN) ;
 *   - LAB_QONTO_MODE=real : le proxy et les identifiants du faux serveur sont retirés, à remplacer par de vrais
 *     identifiants dans la configuration de QontoSync. Les comptes créés pour le faux serveur restent.
 */
$qontoMode = getenv('LAB_QONTO_MODE') ?: '';
$mockData = getenv('LAB_QONTO_MOCK_DATA') ?: '';
$mockProxyPort = (int) getenv('LAB_QONTO_MOCK_PROXY_PORT');
$mockCredentials = ($mockData !== '' && is_file($mockData.'/credentials.json')) ? json_decode((string) file_get_contents($mockData.'/credentials.json'), true) : null;

if ($qontoMode === 'mock' && is_array($mockCredentials) && $mockProxyPort > 0) {
	$changed = lab_set_const('MAIN_PROXY_USE', '1');
	$changed = lab_set_const('MAIN_PROXY_HOST', '127.0.0.1') || $changed;
	$changed = lab_set_const('MAIN_PROXY_PORT', (string) $mockProxyPort) || $changed;
	$changed = lab_set_const('QONTOSYNC_SLUG', $mockCredentials['slug']) || $changed;
	$changed = lab_set_const('QONTOSYNC_API_KEY', $mockCredentials['secret_key']) || $changed;
	$changed = lab_set_const('QONTOSYNC_SANDBOX_TOKEN', $mockCredentials['staging_token']) || $changed;
	if (getDolGlobalString('EINVOICING_PDP') === '') {
		$changed = lab_set_const('EINVOICING_PDP', 'QONTO') || $changed;
	}
	// Lignes des factures reçues importées en texte libre : sinon chaque produit doit exister dans Dolibarr
	// (réglage laissé tel quel s'il a déjà été choisi dans EInvoicing)
	if (getDolGlobalString('EINVOICING_IMPORT_AS_FREE_LINES') === '') {
		$changed = lab_set_const('EINVOICING_IMPORT_AS_FREE_LINES', '1') || $changed;
	}
	echo $changed ? "✅ QontoSync branché sur le faux serveur Qonto (proxy 127.0.0.1:".$mockProxyPort.")\n" : "✅ QontoSync déjà branché sur le faux serveur Qonto\n";

	// Comptes bancaires de la fausse base, solde initial calculé depuis la première transaction
	require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
	$organization = json_decode((string) file_get_contents($mockData.'/organization.json'), true);
	$transactions = json_decode((string) file_get_contents($mockData.'/transactions.json'), true);
	$refs = array('QONTO-MAIN', 'QONTO-EPARG', 'QONTO-OLD', 'QONTO-4', 'QONTO-5');
	foreach ($organization['bank_accounts'] as $i => $qontoAccount) {
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."bank_account WHERE iban_prefix = '".$db->escape($qontoAccount['iban'])."' AND entity = ".((int) $conf->entity);
		$resql = $db->query($sql);
		if ($resql && $db->num_rows($resql) > 0) {
			continue;
		}
		$first = null;
		foreach ($transactions as $t) {
			if ($t['bank_account_id'] === $qontoAccount['id'] && $t['status'] === 'completed' && ($first === null || $t['settled_at'] < $first['settled_at'])) {
				$first = $t;
			}
		}
		$opening = ($first === null) ? 0.0 : $first['settled_balance'] - ($first['side'] === 'credit' ? 1 : -1) * $first['amount'];
		$firstDay = ($first === null) ? dol_now() : (int) strtotime(substr($first['settled_at'], 0, 10).' 00:00:00 UTC');

		$account = new Account($db);
		$account->ref = $refs[$i] ?? 'QONTO-'.($i + 1);
		$account->label = 'Qonto '.$qontoAccount['name'];
		$account->bank = 'Qonto';
		$account->bic = $qontoAccount['bic'];
		$account->iban = $qontoAccount['iban'];
		$account->country_id = 1;
		$account->currency_code = $qontoAccount['currency'];
		$account->rappro = 1;
		$account->balance = (float) price2num($opening, 'MT');
		$account->date_solde = $firstDay - 86400;
		$account->owner_name = $organization['legal_name'] ?? $organization['name'];
		$id = $account->create($user);
		if ($id <= 0) {
			echo "❌ Compte ".$account->ref." impossible à créer : ".$account->error."\n";
			$error = 1;
			continue;
		}
		$account->type = Account::TYPE_CURRENT;
		$account->status = ($qontoAccount['status'] === 'closed') ? Account::STATUS_CLOSED : Account::STATUS_OPEN;
		$account->update($user);
		echo "✅ Compte bancaire ".$account->ref." créé (".$qontoAccount['iban'].", solde initial ".price($account->balance).")\n";
	}

	// Fournisseurs des factures de la fausse base : EInvoicing exige que le tiers d'une facture reçue existe déjà
	// (création automatique des tiers désactivée, comme conseillé). Retrouvés par leur numéro de TVA.
	require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
	$suppliers = array();
	foreach (json_decode((string) file_get_contents($mockData.'/supplier_invoices.json'), true) as $si) {
		$suppliers[$si['supplier_snapshot']['vat_number']] = $si['supplier_snapshot'];
	}
	foreach ($suppliers as $vat => $snapshot) {
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."societe WHERE tva_intra = '".$db->escape($vat)."' AND entity IN (".getEntity('societe').")";
		$resql = $db->query($sql);
		if ($resql && $db->num_rows($resql) > 0) {
			continue;
		}
		$soc = new Societe($db);
		$soc->name = $snapshot['name'];
		$soc->fournisseur = 1;
		$soc->client = 0;
		$soc->code_fournisseur = -1;	// Code attribué par la numérotation des tiers
		$soc->idprof1 = $snapshot['tin'];
		$soc->idprof2 = $snapshot['tin'].'00011';
		$soc->tva_intra = $vat;
		$soc->tva_assuj = 1;
		$soc->email = $snapshot['email'] ?? '';
		$soc->country_id = 1;
		$soc->status = 1;
		if ($soc->create($user) <= 0) {
			echo "❌ Fournisseur ".$snapshot['name']." impossible à créer : ".$soc->error.' '.implode(' ; ', $soc->errors)."\n";
			$error = 1;
			continue;
		}
		echo "✅ Fournisseur ".$snapshot['name']." créé (TVA ".$vat.")\n";
	}
} elseif ($qontoMode === 'real') {
	if (getDolGlobalString('MAIN_PROXY_HOST') === '127.0.0.1' && getDolGlobalInt('MAIN_PROXY_PORT') === $mockProxyPort) {
		foreach (array('MAIN_PROXY_USE', 'MAIN_PROXY_HOST', 'MAIN_PROXY_PORT') as $name) {
			dolibarr_del_const($db, $name, $conf->entity);
		}
		echo "✅ Proxy du faux serveur Qonto retiré\n";
	}
	if (is_array($mockCredentials) && getDolGlobalString('QONTOSYNC_SLUG') === $mockCredentials['slug']) {
		foreach (array('QONTOSYNC_SLUG', 'QONTOSYNC_API_KEY', 'QONTOSYNC_SANDBOX_TOKEN') as $name) {
			dolibarr_del_const($db, $name, $conf->entity);
		}
		echo "ℹ️  Identifiants du faux serveur retirés : saisissez de vrais identifiants dans la configuration de QontoSync\n";
	}
}

exit($error ? 1 : 0);
