<?php
/*
 * QontoSync faux serveur Qonto : génère la fausse base statique servie par le faux serveur (dev/qonto-mock/data/).
 *
 * La base est commitée : les tests s'appuient toujours sur les mêmes données. Ce script ne sert qu'à la refaire
 * quand on veut la changer ; il est déterministe (graine fixe, aucune date courante), une régénération sans
 * modification du script redonne exactement les mêmes fichiers.
 *
 * Usage : dev/php/php dev/qonto-mock/generate.php [dossier vide, au lieu de data/]
 * Prérequis : dev/einvoicing/ (python3 dev/setup/sync-refs.py --only einvoicing) pour sa bibliothèque horstoeko/zugferd,
 * qui écrit les factures électroniques Factur-X (PDF/A-3 avec XML CII embarqué).
 *
 * Contenu (dates fixes, de janvier 2025 au 30 novembre 2026) :
 *   - credentials.json : identifiants acceptés par le faux serveur (slug, clé secrète, jeton sandbox) ;
 *   - organization.json, labels.json, einvoicing_settings.json ;
 *   - transactions.json : transactions de 3 comptes (principal, épargne, compte clôturé), tous types d'opérations,
 *     soldes cohérents, en attente, refusées, contre-passée, en devises, avec TVA, étiquettes et justificatifs ;
 *   - statements.json et files/statements/ : un relevé PDF par compte et par mois ;
 *   - attachments.json et files/ : justificatifs et documents des factures fournisseurs ;
 *   - supplier_invoices.json et files/einvoices/ : factures fournisseurs (e-factures UBL et Factur-X, seuls formats
 *     distribués par Qonto, et PDF simples), tous statuts.
 * Les champs internes au faux serveur commencent par « _ » (chemin d'un fichier...) et ne sont jamais renvoyés.
 */

namespace QontoMock;

if (PHP_SAPI !== 'cli') {
	exit(1);
}

require_once __DIR__ . '/lib/Fake.php';

// Les bibliothèques d'EInvoicing (jms/serializer) ne sont pas encore à jour pour PHP 8.5 : dépréciations sans effet
error_reporting(E_ALL & ~E_DEPRECATED);

$autoload = dirname(__DIR__) . '/einvoicing/vendor/autoload.php';
if (!is_file($autoload)) {
	fwrite(STDERR, "❌ dev/einvoicing/ absent : lancez python3 dev/setup/sync-refs.py --only einvoicing\n");
	exit(1);
}
require_once $autoload;

use horstoeko\zugferd\ZugferdDocumentBuilder;
use horstoeko\zugferd\ZugferdDocumentPdfBuilder;
use horstoeko\zugferd\ZugferdProfiles;

class Generator
{
	const SEED = 20260101;
	const ORG_SLUG = 'qontosync-lab-4821';
	/** Fin de la période couverte : dernière date des données */
	const END = '2026-11-30 18:00:00';

	/** @var Fake */
	private $f;
	/** @var string Dossier de sortie */
	private $dir;
	/** @var array<string, mixed> */
	private $org = [];
	/** @var array<int, array<string, mixed>> Comptes bancaires (format API) */
	private $accounts = [];
	/** @var array<int, array<string, mixed>> */
	private $transactions = [];
	/** @var array<int, array<string, mixed>> */
	private $attachments = [];
	/** @var array<int, array<string, mixed>> */
	private $statements = [];
	/** @var array<int, array<string, mixed>> */
	private $supplierInvoices = [];
	/** @var array<string, array{id:string, name:string, parent_id:string|null}> */
	private $labels = [];
	/** @var array<string, array{id:string, name:string}> Catégories de trésorerie */
	private $cashflow = [];
	/** @var array<string, array<string, string>> Sous-catégories de flux de trésorerie */
	private $cashflowSub = [];
	/** @var array<string, string> Justificatif (chemin) déjà généré par commerçant */
	private $receiptFiles = [];
	/** @var string[] Membres de l'organisation (initiator_id) */
	private $members = [];
	/** @var string[] Cartes (card_id => 4 derniers chiffres) */
	private $cards = [];
	/** @var int Numéro de séquence des transaction_id */
	private $seq = 7000;

	public function __construct(string $dir)
	{
		$this->f = new Fake(self::SEED);
		$this->dir = $dir;
	}

