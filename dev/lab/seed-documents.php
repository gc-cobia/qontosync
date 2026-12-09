<?php
/*
 * Crée dans le lab les documents de test de la modale avancée de rapprochement : les tiers TIERS TEST ALPHA et
 * TIERS TEST BETA (clients et fournisseurs), 11 factures et avoirs clients et 11 factures et avoirs fournisseurs,
 * datés du 01/10/2026 et validés. Chaque document a une seule ligne « Test » sans TVA : son total est le montant
 * à payer (négatif pour un avoir, et pour SI2610-0007).
 *
 * Usage, le lab démarré (dev/lab/up.sh) et vide de factures (par exemple juste après dev/lab/up.sh --reset) :
 *   dev/php/php dev/lab/seed-documents.php
 * Ne fait rien s'il existe déjà une facture client ou fournisseur. Passe par les classes de Dolibarr (création,
 * ligne, validation), comme l'interface : les références sont numérotées par Dolibarr (FA2610-0001, AV2610-0001,
 * SI2610-0001, SA2610-0001...).
 */

$htdocs = __DIR__ . '/var/dolibarr/htdocs';
if (!is_file($htdocs . '/master.inc.php')) {
	fwrite(STDERR, "❌ Erreur : lab absent ($htdocs). Lancez : dev/lab/up.sh\n");
	exit(1);
}
require_once $htdocs . '/master.inc.php';
require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';

/**
 * Arrête le script avec un message d'erreur
 *
 * @param string $message Message
 * @return never
 */
function fail(string $message)
{
	fwrite(STDERR, "❌ Erreur : $message\n");
	exit(1);
}

$login = getenv('LAB_ADMIN_LOGIN') ?: 'admin';
$user = new User($db);
if ($user->fetch(0, $login) <= 0) {
	fail("utilisateur $login introuvable");
}
$user->loadRights();

$count = (int) $db->getRow("SELECT COUNT(*) AS n FROM " . MAIN_DB_PREFIX . "facture")->n
	+ (int) $db->getRow("SELECT COUNT(*) AS n FROM " . MAIN_DB_PREFIX . "facture_fourn")->n;
if ($count > 0) {
	echo "ℹ️  Le lab contient déjà $count facture(s) : rien n'est créé. Pour repartir de zéro : dev/lab/up.sh --reset\n";
	exit(0);
}

/**
 * Tiers client et fournisseur, créé s'il n'existe pas
 *
 * @param DoliDB $db   Base
 * @param User   $user Utilisateur
 * @param string $name Nom du tiers
 * @return int         ID du tiers
 */
function thirdparty(DoliDB $db, User $user, string $name): int
{
	$soc = new Societe($db);
	if ($soc->fetch(0, $name) > 0) {
		return (int) $soc->id;
	}
	$soc->name = $name;
	$soc->client = 1;
	$soc->fournisseur = 1;
	$soc->status = 1;
	$soc->country_id = 1;
	$soc->code_client = -1;
	$soc->code_fournisseur = -1;
	if ($soc->create($user) <= 0) {
		fail("tiers $name : " . $soc->error . ' ' . implode(', ', $soc->errors));
	}
	return (int) $soc->id;
}

$thirdparties = array('A' => thirdparty($db, $user, 'TIERS TEST ALPHA'), 'B' => thirdparty($db, $user, 'TIERS TEST BETA'));
$date = dol_mktime(12, 0, 0, 10, 1, 2026);

// Documents clients, dans l'ordre de numérotation : tiers, type (0 facture, 2 avoir), montant (positif : Dolibarr
// rend négatives les lignes d'un avoir)
$customer = array(
	array('A', 0, 333.33), array('A', 0, 1000), array('A', 0, 1000), array('A', 0, 457.10), array('B', 0, 1000),
	array('B', 0, 200), array('B', 2, 150.71), array('A', 0, 2000), array('B', 0, 400), array('A', 2, 100), array('A', 0, 26.72),
);
foreach ($customer as [$tp, $type, $amount]) {
	$invoice = new Facture($db);
	$invoice->socid = $thirdparties[$tp];
	$invoice->type = $type;
	$invoice->date = $date;
	$invoice->date_lim_reglement = $date;
	if ($invoice->create($user) <= 0 || $invoice->addline('Test', $amount, 1, 0) <= 0 || $invoice->validate($user) <= 0) {
		fail('document client : ' . $invoice->error . ' ' . implode(', ', $invoice->errors));
	}
	$invoice->fetch($invoice->id);
	echo "✅ " . $invoice->ref . "\t" . ($tp === 'A' ? 'ALPHA' : 'BETA') . "\t" . price($invoice->total_ttc) . "\n";
}

// Documents fournisseurs : tiers, type, montant (négatif pour une facture négative), référence fournisseur
$supplier = array(
	array('A', 0, 830.99, 'S1-1'), array('B', 0, 100, 'S2-1'), array('B', 0, 80.79, 'S2-2'), array('B', 0, 50, 'S3-1'),
	array('B', 0, 20, 'S3-2'), array('B', 2, 6, 'S3-3'), array('A', 0, 60, 'S4-1'), array('A', 0, -1.40, 'S5-1'),
	array('A', 2, 2205.87, 'S6-1'), array('B', 2, 500, 'S7-1'), array('B', 0, 12.71, 'S7-2'),
);
foreach ($supplier as [$tp, $type, $amount, $refSupplier]) {
	$invoice = new FactureFournisseur($db);
	$invoice->socid = $thirdparties[$tp];
	$invoice->type = $type;
	$invoice->date = $date;
	$invoice->date_echeance = $date;
	$invoice->ref_supplier = $refSupplier;
	if ($invoice->create($user) <= 0 || $invoice->addline('Test', $amount, 0, 0, 0, 1) <= 0 || $invoice->validate($user) <= 0) {
		fail('document fournisseur ' . $refSupplier . ' : ' . $invoice->error . ' ' . implode(', ', $invoice->errors));
	}
	$invoice->fetch($invoice->id);
	echo "✅ " . $invoice->ref . " (" . $invoice->ref_supplier . ")\t" . ($tp === 'A' ? 'ALPHA' : 'BETA') . "\t" . price($invoice->total_ttc) . "\n";
}

echo "🎉 Documents de test créés : ouvrez la Recherche avancée d'une transaction (Rapprochement, novembre 2026).\n";