	/** Horodatage UTC d'une date « Y-m-d H:i:s » */
	private static function ts(string $date): int
	{
		return (int) (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->getTimestamp();
	}

	/** Montant en euros (flottant) depuis des centimes */
	private static function eur(int $cents): float
	{
		return round($cents / 100, 2);
	}

	/** Montant texte « 1234.56 » (format des factures fournisseurs) */
	private static function dec(int $cents): string
	{
		return number_format($cents / 100, 2, '.', '');
	}

	/** Montant à la française pour les PDF */
	private static function fr(int $cents): string
	{
		return number_format($cents / 100, 2, ',', ' ') . ' €';
	}

	public function run(): void
	{
		$this->organization();
		$this->referenceData();
		$this->mainAccountTransactions();
		$this->savingsAccountTransactions();
		$this->closedAccountTransactions();
		$this->computeBalances();
		$this->statementsFiles();
		$this->supplierInvoicesData();
		$this->write();
	}

	/* ---------- Organisation et comptes ---------- */

	private function organization(): void
	{
		$siren = Fake::siren('91234567');
		$created = self::ts('2021-03-15 09:12:00');
		$this->org = [
			'id' => $this->f->uuid7($created * 1000),
			'name' => 'QontoSync Lab',
			'slug' => self::ORG_SLUG,
			'legal_name' => 'QONTOSYNC LAB SAS',
			'locale' => 'fr',
			'legal_share_capital' => 10000,
			'legal_country' => 'FR',
			'legal_registration_date' => '2021-03-15',
			'legal_form' => 'SAS',
			'legal_address' => '12 RUE DES TESTS, 75011 PARIS, FR',
			'legal_sector' => '6201Z',
			'contract_signed_at' => Fake::isoDate($created + 3600, 123),
			'legal_number' => $siren,
			'bank_accounts' => [],
			'_vat_number' => Fake::vatFr($siren),
		];
		$defs = [
			['Compte principal', '00001', '84210000101', true, 'active', 5250000],
			['Épargne', '00001', '84210000202', false, 'active', 2000000],
			['Ancien compte', '00001', '84210000303', false, 'closed', 320000],
		];
		foreach ($defs as $i => [$name, $branch, $account, $main, $status, $opening]) {
			$this->accounts[] = [
				'id' => $this->f->uuid7(($created + 86400 * ($i + 1)) * 1000),
				'slug' => self::ORG_SLUG . '-bank-account-' . ($i + 1),
				'iban' => Fake::ibanFr('16958', $branch, $account),
				'bic' => 'QNTOFRP1XXX',
				'currency' => 'EUR',
				'balance' => 0.0,
				'balance_cents' => 0,
				'authorized_balance' => 0.0,
				'authorized_balance_cents' => 0,
				'name' => $name,
				'updated_at' => '',
				'status' => $status,
				'main' => $main,
				'is_external_account' => false,
				'account_number' => null,
				'_opening_cents' => $opening,
			];
		}
		for ($i = 0; $i < 3; $i++) {
			$this->members[] = $this->f->uuid7(($created + 3600 * ($i + 2)) * 1000);
		}
		$this->cards = [$this->f->uuid7(($created + 7200) * 1000) => '4821', $this->f->uuid7(($created + 9000) * 1000) => '0937'];
	}

	private function referenceData(): void
	{
		foreach (['Frais généraux' => null, 'Projet Alpha' => null, 'Projet Beta' => null, 'Déplacements' => 'Frais généraux'] as $name => $parent) {
			$this->labels[$name] = ['id' => $this->f->uuid4(), 'name' => $name, 'parent_id' => $parent];
		}
		foreach ($this->labels as $name => $label) {
			if ($label['parent_id'] !== null) {
				$this->labels[$name]['parent_id'] = $this->labels[$label['parent_id']]['id'];
			}
		}
		foreach (['Ventes', 'Achats', 'Salaires', 'Impôts et taxes', 'Loyer', 'Logiciels', 'Déplacements', 'Banque', 'Trésorerie', 'Autres', 'Financement'] as $name) {
			$this->cashflow[$name] = ['id' => $this->f->uuid4(), 'name' => $name];
		}
		// Sous-catégories (cashflow_subcategory) : null quand la transaction n'est classée qu'au niveau de la catégorie
		foreach (['Hébergement' => 'Logiciels', 'Salaires nets' => 'Salaires', 'TVA' => 'Impôts et taxes', 'Remboursements' => 'Financement'] as $name => $category) {
			$this->cashflowSub[$name] = ['id' => $this->f->uuid4(), 'name' => $name, '_category' => $category];
		}
	}

	/* ---------- Transactions ---------- */

	/**
	 * Ajouter une transaction.
	 *
	 * @param int                  $account  Index du compte
	 * @param string               $type     operation_type
	 * @param string               $side     credit ou debit
	 * @param int                  $cents    Montant en centimes (positif)
	 * @param int                  $emitted  Horodatage d'émission
	 * L'ordre des clés est celui de l'exemple de la documentation (list-transactions, « Default »).
	 *
	 * @param array<string, mixed> $o        Options : label, counterparty, category, cashflow, cashflow_sub, status, reference, note,
	 *                                        nested (objet imbriqué), subject, vat_rate, local (devise, centimes), receipt
	 */
	private function tx(int $account, string $type, string $side, int $cents, int $emitted, array $o): void
	{
		$acc = $this->accounts[$account];
		$status = $o['status'] ?? 'completed';
		$settled = in_array($status, ['completed', 'reversed'], true) ? $emitted + ($o['settle_delay'] ?? $this->f->int(0, 2) * 86400 + $this->f->int(600, 20000)) : null;
		$createdMs = $this->f->int(100, 999);
		$subjects = [
			'card' => 'Card', 'transfer' => 'Transfer', 'income' => 'Income', 'direct_debit' => 'DirectDebit',
			'direct_debit_collection' => 'DirectDebitCollection', 'cheque' => 'Check', 'qonto_fee' => 'BillingTransfer',
			'account_remuneration' => 'AccountRemuneration', 'swift_income' => 'SwiftIncome', 'pay_later' => 'FinancingIncome',
			'financing_installment' => 'FinancingInstallment', 'direct_debit_hold' => 'DirectDebitHold',
		];
		$sub = isset($o['cashflow_sub']) ? $this->cashflowSub[$o['cashflow_sub']] : null;
		if ($sub !== null) {
			$o['cashflow'] = $sub['_category'];
			unset($sub['_category']);
		}
		$this->seq++;
		$t = [
			'id' => $this->f->uuid7($emitted * 1000 + $createdMs),
			'transaction_id' => self::ORG_SLUG . '-' . $this->seq,
			'amount' => self::eur($cents),
			'amount_cents' => $cents,
			'settled_balance' => null,
			'settled_balance_cents' => null,
			'attachment_ids' => [],
			'logo' => $o['logo'] ?? new \stdClass(),
			'local_amount' => self::eur($o['local'][1] ?? $cents),
			'local_amount_cents' => $o['local'][1] ?? $cents,
			'side' => $side,
			'operation_type' => $type,
			'currency' => 'EUR',
			'local_currency' => $o['local'][0] ?? 'EUR',
			'label' => $o['label'],
			'settled_at' => $settled !== null ? Fake::isoDate($settled) : null,
			'emitted_at' => Fake::isoDate($emitted),
			'created_at' => Fake::isoDate($emitted, $createdMs),
			'updated_at' => Fake::isoDate($settled ?? $emitted),
			'status' => $status,
			'note' => $o['note'] ?? null,
			'reference' => $o['reference'] ?? null,
			'vat_amount' => null,
			'vat_amount_cents' => null,
			'vat_rate' => null,
			'initiator_id' => ($side === 'debit' && in_array($type, ['card', 'transfer'], true)) ? $this->f->pick($this->members) : null,
			'label_ids' => [],
			'attachment_lost' => false,
			'attachment_required' => ($side === 'debit' && in_array($type, ['card', 'transfer', 'direct_debit'], true)),
			'card_last_digits' => null,
			'category' => $o['category'] ?? ($side === 'credit' ? 'other_income' : 'other_expense'),
			'cashflow_category' => isset($o['cashflow']) ? $this->cashflow[$o['cashflow']] : null,
			'cashflow_subcategory' => $sub,
			'card_id' => null,
			'subject_type' => $o['subject'] ?? $subjects[$type],
			'bank_account_id' => $acc['id'],
			'is_external_transaction' => false,
			'clean_counterparty_name' => $o['counterparty'] ?? $o['label'],
			'_account' => $account,
			'_ts' => $emitted,
			'_settled_ts' => $settled,
		];
		if ($type === 'card') {
			$t['card_id'] = $this->f->pick(array_keys($this->cards));
			$t['card_last_digits'] = $this->cards[$t['card_id']];
		}
		if (!empty($o['vat_rate'])) {
			// TVA incluse dans le montant
			$rate = (float) $o['vat_rate'];
			$vat = (int) round($cents - $cents / (1 + $rate / 100));
			$t['vat_amount'] = self::eur($vat);
			$t['vat_amount_cents'] = $vat;
			$t['vat_rate'] = $rate;
			$t['_vat_details'] = ['items' => [[
				'amount' => self::eur($vat), 'amount_cents' => $vat,
				'amount_excluding_vat' => self::eur($cents - $vat), 'amount_excluding_vat_cents' => $cents - $vat,
				'rate' => $rate,
			]]];
		}
		foreach ($o['nested'] ?? [] as $key => $value) {
			$t[$key] = $value;
		}
		if (!empty($o['labels'])) {
			foreach ((array) $o['labels'] as $name) {
				$t['label_ids'][] = $this->labels[$name]['id'];
			}
		}
		if (!empty($o['receipt'])) {
			$t['attachment_ids'][] = $this->receipt($t, (string) $o['receipt']);
		}
		$this->transactions[] = $t;
	}

	/**
	 * Justificatif d'une transaction (un PDF par commerçant, partagé par ses transactions).
	 *
	 * @param array<string, mixed> $t     Transaction
	 * @param string               $title Libellé du justificatif
	 * @return string                     Identifiant de la pièce jointe
	 */
	private function receipt(array $t, string $title): string
	{
		$key = preg_replace('/[^a-z0-9]+/', '-', strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT', $t['clean_counterparty_name'])));
		if (!isset($this->receiptFiles[$key])) {
			$path = 'files/receipts/' . trim($key, '-') . '.pdf';
			$this->saveFile($path, Fake::pdf([[
				$title,
				'Commerçant : ' . $t['clean_counterparty_name'],
				'Document de test généré pour le faux serveur Qonto de QontoSync.',
				'Ce justificatif est partagé par toutes les transactions de ce commerçant.',
			]], $title));
			$this->receiptFiles[$key] = $path;
		}
		$created = $t['_ts'] + $this->f->int(3600, 86400 * 3);
		$name = 'justificatif-' . trim((string) $key, '-') . '.pdf';
		$a = [
			'id' => $this->f->uuid7($created * 1000 + $this->f->int(0, 999)),
			'created_at' => Fake::isoDate($created),
			'file_name' => $name,
			'file_size' => (string) filesize($this->dir . '/' . $this->receiptFiles[$key]),
			'file_content_type' => 'application/pdf',
			'_path' => $this->receiptFiles[$key],
		];
		// Toujours présente, comme dans l'exemple de la documentation (y compris au statut « unavailable »)
		$a['probative_attachment'] = [
			'status' => $this->f->chance(50) ? 'available' : 'unavailable',
			'file_name' => preg_replace('/\.pdf$/', '_probative.pdf', $name),
			'file_content_type' => 'application/pdf',
			'file_size' => $a['file_size'],
			'_path' => $this->receiptFiles[$key],
		];
		$this->attachments[] = $a;
		return $a['id'];
	}

	/** Objet imbriqué d'un virement ou prélèvement */
	private static function counterpart(string $iban, string $bic, ?string $mandate = null): array
	{
		$n = [
			'counterparty_account_number' => $iban,
			'counterparty_account_number_format' => 'IBAN',
			'counterparty_bank_identifier' => $bic,
			'counterparty_bank_identifier_format' => 'SWIFT_BIC',
		];
		if ($mandate !== null) {
			$n['unique_mandate_reference'] = $mandate;
		}
		return $n;
	}

	/** IBAN français pseudo-aléatoire d'une autre banque */
	private function otherIban(string $bank): string
	{
		return Fake::ibanFr($bank, sprintf('%05d', $this->f->int(1, 99999)), sprintf('%011d', $this->f->int(1, 2147483647)));
	}

	/** Mois couverts : [année, mois] */
	private static function months(string $from, string $to): array
	{
		$out = [];
		$d = new \DateTimeImmutable($from . '-01', new \DateTimeZone('UTC'));
		$end = new \DateTimeImmutable($to . '-01', new \DateTimeZone('UTC'));
		while ($d <= $end) {
			$out[] = [(int) $d->format('Y'), (int) $d->format('n')];
			$d = $d->modify('+1 month');
		}
		return $out;
	}

	/** Horodatage d'un jour du mois, heure de bureau pseudo-aléatoire */
	private function day(int $y, int $m, int $d): int
	{
		$d = min($d, (int) gmdate('t', gmmktime(0, 0, 0, $m, 1, $y)));
		return gmmktime($this->f->int(7, 18), $this->f->int(0, 59), $this->f->int(0, 59), $m, $d, $y);
	}

	private function mainAccountTransactions(): void
	{
		$clients = [
			['SARL DUPONT BATIMENT', '30004'], ['MAIRIE DE LYON', '30001'], ['ATELIER GIRAUD', '10278'],
			['SAS NOVA CONSEIL', '30003'], ['BOULANGERIE MARTIN', '13807'], ['CABINET LEROY AVOCATS', '30066'],
		];
		foreach ($clients as $i => $c) {
			$clients[$i][2] = $this->otherIban($c[1]);
		}
		$merchants = [
			// libellé, nom, catégorie, trésorerie, TVA, plage (centimes), devise étrangère
			['AMAZON EU SARL', 'Amazon', 'it_and_electronics', 'Achats', 20, [1590, 18990], null],
			['SNCF CONNECT', 'SNCF Connect', 'transport', 'Déplacements', 10, [2900, 14800], null],
			['TOTALENERGIES', 'TotalEnergies', 'gas_station', 'Déplacements', 20, [4500, 9800], null],
			['LE PETIT BISTRO PARIS', 'Le Petit Bistro', 'restaurant_and_bar', 'Déplacements', 10, [1650, 8900], null],
			['OVH SAS', 'OVHcloud', 'online_service', 'Logiciels', 20, [599, 4799], null],
			['GITHUB', 'GitHub', 'online_service', 'Logiciels', 0, [400, 2100], 'USD'],
			['NOTION LABS', 'Notion', 'online_service', 'Logiciels', 0, [800, 1600], 'USD'],
			['BUREAU VALLEE', 'Bureau Vallée', 'office_supply', 'Achats', 20, [890, 12900], null],
			['HOTEL IBIS LYON', 'Ibis', 'hotel_and_lodging', 'Déplacements', 10, [6900, 15900], null],
			['MONOPRIX', 'Monoprix', 'food_and_grocery', 'Autres', 5.5, [450, 6900], null],
		];
		$suppliers = [
			['AUDIT & CO EXPERTISE', 'legal_and_accounting', 'Achats', '30004', [90000, 180000]],
			['IMPRIMERIE MODERNE', 'marketing', 'Achats', '10907', [25000, 120000]],
			['TRANSPORTS RAPIDES', 'logistics', 'Achats', '30003', [18000, 64000]],
		];
		foreach ($suppliers as $i => $s) {
			$suppliers[$i][5] = $this->otherIban($s[3]);
		}
		$landlord = ['SCI LES BUREAUX', $this->otherIban('30002'), 'CRLYFRPPXXX'];
		$employees = [['Jean MARTIN', 298000], ['Sophie BERNARD', 265000], ['Karim HADDAD', 241000]];
		foreach ($employees as $i => $e) {
			$employees[$i][2] = $this->otherIban($this->f->pick(['30004', '30003', '10278', '20041']));
		}
		$debits = [
			['URSSAF ILE DE FRANCE', 'tax', 'Impôts et taxes', 'FR26ZZZ001234', 5, [320000, 460000]],
			['EDF ENTREPRISES', 'utility', 'Autres', 'FR95ZZZ456789', 12, [9800, 21500]],
			['AXA FRANCE IARD', 'insurance', 'Autres', 'FR83ZZZ998877', 8, [6400, 6400]],
		];
		$savings = $this->accounts[1];
		$invoiceNo = 1;
		$supplierInvoiceNo = 100;

		foreach (self::months('2025-01', '2026-11') as [$y, $m]) {
			$last = ($y === 2026 && $m === 11);
			// Encaissements clients (virements), avec la référence de la facture
			for ($i = 0, $n = $this->f->int(4, 7); $i < $n; $i++) {
				$c = $this->f->pick($clients);
				$ref = sprintf('FA%d-%04d', $y, $invoiceNo++);
				$this->tx(0, 'income', 'credit', $this->f->int(45000, 960000), $this->day($y, $m, $this->f->int(2, 28)), [
					'label' => $c[0], 'reference' => $ref, 'category' => 'sales', 'cashflow' => 'Ventes',
					'nested' => ['income' => self::counterpart($c[2], 'BNPAFRPPXXX')],
					'labels' => $this->f->chance(30) ? ['Projet Alpha'] : [],
				]);
			}
			// Paiements par carte
			for ($i = 0, $n = $this->f->int(9, 15); $i < $n; $i++) {
				[$label, $name, $cat, $cash, $vat, $range, $currency] = $this->f->pick($merchants);
				$cents = $this->f->int($range[0], $range[1]);
				$o = [
					'label' => $label, 'counterparty' => $name, 'category' => $cat, 'cashflow' => $cash,
					'vat_rate' => $vat, 'labels' => $cash === 'Déplacements' ? ['Déplacements'] : [],
					'receipt' => $this->f->chance(55) ? 'Reçu ' . $name : null,
					'logo' => $this->f->chance(50) ? ['small' => 'https://qonto.com/logos/' . strtolower(str_replace(' ', '-', $name)) . '-small.png', 'medium' => 'https://qonto.com/logos/' . strtolower(str_replace(' ', '-', $name)) . '-medium.png'] : null,
				];
				if ($o['logo'] === null) {
					unset($o['logo']);
				}
				if ($currency !== null) {
					$local = (int) round($cents * 1.08);
					$o['local'] = [$currency, $local];
				}
				$this->tx(0, 'card', 'debit', $cents, $this->day($y, $m, $this->f->int(1, 28)), $o);
			}
			// Loyer, fournisseurs, salaires, prélèvements, frais Qonto
			$this->tx(0, 'transfer', 'debit', 185000, $this->day($y, $m, 3), [
				'label' => $landlord[0], 'reference' => sprintf('LOYER %02d/%d', $m, $y), 'category' => 'office_rental', 'cashflow' => 'Loyer',
				'nested' => ['transfer' => self::counterpart($landlord[1], $landlord[2])], 'labels' => ['Frais généraux'],
			]);
			for ($i = 0, $n = $this->f->int(1, 3); $i < $n; $i++) {
				$s = $this->f->pick($suppliers);
				$this->tx(0, 'transfer', 'debit', $this->f->int($s[4][0], $s[4][1]), $this->day($y, $m, $this->f->int(5, 27)), [
					'label' => $s[0], 'reference' => sprintf('Facture F-%d-%03d', $y, $supplierInvoiceNo++), 'category' => $s[1], 'cashflow' => $s[2],
					'nested' => ['transfer' => self::counterpart($s[5], 'AGRIFRPPXXX')],
					'receipt' => $this->f->chance(70) ? 'Facture ' . $s[0] : null,
				]);
			}
			foreach ($employees as [$name, $salary, $iban]) {
				$this->tx(0, 'transfer', 'debit', $salary + $this->f->int(-5000, 5000), $this->day($y, $m, 28), [
					'label' => 'Salaire ' . $name, 'counterparty' => $name, 'reference' => sprintf('SALAIRE %02d/%d', $m, $y),
					'category' => 'salary', 'cashflow_sub' => 'Salaires nets', 'nested' => ['transfer' => self::counterpart($iban, 'BNPAFRPPXXX')],
				]);
			}
			foreach ($debits as [$label, $cat, $cash, $ics, $dom, $range]) {
				$this->tx(0, 'direct_debit', 'debit', $this->f->int($range[0], $range[1]), $this->day($y, $m, $dom), [
					'label' => $label, 'category' => $cat, 'cashflow' => $cash, 'reference' => $ics . ' ' . sprintf('%02d%d', $m, $y),
					'nested' => ['direct_debit' => self::counterpart($this->otherIban('30004'), 'BNPAFRPPXXX', sprintf('++%s%05d', substr($ics, 7), $m))],
				]);
			}
			if ($m % 3 === 0) {
				$this->tx(0, 'direct_debit', 'debit', $this->f->int(150000, 420000), $this->day($y, $m, 20), [
					'label' => 'DGFIP TVA', 'category' => 'tax', 'cashflow_sub' => 'TVA', 'reference' => sprintf('TVA T%d %d', intdiv($m, 3), $y),
					'nested' => ['direct_debit' => self::counterpart(Fake::ibanFr('30001', '00064', '00000201234'), 'BDFEFRPPCCT', sprintf('DGFIP%d%02d', $y, $m))],
				]);
			}
			$this->tx(0, 'qonto_fee', 'debit', 2900, gmmktime(2, 0, 0, $m, 1, $y), [
				'label' => 'Qonto', 'counterparty' => 'Qonto', 'category' => 'fees', 'cashflow' => 'Banque', 'note' => 'Abonnement Essential',
			]);
			// Épargne : virement mensuel vers le compte épargne
			$this->tx(0, 'transfer', 'debit', 100000, $this->day($y, $m, 10), [
				'label' => 'Virement vers Épargne', 'counterparty' => 'QONTOSYNC LAB SAS', 'subject' => 'Transfer', 'category' => 'treasury_and_interco',
				'cashflow' => 'Trésorerie', 'reference' => sprintf('EPARGNE %02d/%d', $m, $y), 'nested' => ['transfer' => self::counterpart($savings['iban'], 'QNTOFRP1XXX')],
			]);
			// Chèques et prélèvements encaissés de temps en temps
			if ($this->f->chance(40)) {
				$c = $this->f->pick($clients);
				$this->tx(0, 'cheque', 'credit', $this->f->int(12000, 250000), $this->day($y, $m, $this->f->int(3, 26)), [
					'label' => 'Remise de chèque', 'counterparty' => $c[0], 'category' => 'sales', 'cashflow' => 'Ventes',
					'nested' => ['check' => ['check_number' => sprintf('%07d', $this->f->int(1000000, 9999999)), 'check_key' => sprintf('%02d', $this->f->int(0, 96))]],
					'reference' => sprintf('FA%d-%04d', $y, $invoiceNo++),
				]);
			}
			if ($this->f->chance(50)) {
				$c = $this->f->pick($clients);
				$this->tx(0, 'direct_debit_collection', 'credit', $this->f->int(9900, 49900), $this->day($y, $m, 15), [
					'label' => 'Prélèvement ' . $c[0], 'counterparty' => $c[0], 'category' => 'sales', 'cashflow' => 'Ventes', 'reference' => sprintf('ABONNEMENT %02d/%d', $m, $y),
					'nested' => ['direct_debit_collection' => self::counterpart($c[2], 'CEPAFRPP751', sprintf('QSLAB-MANDAT-%04d', $this->f->int(1, 9999)))],
				]);
			}
			// Cas particuliers : carte refusée, virement contre-passé, virement international
			if ($this->f->chance(25)) {
				$this->tx(0, 'card', 'debit', $this->f->int(20000, 90000), $this->day($y, $m, $this->f->int(1, 28)), [
					'label' => 'APPLE STORE', 'counterparty' => 'Apple', 'category' => 'hardware_and_equipment', 'status' => 'declined',
				]);
			}
			if ($y === 2025 && $m === 6) {
				$s = $suppliers[1];
				$this->tx(0, 'transfer', 'debit', 48000, $this->day($y, $m, 12), [
					'label' => $s[0], 'reference' => 'Facture F-2025-ERREUR', 'category' => $s[1], 'status' => 'reversed',
					'note' => 'IBAN du bénéficiaire erroné', 'nested' => ['transfer' => self::counterpart($s[5], 'AGRIFRPPXXX')],
				]);
			}
			if ($m === 4 || $m === 10) {
				$iban = Fake::iban('DE', '370400440532013000');
				$this->tx(0, 'swift_income', 'credit', $this->f->int(300000, 900000), $this->day($y, $m, 18), [
					'label' => 'MUELLER GMBH', 'counterparty' => 'Müller GmbH', 'category' => 'sales', 'cashflow' => 'Ventes', 'reference' => sprintf('INV-DE-%d-%02d', $y, $m),
					'nested' => ['swift_income' => self::counterpart($iban, 'COBADEFFXXX')],
				]);
			}
			// Financement d'un achat (pay_later) remboursé en 3 échéances (financing_installment)
			if ($y === 2026 && $m === 3) {
				$this->tx(0, 'pay_later', 'credit', 600000, $this->day($y, $m, 10), [
					'label' => 'Qonto Financement', 'counterparty' => 'Qonto', 'category' => 'finance', 'cashflow' => 'Financement', 'reference' => 'FINANCEMENT 2026-03',
				]);
			}
			if ($y === 2026 && $m >= 4 && $m <= 6) {
				$this->tx(0, 'financing_installment', 'debit', 203000, $this->day($y, $m, 10), [
					'label' => 'Qonto Financement - échéance', 'counterparty' => 'Qonto', 'category' => 'finance', 'cashflow_sub' => 'Remboursements',
					'reference' => sprintf('FINANCEMENT 2026-03 %d/3', $m - 3),
					'nested' => ['financing_installment' => ['total_installments_number' => 3, 'current_installment_number' => $m - 3]],
				]);
			}
			// Remboursement de l'usage de la carte à débit différé de septembre
			if ($y === 2026 && $m === 10) {
				$this->tx(0, 'financing_installment', 'debit', 81240, $this->day($y, $m, 5), [
					'label' => 'Carte à débit différé - septembre 2026', 'counterparty' => 'Qonto', 'category' => 'finance', 'cashflow_sub' => 'Remboursements',
					'nested' => [
						'financing_installment' => ['total_installments_number' => 1, 'current_installment_number' => 1],
						'deferred_debit_card_repayment' => [
							'period_start' => '2026-09-01T00:00:00.000Z', 'period_end' => '2026-10-01T00:00:00.000Z',
							'capital_amount' => 812.4, 'accumulated_fees_amount' => 0, 'total_transactions_count' => 14,
						],
					],
				]);
			}
			// Retenue sur les prélèvements encaissés (direct_debit_hold), puis sa libération
			if ($y === 2026 && ($m === 9 || $m === 10)) {
				$this->tx(0, 'direct_debit_hold', $m === 9 ? 'debit' : 'credit', 15000, $this->day($y, $m, $m === 9 ? 16 : 16), [
					'label' => $m === 9 ? 'Retenue prélèvements SEPA' : 'Libération retenue prélèvements SEPA', 'counterparty' => 'Qonto',
					'category' => 'treasury_and_interco', 'cashflow' => 'Trésorerie', 'nested' => ['direct_debit_hold' => ['guarding_rate' => '0.1']],
				]);
			}
			// Fin de période : opérations en attente
			if ($last) {
				foreach ([[29, 'AMAZON EU SARL', 'Amazon', 4990], [30, 'LE PETIT BISTRO PARIS', 'Le Petit Bistro', 3450]] as [$d, $label, $name, $cents]) {
					$this->tx(0, 'card', 'debit', $cents, gmmktime(12, 30, 0, 11, $d, 2026), ['label' => $label, 'counterparty' => $name, 'status' => 'pending', 'category' => 'other_expense']);
				}
				$c = $clients[0];
				$this->tx(0, 'income', 'credit', 128000, gmmktime(16, 5, 0, 11, 30, 2026), [
					'label' => $c[0], 'reference' => sprintf('FA2026-%04d', $invoiceNo++), 'status' => 'pending', 'category' => 'sales',
					'nested' => ['income' => self::counterpart($c[2], 'BNPAFRPPXXX')],
				]);
			}
		}
	}

	private function savingsAccountTransactions(): void
	{
		$main = $this->accounts[0];
		foreach (self::months('2025-01', '2026-11') as [$y, $m]) {
			// Contrepartie du virement mensuel du compte principal (même jour)
			$out = null;
			foreach ($this->transactions as $t) {
				if ($t['_account'] === 0 && $t['reference'] === sprintf('EPARGNE %02d/%d', $m, $y)) {
					$out = $t;
				}
			}
			$this->tx(1, 'income', 'credit', 100000, (int) $out['_ts'] + 5, [
				'label' => 'QONTOSYNC LAB SAS', 'subject' => 'Income', 'category' => 'treasury_and_interco', 'cashflow' => 'Trésorerie',
				'reference' => $out['reference'], 'nested' => ['income' => self::counterpart($main['iban'], 'QNTOFRP1XXX')],
				'settle_delay' => (int) $out['_settled_ts'] - (int) $out['_ts'],
			]);
			if ($m % 3 === 0) {
				$this->tx(1, 'account_remuneration', 'credit', $this->f->int(4000, 9000), gmmktime(3, 0, 0, $m, (int) gmdate('t', gmmktime(0, 0, 0, $m, 1, $y)), $y), [
					'label' => 'Rémunération du compte', 'counterparty' => 'Qonto', 'category' => 'other_income', 'cashflow' => 'Banque', 'settle_delay' => 0,
				]);
			}
		}
	}

	private function closedAccountTransactions(): void
	{
		$main = $this->accounts[0];
		foreach (self::months('2025-01', '2025-05') as [$y, $m]) {
			for ($i = 0, $n = $this->f->int(2, 4); $i < $n; $i++) {
				$this->tx(2, 'card', 'debit', $this->f->int(990, 8900), $this->day($y, $m, $this->f->int(1, 28)), [
					'label' => 'OVH SAS', 'counterparty' => 'OVHcloud', 'category' => 'online_service', 'cashflow_sub' => 'Hébergement', 'vat_rate' => 20,
				]);
			}
			$this->tx(2, 'qonto_fee', 'debit', 900, gmmktime(2, 0, 0, $m, 1, $y), ['label' => 'Qonto', 'counterparty' => 'Qonto', 'category' => 'fees', 'cashflow' => 'Banque']);
		}
		// Clôture : le solde restant part vers le compte principal (montant calculé après les soldes)
		$this->tx(2, 'transfer', 'debit', 1, gmmktime(10, 0, 0, 6, 16, 2025), [
			'label' => 'Clôture du compte', 'counterparty' => 'QONTOSYNC LAB SAS', 'category' => 'treasury_and_interco', 'cashflow' => 'Trésorerie',
			'reference' => 'CLOTURE', 'nested' => ['transfer' => self::counterpart($main['iban'], 'QNTOFRP1XXX')], 'settle_delay' => 60,
		]);
	}

	/**
	 * Soldes : settled_balance après chaque transaction réglée, dans l'ordre de règlement. Le virement de clôture
	 * reçoit le solde restant du compte clôturé, et sa contrepartie est ajoutée au compte principal.
	 */
	private function computeBalances(): void
	{
		// Montant du virement de clôture = solde du compte clôturé avant lui
		$closingIdx = null;
		$balance = $this->accounts[2]['_opening_cents'];
		$closed = array_filter($this->transactions, static fn($t) => $t['_account'] === 2);
		uasort($closed, static fn($a, $b) => [$a['_settled_ts'] ?? PHP_INT_MAX, $a['id']] <=> [$b['_settled_ts'] ?? PHP_INT_MAX, $b['id']]);
		foreach ($closed as $i => $t) {
			if ($t['reference'] === 'CLOTURE') {
				$closingIdx = $i;
				break;
			}
			if ($t['status'] === 'completed') {
				$balance += ($t['side'] === 'credit' ? 1 : -1) * $t['amount_cents'];
			}
		}
		$this->transactions[$closingIdx]['amount_cents'] = $balance;
		$this->transactions[$closingIdx]['amount'] = self::eur($balance);
		$this->transactions[$closingIdx]['local_amount_cents'] = $balance;
		$this->transactions[$closingIdx]['local_amount'] = self::eur($balance);
		$closing = $this->transactions[$closingIdx];
		$this->tx(0, 'income', 'credit', $balance, (int) $closing['_ts'] + 30, [
			'label' => 'QONTOSYNC LAB SAS', 'category' => 'treasury_and_interco', 'cashflow' => 'Trésorerie', 'reference' => 'CLOTURE',
			'nested' => ['income' => self::counterpart($this->accounts[2]['iban'], 'QNTOFRP1XXX')], 'settle_delay' => 60,
		]);

		usort($this->transactions, static fn($a, $b) => [$a['_ts'], $a['id']] <=> [$b['_ts'], $b['id']]);
		foreach ($this->accounts as $k => $acc) {
			$balance = $acc['_opening_cents'];
			$pending = 0;
			$lastUpdate = 0;
			$order = [];
			foreach ($this->transactions as $i => $t) {
				if ($t['_account'] !== $k) {
					continue;
				}
				if ($t['_settled_ts'] !== null) {
					$order[$i] = $t['_settled_ts'];
				} elseif ($t['status'] === 'pending' && $t['side'] === 'debit') {
					$pending += $t['amount_cents'];
				}
				$lastUpdate = max($lastUpdate, (int) ($t['_settled_ts'] ?? $t['_ts']));
			}
			asort($order);
			foreach (array_keys($order) as $i) {
				$t = $this->transactions[$i];
				if ($t['status'] === 'completed') {
					$balance += ($t['side'] === 'credit' ? 1 : -1) * $t['amount_cents'];
				}
				$this->transactions[$i]['settled_balance_cents'] = $balance;
				$this->transactions[$i]['settled_balance'] = self::eur($balance);
			}
			$this->accounts[$k]['balance_cents'] = $balance;
			$this->accounts[$k]['balance'] = self::eur($balance);
			$this->accounts[$k]['authorized_balance_cents'] = $balance - $pending;
			$this->accounts[$k]['authorized_balance'] = self::eur($balance - $pending);
			$this->accounts[$k]['updated_at'] = Fake::isoDate($lastUpdate);
		}
	}

	/* ---------- Relevés ---------- */

	private function statementsFiles(): void
	{
		foreach ($this->accounts as $k => $acc) {
			$period = ($k === 2) ? ['2025-01', '2025-06'] : ['2025-01', '2026-10'];
			$opening = $acc['_opening_cents'];
			foreach (self::months($period[0], $period[1]) as [$y, $m]) {
				$from = gmmktime(0, 0, 0, $m, 1, $y);
				$to = gmmktime(0, 0, 0, $m + 1, 1, $y);
				$lines = [];
				$closing = $opening;
				$credits = 0;
				$debits = 0;
				$rows = array_filter($this->transactions, static fn($t) => $t['_account'] === $k && $t['status'] === 'completed' && $t['_settled_ts'] >= $from && $t['_settled_ts'] < $to);
				usort($rows, static fn($a, $b) => [$a['_settled_ts'], $a['id']] <=> [$b['_settled_ts'], $b['id']]);
				foreach ($rows as $t) {
					$signed = ($t['side'] === 'credit' ? 1 : -1) * $t['amount_cents'];
					$closing += $signed;
					$signed > 0 ? $credits += $signed : $debits -= $signed;
					$lines[] = gmdate('d/m/Y', (int) $t['_settled_ts']) . '   ' . mb_strimwidth($t['label'], 0, 45, '…') . '   ' . ($signed > 0 ? '+' : '-') . self::fr(abs($signed));
				}
				$label = sprintf('%02d-%d', $m, $y);
				$pages = [];
				$header = [
					'Relevé de compte — ' . $label,
					$this->org['legal_name'] . ' — ' . $acc['name'],
					'IBAN : ' . trim(chunk_split($acc['iban'], 4, ' ')) . '   BIC : ' . $acc['bic'],
					'Solde au ' . gmdate('d/m/Y', $from) . ' : ' . self::fr($opening),
					'Total des crédits : ' . self::fr($credits) . '   Total des débits : ' . self::fr($debits),
					'Solde au ' . gmdate('d/m/Y', $to - 86400) . ' : ' . self::fr($closing),
					'',
				];
				foreach (array_chunk($lines, 45) ?: [[]] as $p => $chunk) {
					$pages[] = array_merge($p === 0 ? $header : ['Relevé de compte — ' . $label . ' (suite)', ''], $chunk);
				}
				$file = sprintf('files/statements/%s-%d-%02d.pdf', $acc['slug'], $y, $m);
				$this->saveFile($file, Fake::pdf($pages, 'Relevé ' . $label . ' ' . $acc['name']));
				$created = $to + 3 * 3600;
				$this->statements[] = [
					'id' => $this->f->uuid7($created * 1000 + $k),
					'bank_account_id' => $acc['id'],
					'period' => $label,
					'file' => [
						'file_name' => sprintf('releve-%s-%d-%02d.pdf', self::ORG_SLUG, $y, $m),
						'file_content_type' => 'application/pdf',
						'file_size' => filesize($this->dir . '/' . $file),
						'_path' => $file,
					],
					'_opening_cents' => $opening,
					'_closing_cents' => $closing,
				];
				$opening = $closing;
			}
		}
	}

	/* ---------- Factures fournisseurs ---------- */

	private function supplierInvoicesData(): void
	{
		$buyer = [
			'name' => $this->org['legal_name'], 'siren' => $this->org['legal_number'], 'vat' => $this->org['_vat_number'],
			'street' => '12 rue des Tests', 'zip' => '75011', 'city' => 'Paris',
		];
		$suppliers = [];
		foreach ([
			['SCI LES BUREAUX', '41122334', '4 place Bellecour', '69002', 'Lyon', 'CRLYFRPPXXX', '30002'],
			['OVH SAS', '42476141', '2 rue Kellermann', '59100', 'Roubaix', 'CMCIFR2AXXX', '30066'],
			['AUDIT & CO EXPERTISE', '50233445', '18 avenue de la République', '75011', 'Paris', 'BNPAFRPPXXX', '30004'],
			['IMPRIMERIE MODERNE', '38899001', '7 rue Gutenberg', '33000', 'Bordeaux', 'AGRIFRPPXXX', '10907'],
			['TRANSPORTS RAPIDES', '45566778', 'ZI des Peupliers', '13127', 'Vitrolles', 'SOGEFRPPXXX', '30003'],
			['FOURNITURES PRO DIRECT', '52200113', '3 allée des Artisans', '44300', 'Nantes', 'CEPAFRPP444', '14445'],
		] as [$name, $siren8, $street, $zip, $city, $bic, $bank]) {
			$siren = Fake::siren($siren8);
			$suppliers[] = [
				'id' => $this->f->uuid4(), 'name' => $name, 'siren' => $siren, 'vat' => Fake::vatFr($siren),
				'street' => $street, 'zip' => $zip, 'city' => $city, 'iban' => $this->otherIban($bank), 'bic' => $bic,
				'email' => 'factures@' . trim(preg_replace('/[^a-z]+/', '-', strtolower($name)), '-') . '.example',
			];
		}
		[$sci, $ovh, $audit, $print, $transport, $supplies] = $suppliers;

		// Montants HT en centimes par ligne ; TVA 20 % sauf indication
		$defs = [
			// format, statut, fournisseur, n° facture, date d'émission, lignes [libellé, qté, PU HT], options.
			// Qonto ne distribue les factures électroniques reçues qu'en UBL ou en Factur-X (jamais en CII seul).
			['facturx', 'to_review', $sci, 'LOY-2026-11', '2026-11-01', [['Loyer bureaux novembre 2026', 1, 154167]], []],
			['ubl', 'to_review', $ovh, 'FR56789012', '2026-11-05', [['Serveur VPS Elite', 1, 2499], ['Nom de domaine .fr', 2, 799]], []],
			['facturx', 'to_review', $audit, 'AC-2026-0311', '2026-11-12', [['Mission de révision des comptes', 1, 125000], ['Établissement de la liasse fiscale', 1, 45000]], []],
			['ubl', 'awaiting_payment', $print, 'IM-26-1187', '2026-10-21', [['Flyers A5 quadri (x5000)', 1, 38900], ['Kakémonos', 2, 8500]], []],
			['ubl', 'to_review', $print, 'IM-26-1201', '2026-11-18', [['Avoir sur flyers défectueux', 1, 9500]], ['credit_note' => true]],
			['facturx', 'paid', $transport, 'TR-2026-4410', '2026-10-02', [['Transport palettes Lyon-Paris', 3, 21000]], ['paid' => '2026-10-28']],
			['ubl', 'scheduled', $ovh, 'FR56789555', '2026-11-20', [['Stockage objet 1 To', 1, 1999]], ['scheduled' => '2026-12-05']],
			['ubl', 'rejected', $supplies, 'FPD-7781', '2026-10-15', [['Ramettes papier A4', 20, 549], ['Cartouches toner', 4, 6890]], ['declined' => ['Quantités non commandées', 'CMD_ERR']]],
			['facturx', 'discarded', $supplies, 'FPD-7790', '2026-10-30', [['Chaises de bureau', 2, 18900]], []],
			['facturx', 'archived', $audit, 'AC-2025-0907', '2025-09-30', [['Accompagnement création filiale', 1, 230000]], ['paid' => '2025-10-20']],
			['ubl', 'to_approve', $transport, 'TR-2026-4589', '2026-11-25', [['Course express', 1, 8900], ['Supplément week-end', 1, 2500]], []],
			['ubl', 'to_review', $supplies, 'FPD-7802', '2026-11-27', [['Fournitures diverses', 1, 12345]], ['vat' => 5.5]],
			['facturx', 'pending', $sci, 'LOY-2026-10', '2026-10-01', [['Loyer bureaux octobre 2026', 1, 154167]], []],
			['facturx', 'to_review', $print, 'IM-26-1210', '2026-11-28', [['Cartes de visite', 500, 9]], []],
			// Hors facturation électronique
			['pdf', 'to_review', $audit, 'NOTE-2026-11', '2026-11-08', [['Note d\'honoraires', 1, 60000]], ['source' => 'email_forward']],
			['pdf', 'paid', $transport, 'TR-2026-3990', '2026-08-14', [['Transport', 1, 31000]], ['source' => 'generic_upload', 'paid' => '2026-09-01']],
			['pdf', 'awaiting_payment', $ovh, 'FR56780001', '2026-11-02', [['Licence Microsoft 365', 5, 1050]], ['source' => 'supplier_invoices']],
			['pdf', 'paid', $supplies, 'AMZ-FR-2026-55821', '2026-10-08', [['Station d\'accueil USB-C', 2, 8325]], [
				'source' => 'integration', 'paid' => '2026-10-08',
				'meta' => ['integration_type' => 'amazon', 'connector' => 'amazon_business', 'accounting_recorded_at' => '2026-10-09T07:30:00.000Z', 'accounting_recorded_source' => 'regate'],
			]],
		];
		foreach ($defs as $n => [$format, $status, $supplier, $number, $issue, $lines, $opt]) {
			$this->supplierInvoice($n, $format, $status, $supplier, $buyer, $number, $issue, $lines, $opt);
		}
	}

	/**
	 * @param int                  $n        Rang (décalage des dates)
	 * @param string               $format   ubl, facturx (e-factures, seuls formats distribués par Qonto) ou pdf
	 * @param string               $status   Statut Qonto
	 * @param array<string, mixed> $s        Fournisseur
	 * @param array<string, mixed> $buyer    Acheteur (l'organisation)
	 * @param string               $number   Numéro de facture
	 * @param string               $issue    Date d'émission
	 * @param array<int, array{0:string, 1:int, 2:int}> $lines Lignes
	 * @param array<string, mixed> $opt      Options
	 */
	private function supplierInvoice(int $n, string $format, string $status, array $s, array $buyer, string $number, string $issue, array $lines, array $opt): void
	{
		$vatRate = (float) ($opt['vat'] ?? 20);
		$credit = !empty($opt['credit_note']);
		$ht = 0;
		foreach ($lines as [, $qty, $unit]) {
			$ht += $qty * $unit;
		}
		$tva = (int) round($ht * $vatRate / 100);
		$ttc = $ht + $tva;
		$issueTs = self::ts($issue . ' 08:00:00');
		$due = gmdate('Y-m-d', $issueTs + 30 * 86400);
		$created = $issueTs + 3600 * (2 + $n);
		$updated = min(self::ts(self::END), $created + 86400 * $this->f->int(0, 9) + 3600 * $n);
		$einvoice = ($format !== 'pdf');
		$base = sprintf('files/einvoices/%02d-%s', $n + 1, strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $number)));

		$inv = [
			'number' => $number, 'issue' => $issue, 'due' => $due, 'lines' => $lines, 'vat' => $vatRate, 'credit' => $credit,
			'ht' => $ht, 'tva' => $tva, 'ttc' => $ttc, 'seller' => $s, 'buyer' => $buyer,
		];
		$readable = Fake::pdf([$this->invoiceText($inv)], ($credit ? 'Avoir ' : 'Facture ') . $number);
		$mainPath = $base . '.pdf';
		$mainType = 'application/pdf';
		$displayPath = null;
		if (!in_array($format, ['ubl', 'facturx', 'pdf'], true) || ($einvoice && ($opt['source'] ?? 'e_invoicing') !== 'e_invoicing')) {
			throw new \LogicException('Facture ' . $number . ' : Qonto ne distribue les e-factures qu\'en UBL ou en Factur-X');
		}
		if ($format === 'ubl') {
			$mainPath = $base . '.ubl.xml';
			$mainType = 'application/xml';
			$this->saveFile($mainPath, $this->ubl($inv));
			$displayPath = $base . '.pdf';
			$this->saveFile($displayPath, $readable);
		} elseif ($format === 'facturx') {
			$mainPath = $base . '.facturx.pdf';
			$pdf = ZugferdDocumentPdfBuilder::fromPdfString($this->cii($inv), $readable);
			$pdf->setDeterministicModeEnabled(true);
			$pdf->generateDocument();
			$this->saveFile($mainPath, $pdf->downloadString());
		} else {
			$this->saveFile($mainPath, $readable);
		}
		$mainId = $this->fileAttachment($mainPath, basename($mainPath), $mainType, $created);
		$displayId = $displayPath !== null ? $this->fileAttachment($displayPath, basename($displayPath), 'application/pdf', $created) : $mainId;

		$money = static fn(int $cents) => ['value' => self::dec($credit ? -$cents : $cents), 'currency' => 'EUR'];
		$source = $opt['source'] ?? 'e_invoicing';
		$sourceType = ['e_invoicing' => 'e_invoicing', 'email_forward' => 'email'][$source] ?? 'direct_upload';
		$si = [
			'id' => $this->f->uuid7($created * 1000 + $n),
			'is_einvoice' => $einvoice,
			'has_discrepancies' => false,
			'has_duplicates' => false,
			'organization_id' => $this->org['id'],
			'supplier_id' => $s['id'],
			'self_invoice_id' => null,
			'issuer_name' => $s['name'],
			'file_name' => basename($mainPath),
			'invoice_number' => $number,
			'supplier_name' => $s['name'],
			'vat_number' => $s['vat'],
			'tin_number' => $s['siren'],
			'description' => $lines[0][0],
			'total_amount' => $money($ttc),
			'total_amount_excluding_taxes' => $money($ht),
			'total_tax_amount' => $money($tva),
			'taxes' => [['tax_amount' => $money($tva), 'tax_rate' => rtrim(rtrim(number_format($vatRate, 2, '.', ''), '0'), '.')]],
			'issue_date' => $issue,
			'due_date' => $due,
			'payment_date' => $opt['paid'] ?? null,
			'scheduled_date' => $opt['scheduled'] ?? null,
			'status' => $status,
			'iban' => $s['iban'],
			'initiator_id' => $this->members[0],
			'source_type' => $sourceType,
			'source' => $source,
			'created_at' => Fake::isoDate($created),
			'updated_at' => Fake::isoDate($updated),
			'attachment_id' => $mainId,
			'display_attachment_id' => $displayId,
			'is_attachment_invoice' => true,
			'attachment_category' => $credit ? 'CREDIT_NOTE' : 'INVOICE',
			'is_attachment_non_financial' => false,
			'analyzed_at' => Fake::isoDate($created + 120),
			'matched_transactions_ids' => [],
			'matched_transactions' => [],
			'transfer_ids' => [],
			'request_transfer' => null,
			'einvoicing_lifecycle_events' => $einvoice ? [
				['status_code' => 202, 'reason' => 'received', 'reason_message' => 'Facture reçue', 'timestamp' => Fake::isoDate($created)],
				['status_code' => 203, 'reason' => 'made_available', 'reason_message' => 'Facture mise à disposition', 'timestamp' => Fake::isoDate($created + 60)],
			] : null,
			// Seulement pour les factures venues d'une intégration (source « integration »)
			'meta' => $opt['meta'] ?? null,
			'supplier_snapshot' => [
				'id' => $s['id'], 'name' => $s['name'], 'iban' => $s['iban'], 'tin' => $s['siren'], 'vat_number' => $s['vat'],
				'email' => $s['email'], 'currency' => 'EUR', 'status' => 'active',
			],
			'available_actions' => ['delete' => true, 'archive' => $status !== 'archived', 'unarchive' => $status === 'archived', 'pay' => in_array($status, ['to_review', 'awaiting_payment'], true), 'reasons' => null],
			'declined_note' => '',
			'approval_workflow' => null,
			'payable_amount' => in_array($status, ['paid', 'rejected', 'discarded'], true) ? $money(0) : $money($ttc),
			'total_amount_credit_notes' => null,
			'is_credit_note' => $credit,
			'has_suggested_credit_notes' => false,
			'related_invoices' => [],
			'suggested_transactions' => [],
			// « Extracted from the e-invoice XML » : null (vide pour payment_means) pour une facture qui n'en est pas une
			'buyer' => $einvoice ? ['name' => $buyer['name'], 'tin' => $buyer['siren'], 'vat_number' => $buyer['vat'], 'address' => null] : null,
			'seller' => $einvoice ? ['name' => $s['name'], 'tin' => $s['siren'], 'vat_number' => $s['vat'], 'address' => null] : null,
			'payment_means' => $einvoice ? [['payee_name' => $s['name'], 'type' => 'transfer', 'code' => '58']] : [],
			'_format' => $format,
		];
		if ($si['meta'] === null) {
			unset($si['meta']);
		}
		if (isset($opt['declined'])) {
			$si['declined_note'] = $opt['declined'][0];
			$si['einvoicing_lifecycle_events'][] = ['status_code' => 210, 'reason' => $opt['declined'][1], 'reason_message' => $opt['declined'][0], 'timestamp' => Fake::isoDate($updated)];
		}
		if ($status === 'paid' && $einvoice) {
			$si['einvoicing_lifecycle_events'][] = ['status_code' => 212, 'reason' => 'paid', 'reason_message' => 'Facture encaissée', 'timestamp' => Fake::isoDate($updated)];
		}
		if ($status === 'to_approve') {
			$si['approval_workflow'] = ['approver_ids' => [$this->members[1]], 'supplier_invoice_request_id' => null, 'verified_by' => null, 'last_approved_by' => null];
		}
		$this->supplierInvoices[] = $si;
	}

	/**
	 * Pièce jointe d'un fichier déjà écrit.
	 *
	 * @return string Identifiant de la pièce jointe
	 */
	private function fileAttachment(string $path, string $name, string $type, int $created): string
	{
		$a = [
			'id' => $this->f->uuid7($created * 1000 + $this->f->int(0, 999)),
			'created_at' => Fake::isoDate($created),
			'file_name' => $name,
			'file_size' => (string) filesize($this->dir . '/' . $path),
			'file_content_type' => $type,
			'_path' => $path,
		];
		// Pas de copie probante pour les documents de factures fournisseurs : statut « unavailable », champs remplis
		// comme dans l'exemple de la documentation
		$a['probative_attachment'] = [
			'status' => 'unavailable',
			'file_name' => preg_replace('/(\.[a-z]+)$/', '_probative$1', $name),
			'file_content_type' => $type,
			'file_size' => $a['file_size'],
			'_path' => $path,
		];
		$this->attachments[] = $a;
		return $a['id'];
	}

	/**
	 * Texte du PDF lisible d'une facture.
	 *
	 * @param array<string, mixed> $inv Facture
	 * @return string[]
	 */
	private function invoiceText(array $inv): array
	{
		$s = $inv['seller'];
		$b = $inv['buyer'];
		$out = [
			($inv['credit'] ? 'AVOIR ' : 'FACTURE ') . $inv['number'],
			$s['name'] . ' — ' . $s['street'] . ', ' . $s['zip'] . ' ' . $s['city'],
			'SIREN ' . $s['siren'] . ' — TVA ' . $s['vat'],
			'Client : ' . $b['name'] . ' — ' . $b['street'] . ', ' . $b['zip'] . ' ' . $b['city'] . ' — SIREN ' . $b['siren'],
			'Date : ' . $inv['issue'] . '   Échéance : ' . $inv['due'],
			'',
		];
		foreach ($inv['lines'] as [$label, $qty, $unit]) {
			$out[] = $label . '   ' . $qty . ' x ' . self::fr($unit) . ' = ' . self::fr($qty * $unit);
		}
		$out[] = '';
		$out[] = 'Total HT : ' . self::fr($inv['ht']) . '   TVA ' . $inv['vat'] . ' % : ' . self::fr($inv['tva']) . '   Total TTC : ' . self::fr($inv['ttc']);
		$out[] = 'Paiement par virement : ' . $s['iban'] . ' (' . $s['bic'] . ')';
		return $out;
	}

	/**
	 * XML CII (EN 16931) via horstoeko/zugferd, embarqué dans les Factur-X (jamais distribué seul).
	 *
	 * @param array<string, mixed> $inv Facture
	 */
	private function cii(array $inv): ZugferdDocumentBuilder
	{
		$s = $inv['seller'];
		$b = $inv['buyer'];
		$doc = ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_EN16931);
		$doc->setDocumentInformation($inv['number'], $inv['credit'] ? '381' : '380', new \DateTime($inv['issue']), 'EUR');
		$doc->setDocumentSeller($s['name']);
		$doc->setDocumentSellerLegalOrganisation($s['siren'], '0002', $s['name']);
		$doc->addDocumentSellerTaxRegistration('VA', $s['vat']);
		$doc->setDocumentSellerAddress($s['street'], null, null, $s['zip'], $s['city'], 'FR');
		$doc->setDocumentSellerCommunication('0225', $s['siren']);
		$doc->setDocumentBuyer($b['name']);
		$doc->setDocumentBuyerLegalOrganisation($b['siren'], '0002', $b['name']);
		$doc->addDocumentBuyerTaxRegistration('VA', $b['vat']);
		$doc->setDocumentBuyerAddress($b['street'], null, null, $b['zip'], $b['city'], 'FR');
		$doc->setDocumentBuyerCommunication('0225', $b['siren']);
		$doc->addDocumentPaymentMeanToCreditTransfer($s['iban'], $s['name'], null, $s['bic']);
		$doc->addDocumentPaymentTerm('Paiement à 30 jours', new \DateTime($inv['due']));
		foreach ($inv['lines'] as $i => [$label, $qty, $unit]) {
			$doc->addNewPosition((string) ($i + 1));
			$doc->setDocumentPositionProductDetails($label);
			$doc->setDocumentPositionNetPrice($unit / 100);
			$doc->setDocumentPositionQuantity($qty, 'C62');
			$doc->addDocumentPositionTax('S', 'VAT', $inv['vat']);
			$doc->setDocumentPositionLineSummation($qty * $unit / 100);
		}
		$doc->addDocumentTax('S', 'VAT', $inv['ht'] / 100, $inv['tva'] / 100, $inv['vat']);
		$doc->setDocumentSummation($inv['ttc'] / 100, $inv['ttc'] / 100, $inv['ht'] / 100, 0.0, 0.0, $inv['ht'] / 100, $inv['tva'] / 100);
		return $doc;
	}

	/**
	 * Facture UBL 2.1 (EN 16931).
	 *
	 * @param array<string, mixed> $inv Facture
	 * @return string
	 */
	private function ubl(array $inv): string
	{
		$x = static fn($v) => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
		$a = static fn(int $cents) => number_format($cents / 100, 2, '.', '');
		$party = static function (array $p, string $tag) use ($x) {
			return "  <cac:$tag>\n    <cac:Party>\n"
				. '      <cbc:EndpointID schemeID="0225">' . $x($p['siren']) . "</cbc:EndpointID>\n"
				. "      <cac:PostalAddress>\n        <cbc:StreetName>" . $x($p['street']) . "</cbc:StreetName>\n        <cbc:CityName>" . $x($p['city']) . "</cbc:CityName>\n"
				. '        <cbc:PostalZone>' . $x($p['zip']) . "</cbc:PostalZone>\n        <cac:Country><cbc:IdentificationCode>FR</cbc:IdentificationCode></cac:Country>\n      </cac:PostalAddress>\n"
				. "      <cac:PartyTaxScheme>\n        <cbc:CompanyID>" . $x($p['vat']) . "</cbc:CompanyID>\n        <cac:TaxScheme><cbc:ID>VAT</cbc:ID></cac:TaxScheme>\n      </cac:PartyTaxScheme>\n"
				. "      <cac:PartyLegalEntity>\n        <cbc:RegistrationName>" . $x($p['name']) . "</cbc:RegistrationName>\n        <cbc:CompanyID schemeID=\"0002\">" . $x($p['siren']) . "</cbc:CompanyID>\n      </cac:PartyLegalEntity>\n"
				. "    </cac:Party>\n  </cac:$tag>\n";
		};
		$root = $inv['credit'] ? 'CreditNote' : 'Invoice';
		$lineTag = $inv['credit'] ? 'CreditNoteLine' : 'InvoiceLine';
		$qtyTag = $inv['credit'] ? 'CreditedQuantity' : 'InvoicedQuantity';
		$rate = rtrim(rtrim(number_format($inv['vat'], 2, '.', ''), '0'), '.');
		$xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
			. '<' . $root . ' xmlns="urn:oasis:names:specification:ubl:schema:xsd:' . $root . '-2" xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">' . "\n"
			. "  <cbc:CustomizationID>urn:cen.eu:en16931:2017</cbc:CustomizationID>\n"
			. '  <cbc:ID>' . $x($inv['number']) . "</cbc:ID>\n"
			. '  <cbc:IssueDate>' . $inv['issue'] . "</cbc:IssueDate>\n"
			. ($inv['credit'] ? '' : '  <cbc:DueDate>' . $inv['due'] . "</cbc:DueDate>\n")
			. '  <cbc:' . ($inv['credit'] ? 'CreditNoteTypeCode>381</cbc:CreditNoteTypeCode' : 'InvoiceTypeCode>380</cbc:InvoiceTypeCode') . ">\n"
			. "  <cbc:DocumentCurrencyCode>EUR</cbc:DocumentCurrencyCode>\n"
			. $party($inv['seller'], 'AccountingSupplierParty')
			. $party($inv['buyer'], 'AccountingCustomerParty')
			. "  <cac:PaymentMeans>\n    <cbc:PaymentMeansCode>58</cbc:PaymentMeansCode>\n    <cac:PayeeFinancialAccount>\n      <cbc:ID>" . $x($inv['seller']['iban']) . "</cbc:ID>\n"
			. '      <cbc:Name>' . $x($inv['seller']['name']) . "</cbc:Name>\n      <cac:FinancialInstitutionBranch><cbc:ID>" . $x($inv['seller']['bic']) . "</cbc:ID></cac:FinancialInstitutionBranch>\n    </cac:PayeeFinancialAccount>\n  </cac:PaymentMeans>\n"
			. "  <cac:PaymentTerms><cbc:Note>Paiement à 30 jours</cbc:Note></cac:PaymentTerms>\n"
			. "  <cac:TaxTotal>\n    <cbc:TaxAmount currencyID=\"EUR\">" . $a($inv['tva']) . "</cbc:TaxAmount>\n    <cac:TaxSubtotal>\n"
			. '      <cbc:TaxableAmount currencyID="EUR">' . $a($inv['ht']) . "</cbc:TaxableAmount>\n      <cbc:TaxAmount currencyID=\"EUR\">" . $a($inv['tva']) . "</cbc:TaxAmount>\n"
			. "      <cac:TaxCategory>\n        <cbc:ID>S</cbc:ID>\n        <cbc:Percent>" . $rate . "</cbc:Percent>\n        <cac:TaxScheme><cbc:ID>VAT</cbc:ID></cac:TaxScheme>\n      </cac:TaxCategory>\n    </cac:TaxSubtotal>\n  </cac:TaxTotal>\n"
			. "  <cac:LegalMonetaryTotal>\n    <cbc:LineExtensionAmount currencyID=\"EUR\">" . $a($inv['ht']) . "</cbc:LineExtensionAmount>\n"
			. '    <cbc:TaxExclusiveAmount currencyID="EUR">' . $a($inv['ht']) . "</cbc:TaxExclusiveAmount>\n    <cbc:TaxInclusiveAmount currencyID=\"EUR\">" . $a($inv['ttc']) . "</cbc:TaxInclusiveAmount>\n"
			. '    <cbc:PayableAmount currencyID="EUR">' . $a($inv['ttc']) . "</cbc:PayableAmount>\n  </cac:LegalMonetaryTotal>\n";
		foreach ($inv['lines'] as $i => [$label, $qty, $unit]) {
			$xml .= "  <cac:$lineTag>\n    <cbc:ID>" . ($i + 1) . "</cbc:ID>\n    <cbc:$qtyTag unitCode=\"C62\">" . $qty . "</cbc:$qtyTag>\n"
				. '    <cbc:LineExtensionAmount currencyID="EUR">' . $a($qty * $unit) . "</cbc:LineExtensionAmount>\n"
				. "    <cac:Item>\n      <cbc:Name>" . $x($label) . "</cbc:Name>\n      <cac:ClassifiedTaxCategory>\n        <cbc:ID>S</cbc:ID>\n        <cbc:Percent>" . $rate . "</cbc:Percent>\n        <cac:TaxScheme><cbc:ID>VAT</cbc:ID></cac:TaxScheme>\n      </cac:ClassifiedTaxCategory>\n    </cac:Item>\n"
				. '    <cac:Price><cbc:PriceAmount currencyID="EUR">' . $a($unit) . "</cbc:PriceAmount></cac:Price>\n  </cac:$lineTag>\n";
		}
		return $xml . '</' . $root . ">\n";
	}

	/* ---------- Écriture ---------- */

	private function saveFile(string $path, string $content): void
	{
		$full = $this->dir . '/' . $path;
		if (!is_dir(dirname($full))) {
			mkdir(dirname($full), 0777, true);
		}
		file_put_contents($full, $content);
	}

	/**
	 * @param string $name  Fichier JSON
	 * @param mixed  $value Contenu
	 */
	private function saveJson(string $name, $value): void
	{
		$this->saveFile($name, json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
	}

	private function write(): void
	{
		$accounts = [];
		foreach ($this->accounts as $acc) {
			unset($acc['_opening_cents']);
			$accounts[] = $acc;
		}
		$org = $this->org;
		$org['bank_accounts'] = $accounts;
		$transactions = [];
		foreach ($this->transactions as $t) {
			unset($t['_account'], $t['_ts'], $t['_settled_ts']);
			$transactions[] = $t;
		}
		$this->saveJson('credentials.json', [
			'_comment' => 'Identifiants acceptés par le faux serveur Qonto (aucune valeur réelle). Authorization: <slug>:<secret_key> ; en sandbox, en-tête X-Qonto-Staging-Token en plus.',
			'slug' => self::ORG_SLUG,
			'secret_key' => 'mock-secret-key-0f3c9a7e51d24b8c',
			'staging_token' => 'mock-staging-token-6b1e04d2a9f7',
		]);
		$this->saveJson('organization.json', $org);
		$this->saveJson('labels.json', array_values($this->labels));
		$this->saveJson('transactions.json', $transactions);
		$this->saveJson('attachments.json', $this->attachments);
		$this->saveJson('statements.json', $this->statements);
		$this->saveJson('supplier_invoices.json', $this->supplierInvoices);
		$this->saveJson('einvoicing_settings.json', ['sending_status' => 'enabled', 'receiving_status' => 'enabled']);
		printf("✅ Fausse base générée dans %s : %d comptes, %d transactions, %d relevés, %d pièces jointes, %d factures fournisseurs\n",
			$this->dir, count($accounts), count($transactions), count($this->statements), count($this->attachments), count($this->supplierInvoices));
	}
}

$dir = __DIR__ . '/data';
// Un dossier donné en argument (absent ou vide) reçoit la base à la place de data/ : dev/checks/qonto-mock.sh s'en sert
// pour vérifier que la base commitée correspond au générateur
if (isset($argv[1])) {
	$dir = rtrim($argv[1], '/');
	if (is_dir($dir) && count((array) scandir($dir)) > 2) {
		fwrite(STDERR, '❌ ' . $dir . " n'est pas vide\n");
		exit(1);
	}
	if (!is_dir($dir)) {
		mkdir($dir, 0777, true);
	}
} elseif (is_dir($dir)) {
	// La base est refaite entièrement : les anciens fichiers sont retirés d'abord
	$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
	foreach ($it as $file) {
		$file->isDir() ? rmdir((string) $file) : unlink((string) $file);
	}
} else {
	mkdir($dir, 0777, true);
}
(new Generator($dir))->run();
