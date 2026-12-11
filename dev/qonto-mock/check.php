<?php
/*
 * QontoSync faux serveur Qonto : contrôle de conformité d'un faux serveur lancé.
 *
 * Appelle chaque point d'API émulé (production et sandbox, réponses normales et erreurs), vérifie le code HTTP
 * attendu et valide chaque réponse JSON contre le schéma de la documentation locale (dev/docs-qonto/). Toute la fausse
 * base passe ainsi par l'API : toutes les pages de transactions, de relevés et de factures, chaque pièce jointe et
 * chaque téléchargement. Les écritures (rejet, paiement) sont vérifiées puis la copie de travail est remise à zéro.
 *
 * Usage : dev/php/php dev/qonto-mock/check.php [URL du port direct, défaut http://127.0.0.1:8092]
 * (dev/checks/qonto-mock.sh lance un serveur temporaire puis ce contrôle).
 */

namespace QontoMock;

require_once __DIR__ . '/lib/Yaml.php';
require_once __DIR__ . '/lib/OpenApi.php';

if (PHP_SAPI !== 'cli') {
	exit(1);
}
error_reporting(E_ALL);

/*
 * Écarts connus entre la documentation et le faux serveur, acceptés en connaissance de cause : la documentation se
 * contredit (ses propres exemples ne respectent pas ses schémas) et le faux serveur suit les exemples, plus proches de
 * l'API réelle. Clé : expression régulière sur le message d'erreur du validateur ; valeur : raison.
 */
const KNOWN_DEVIATIONS = [
	'#^\$\.errors : type array alors que le type est object#' => '404 : quelques pages décrivent « errors » comme un objet, leurs exemples et les autres pages en font une liste',
	'#labels\[\]\.parent_id#' => 'labels[].parent_id : non nullable dans le schéma, null pour une étiquette racine (exemples de la doc)',
];

/*
 * Propriétés documentées qu'une réponse peut ne pas contenir, parce que la documentation le prévoit (texte ou
 * exemples). Toutes les autres doivent figurer dans chaque objet. Les conditions vérifiables (type d'opération,
 * includes[]) sont en plus contrôlées exactement plus bas. Clé : expression régulière sur le chemin de la propriété.
 */
const CONDITIONAL_PROPERTIES = [
	'#\.logo\.(small|medium)$#' => 'logo vaut {} pour une transaction sans logo (exemple « Default » de list-transactions)',
	'#^\$\.transactions?(\[\])?\.(transfer|income|swift_income|direct_debit|check|financing_installment|direct_debit_collection|direct_debit_hold)$#'
		=> 'objet imbriqué propre au type d\'opération (subject_type), absent des autres (exemples) ; contrôlé exactement',
	'#^\$\.transactions?(\[\])?\.deferred_debit_card_repayment$#' => 'deferred_debit_card_repayment : « provided on some FinancialInstallment transactions »',
	'#^\$\.transactions?(\[\])?\.pagopa_payment$#' => 'pagopa_payment : paiement PagoPA, marché italien seulement (organisation française)',
	'#^\$\.transactions?(\[\])?\.(vat_details|attachments|labels)$#' => 'vat_details, attachments, labels : seulement avec includes[] ; contrôlé exactement',
	'#\.errors\[\]\.(status|message)$#' => 'errors[].status et message : absents de tous les exemples d\'erreur de la doc',
	'#\.errors\[\]\.source(\.(pointer|parameter))?$#' => 'errors[].source : pointer ou parameter selon l\'erreur, ou absent (exemples d\'erreur rejoués à l\'identique)',
	'#e_invoice_type$#' => 'e_invoice_type : zugferd ou xrechnung, « currently ONLY for the German organizations » (organisation française)',
	'#^\$(\.supplier_invoices?(\[\])?)?\.meta$#' => 'meta : métadonnées d\'intégration, seulement pour les factures de source « integration »',
];

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8092', '/');
$docs = dirname(__DIR__) . '/docs-qonto/api-reference/business-api';
$api = new OpenApi($docs);
$cred = json_decode((string) file_get_contents(__DIR__ . '/data/credentials.json'), true);

$stats = ['ok' => 0, 'fail' => 0, 'deviation' => 0, 'undocumented' => 0];
$deviationsSeen = [];
/** @var array<string, array<string, int[]>> $coverage Opération => chemin de propriété => [objets vus, objets où elle est présente] */
$coverage = [];
/** @var array<string, string[]> $shapeErrors Opération => erreurs de genre ({} / []) */
$shapeErrors = [];
/** @var array<string, array<string, mixed>> $bodies Opération => réponses 200 reçues (décodées en objets) */
$bodies = [];

/**
 * Clés de chaque objet d'une valeur JSON décodée en objets, par chemin (listes notées []).
 *
 * @param mixed                            $value Valeur
 * @param string                           $path  Chemin
 * @param array<string, array<int, string[]>> $out Cumul : chemin => listes de clés, dans l'ordre
 */
function objectKeys($value, string $path, array &$out): void
{
	if ($value instanceof \stdClass) {
		$out[$path][] = array_keys(get_object_vars($value));
		foreach (get_object_vars($value) as $k => $v) {
			objectKeys($v, $path . '.' . $k, $out);
		}
	} elseif (is_array($value)) {
		foreach ($value as $v) {
			objectKeys($v, $path . '[]', $out);
		}
	}
}

/**
 * Appel HTTP.
 *
 * @param string               $method  Méthode
 * @param string               $url     URL complète
 * @param array<string,string> $headers En-têtes
 * @param string|null          $body    Corps JSON
 * @return array{status:int, body:string, json:mixed, headers:array<string,string>}
 */
function http(string $method, string $url, array $headers = [], ?string $body = null): array
{
	$ch = curl_init($url);
	$lines = [];
	foreach ($headers as $k => $v) {
		// « Nom; » fait envoyer à curl un en-tête vide (« Nom: » le retirerait)
		$lines[] = ($v === '') ? $k . ';' : $k . ': ' . $v;
	}
	if ($body !== null) {
		$lines[] = 'Content-Type: application/json';
	}
	$respHeaders = [];
	curl_setopt_array($ch, [
		CURLOPT_CUSTOMREQUEST => $method,
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_HTTPHEADER => $lines,
		CURLOPT_TIMEOUT => 30,
		CURLOPT_HEADERFUNCTION => static function ($ch, $h) use (&$respHeaders) {
			$p = strpos($h, ':');
			if ($p !== false) {
				$respHeaders[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1));
			}
			return strlen($h);
		},
	]);
	if ($body !== null) {
		curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
	}
	$out = curl_exec($ch);
	if ($out === false) {
		fwrite(STDERR, '❌ ' . $method . ' ' . $url . ' : ' . curl_error($ch) . "\n");
		exit(2);
	}
	$status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	return ['status' => $status, 'body' => (string) $out, 'json' => json_decode((string) $out, true), 'headers' => $respHeaders];
}

/**
 * Appeler un point d'API, contrôler le code HTTP et valider la réponse contre la documentation.
 *
 * @param string      $label    Libellé du cas
 * @param string      $method   Méthode
 * @param string      $path     Chemin réel avec la chaîne de requête (sans préfixe /sandbox)
 * @param int         $expected Code HTTP attendu
 * @param string      $doc      Page de la documentation
 * @param string      $docPath  Chemin OpenAPI
 * @param string      $mode     production, sandbox, ou noauth (sans en-têtes d'authentification)
 * @param string|null $body     Corps JSON
 * @return mixed                Réponse JSON décodée
 */
function check(string $label, string $method, string $path, int $expected, string $doc, string $docPath, string $mode = 'production', ?string $body = null)
{
	global $base, $api, $cred, $stats, $deviationsSeen, $coverage, $shapeErrors, $bodies;
	$headers = [];
	if ($mode !== 'noauth') {
		$headers['Authorization'] = $cred['slug'] . ':' . $cred['secret_key'];
	}
	if ($mode === 'sandbox') {
		$headers['X-Qonto-Staging-Token'] = $cred['staging_token'];
	}
	$res = http($method, $base . ($mode === 'sandbox' ? '/sandbox' : '') . $path, $headers, $body);
	$problems = [];
	if ($res['status'] !== $expected) {
		$problems[] = 'code ' . $res['status'] . ' au lieu de ' . $expected . ' : ' . mb_strimwidth($res['body'], 0, 300);
	}
	if (empty($res['headers']['x-tyk-trace-id'])) {
		$problems[] = 'en-tête X-Tyk-Trace-Id absent';
	}
	if (!$problems) {
		$schema = $api->responseSchema($doc, $method, $docPath, $res['status']);
		if ($schema === null) {
			$stats['undocumented']++;
			echo '   ⚠️  ' . $label . ' : code ' . $res['status'] . " non documenté pour cette opération, réponse non validée\n";
		} else {
			// Couverture cumulée par opération et code : toutes les propriétés documentées, {} et [] distingués
			$op = $method . ' ' . $docPath . ' ' . $res['status'];
			$coverage[$op] = $coverage[$op] ?? [];
			$shapeErrors[$op] = $shapeErrors[$op] ?? [];
			$api->coverage($doc, $schema, json_decode($res['body']), $coverage[$op], $shapeErrors[$op]);
			if ($res['status'] === 200) {
				$bodies[$op] = $bodies[$op] ?? ['doc' => $doc, 'method' => $method, 'path' => $docPath, 'values' => []];
				$bodies[$op]['values'][] = json_decode($res['body']);
			}
			foreach ($api->validate($doc, $schema, $res['json']) as $error) {
				$known = null;
				foreach (KNOWN_DEVIATIONS as $re => $why) {
					if (preg_match($re, preg_replace('/\[\d+\]/', '[]', $error))) {
						$known = $why;
						break;
					}
				}
				if ($known === null) {
					$problems[] = $error;
				} else {
					$deviationsSeen[$known] = ($deviationsSeen[$known] ?? 0) + 1;
				}
			}
		}
	}
	if ($problems) {
		$stats['fail']++;
		$unique = array_unique(array_map(static fn($e) => preg_replace('/\[\d+\]/', '[]', $e), $problems));
		echo '❌ ' . $label . ' (' . $method . ' ' . $path . ")\n      " . implode("\n      ", array_slice($unique, 0, 10)) . "\n";
	} else {
		$stats['ok']++;
	}
	return $res['json'];
}

/**
 * Affirmation de comportement (hors schéma).
 *
 * @param string $label Libellé
 * @param bool   $ok    Résultat
 * @param string $info  Détail en cas d'échec
 */
function expect(string $label, bool $ok, string $info = ''): void
{
	global $stats;
	if ($ok) {
		$stats['ok']++;
	} else {
		$stats['fail']++;
		echo '❌ ' . $label . ($info !== '' ? ' : ' . $info : '') . "\n";
	}
}

/**
 * Parcourir toutes les pages d'une liste.
 *
 * @return array<int, array<string, mixed>> Éléments de toutes les pages
 */
function allPages(string $label, string $path, string $key, string $doc, string $docPath, string $mode = 'production'): array
{
	$items = [];
	$page = 1;
	do {
		$sep = (strpos($path, '?') === false) ? '?' : '&';
		$json = check($label . ' p.' . $page, 'GET', $path . $sep . 'page=' . $page, 200, $doc, $docPath, $mode);
		$items = array_merge($items, $json[$key] ?? []);
		$page = $json['meta']['next_page'] ?? null;
	} while ($page !== null && $page < 200);
	return $items;
}

$health = http('GET', $base . '/__mock/health');
if ($health['status'] !== 200) {
	fwrite(STDERR, '❌ Faux serveur injoignable sur ' . $base . " (dev/qonto-mock/serve.sh start)\n");
	exit(2);
}
http('POST', $base . '/__mock/reset');
echo '🔎 Contrôle du faux serveur Qonto sur ' . $base . "\n";

$D = [
	'org' => 'organization-accounts/organizations/retrieve-the-authenticated-organization-and-list-bank-accounts.md',
	'txs' => 'transactions-statements/transactions/list-transactions.md',
	'tx' => 'transactions-statements/transactions/retrieve-a-transaction.md',
	'sts' => 'transactions-statements/statements/list-statements.md',
	'st' => 'transactions-statements/statements/retrieve-a-statement.md',
	'att' => 'transactions-statements/attachments/retrieve-an-attachment.md',
	'sis' => 'spend-management/supplier-invoices/list-supplier-invoices.md',
	'si' => 'spend-management/supplier-invoices/retrieve-a-supplier-invoice.md',
	'rej' => 'spend-management/supplier-invoices/reject-supplier-invoice.md',
	'paid' => 'spend-management/supplier-invoices/mark-supplier-invoice-as-paid.md',
	'eis' => 'invoicing/e-invoicing-settings/retrieve-settings.md',
	'cert' => 'organization-accounts/business-accounts/download-iban-certificate.md',
];

/* Authentification */
check('sans authentification', 'GET', '/v2/organization', 401, $D['org'], '/v2/organization', 'noauth');
$r = http('GET', $base . '/v2/organization', ['Authorization' => $cred['slug'] . ':mauvaise-cle']);
expect('clé invalide refusée', $r['status'] === 401);
$r = http('GET', $base . '/sandbox/v2/organization', ['Authorization' => $cred['slug'] . ':' . $cred['secret_key']]);
expect('sandbox sans jeton refusée', $r['status'] === 401);

/* Organisation */
$modes = ['production', 'sandbox'];
$org = null;
foreach ($modes as $mode) {
	$org = check('organisation ' . $mode, 'GET', '/v2/organization', 200, $D['org'], '/v2/organization', $mode)['organization'] ?? null;
}
$accounts = $org['bank_accounts'] ?? [];
expect('comptes bancaires', count($accounts) >= 2, (string) count($accounts));

/* Certificats d'IBAN : un PDF pour chaque compte actif et non externe, un refus pour les autres */
$certCount = 0;
foreach ($accounts as $acc) {
	foreach ($modes as $mode) {
		$headers = ['Authorization' => $cred['slug'] . ':' . $cred['secret_key']] + ($mode === 'sandbox' ? ['X-Qonto-Staging-Token' => $cred['staging_token']] : []);
		$r = http('GET', $base . ($mode === 'sandbox' ? '/sandbox' : '') . '/v2/bank_accounts/' . $acc['id'] . '/iban_certificate', $headers);
		if ($acc['status'] === 'active' && empty($acc['is_external_account'])) {
			$certCount++;
			expect('certificat d\'IBAN ' . $acc['name'] . ' ' . $mode, $r['status'] === 200 && ($r['headers']['content-type'] ?? '') === 'application/pdf' && strncmp($r['body'], '%PDF-', 5) === 0, 'code ' . $r['status'] . ', ' . ($r['headers']['content-type'] ?? '?'));
		} else {
			expect('certificat d\'IBAN refusé ' . $acc['name'] . ' ' . $mode, $r['status'] === 400, 'code ' . $r['status']);
		}
	}
}
expect('certificats d\'IBAN servis', $certCount > 0, (string) $certCount);
check('certificat d\'IBAN compte inconnu', 'GET', '/v2/bank_accounts/00000000-0000-4000-8000-000000000000/iban_certificate', 404, $D['cert'], '/v2/bank_accounts/{id}/iban_certificate');

/* Transactions : toute la base, page par page, avec les inclusions */
$txCount = 0;
$withAttachment = null;
$byType = [];
$withSubcategory = null;
foreach ($accounts as $acc) {
	$q = '/v2/transactions?bank_account_id=' . $acc['id'] . '&status[]=pending&status[]=declined&status[]=completed&status[]=reversed&per_page=100&includes[]=vat_details&includes[]=labels&includes[]=attachments';
	$txs = allPages('transactions ' . $acc['name'], $q, 'transactions', $D['txs'], '/v2/transactions');
	$txCount += count($txs);
	// Objet imbriqué : présent si et seulement si le type d'opération en a un (subject_type de la doc)
	$nestedByType = [
		'transfer' => ['transfer'], 'income' => ['income'], 'swift_income' => ['swift_income'], 'direct_debit' => ['direct_debit'],
		'cheque' => ['check'], 'direct_debit_collection' => ['direct_debit_collection'], 'direct_debit_hold' => ['direct_debit_hold'],
		'financing_installment' => ['financing_installment'], 'pagopa_payment' => ['pagopa_payment'],
	];
	$nestedKeys = ['transfer', 'income', 'swift_income', 'direct_debit', 'check', 'financing_installment', 'pagopa_payment', 'direct_debit_collection', 'direct_debit_hold'];
	$badNested = [];
	$badIncludes = 0;
	foreach ($txs as $t) {
		$byType[$t['operation_type']] = $byType[$t['operation_type']] ?? $t;
		if ($withSubcategory === null && $t['cashflow_subcategory'] !== null && $t['label_ids']) {
			$withSubcategory = $t;
		}
	}
	foreach ($txs as $t) {
		if ($withAttachment === null && !empty($t['attachment_ids'])) {
			$withAttachment = $t;
		}
		$has = array_values(array_intersect($nestedKeys, array_keys($t)));
		if ($has !== ($nestedByType[$t['operation_type']] ?? [])) {
			$badNested[] = $t['operation_type'] . ' : ' . implode(',', $has);
		}
		if (array_diff(['vat_details', 'attachments', 'labels'], array_keys($t))) {
			$badIncludes++;
		}
	}
	expect('objets imbriqués selon le type d\'opération (' . $acc['name'] . ')', !$badNested, implode(' ; ', array_unique($badNested)));
	expect('includes[] renvoyés dans chaque transaction (' . $acc['name'] . ')', $badIncludes === 0, $badIncludes . ' transactions');
	$sorted = array_column($txs, 'settled_at');
	$filtered = array_values(array_filter($sorted, static fn($v) => $v !== null));
	$expected = $filtered;
	rsort($expected);
	expect('tri settled_at:desc par défaut (' . $acc['name'] . ')', $filtered === $expected);
}
expect('transactions servies', $txCount > 500, (string) $txCount);
$iban = $accounts[0]['iban'];
check('transactions par IBAN', 'GET', '/v2/transactions?iban=' . $iban . '&per_page=5&sort_by=updated_at:asc&updated_at_from=2026-01-01T00:00:00.000Z', 200, $D['txs'], '/v2/transactions');
$plainTxs = check('transactions sandbox', 'GET', '/v2/transactions?iban=' . $iban . '&per_page=100', 200, $D['txs'], '/v2/transactions', 'sandbox')['transactions'] ?? [];
$leaked = 0;
foreach ($plainTxs as $t) {
	$leaked += count(array_intersect(['vat_details', 'attachments', 'labels'], array_keys($t)));
}
expect('pas d\'includes sans includes[]', $plainTxs && $leaked === 0, $leaked . ' propriétés');
// Listes sous les trois formes : status[]=, status= répété et status[0]= (http_build_query, utilisé par le module)
$counts = [];
foreach (['status[]=pending&status[]=declined', 'status=pending&status=declined', 'status[0]=pending&status[1]=declined'] as $form) {
	$counts[$form] = check('transactions ' . $form, 'GET', '/v2/transactions?iban=' . $iban . '&' . $form, 200, $D['txs'], '/v2/transactions')['meta']['total_count'] ?? -1;
}
expect('trois formes de liste équivalentes', count(array_unique($counts)) === 1 && reset($counts) > 0, json_encode($counts));
check('transactions sans compte', 'GET', '/v2/transactions', 422, $D['txs'], '/v2/transactions');
check('transactions compte inconnu', 'GET', '/v2/transactions?iban=FR7630001007941234567890185', 404, $D['txs'], '/v2/transactions');
check('transactions statut invalide', 'GET', '/v2/transactions?iban=' . $iban . '&status[]=foo', 400, $D['txs'], '/v2/transactions');
check('transactions date invalide', 'GET', '/v2/transactions?iban=' . $iban . '&settled_at_from=hier', 400, $D['txs'], '/v2/transactions');
check('transactions au-delà de 10 000', 'GET', '/v2/transactions?iban=' . $iban . '&per_page=100&page=101', 422, $D['txs'], '/v2/transactions');
if ($withAttachment !== null) {
	check('transaction par id', 'GET', '/v2/transactions/' . $withAttachment['id'] . '?includes[]=attachments&includes[]=labels&includes[]=vat_details', 200, $D['tx'], '/v2/transactions/{id}');
}
// Par identifiant aussi : une transaction de chaque type d'opération, et une avec sous-catégorie de flux
foreach ($byType as $type => $t) {
	check('transaction ' . $type . ' par id', 'GET', '/v2/transactions/' . $t['id'], 200, $D['tx'], '/v2/transactions/{id}');
}
if ($withSubcategory !== null) {
	check('transaction avec sous-catégorie par id', 'GET', '/v2/transactions/' . $withSubcategory['id'] . '?includes[]=attachments&includes[]=labels', 200, $D['tx'], '/v2/transactions/{id}');
}
check('transaction inconnue', 'GET', '/v2/transactions/00000000-0000-4000-8000-000000000000', 404, $D['tx'], '/v2/transactions/{id}');

/* Relevés et téléchargements */
$ibans = implode('&', array_map(static fn($a) => 'ibans[]=' . $a['iban'], $accounts));
$statements = allPages('relevés', '/v2/statements?' . $ibans . '&period_from=01-2025&period_to=12-2026&per_page=100', 'statements', $D['sts'], '/v2/statements');
expect('relevés servis', count($statements) > 10, (string) count($statements));
$downloads = 0;
foreach ($statements as $s) {
	$file = http('GET', $s['file']['file_url'] ?? '');
	$downloads++;
	expect('téléchargement ' . ($s['file']['file_name'] ?? '?'), $file['status'] === 200 && strncmp($file['body'], '%PDF-', 5) === 0 && strlen($file['body']) === (int) $s['file']['file_size'], 'code ' . $file['status'] . ', ' . strlen($file['body']) . ' octets');
}
if ($statements) {
	check('relevé par id', 'GET', '/v2/statements/' . $statements[0]['id'], 200, $D['st'], '/v2/statements/{id}');
	$bad = http('GET', preg_replace('/X-Amz-Signature=[0-9a-f]{4}/', 'X-Amz-Signature=0000', $statements[0]['file']['file_url']));
	expect('URL de téléchargement falsifiée refusée', $bad['status'] === 403);
}
check('relevé inconnu', 'GET', '/v2/statements/00000000-0000-4000-8000-000000000000', 404, $D['st'], '/v2/statements/{id}');
check('relevés période invalide', 'GET', '/v2/statements?period_from=13-2026', 400, $D['sts'], '/v2/statements');

/* Pièces jointes : chacune, avec son fichier */
$attachmentIds = array_column(json_decode((string) file_get_contents(__DIR__ . '/data/attachments.json'), true), 'id');
foreach ($attachmentIds as $id) {
	$a = check('pièce jointe ' . $id, 'GET', '/v2/attachments/' . $id, 200, $D['att'], '/v2/attachments/{id}')['attachment'] ?? null;
	if ($a !== null) {
		$file = http('GET', $a['url']);
		$downloads++;
		expect('téléchargement ' . $a['file_name'], $file['status'] === 200 && strlen($file['body']) === (int) $a['file_size'] && ($file['headers']['content-type'] ?? '') === $a['file_content_type'], 'code ' . $file['status'] . ', ' . strlen($file['body']) . ' octets, ' . ($file['headers']['content-type'] ?? '?'));
	}
}
check('pièce jointe inconnue', 'GET', '/v2/attachments/00000000-0000-4000-8000-000000000000', 404, $D['att'], '/v2/attachments/{id}');

/* Factures fournisseurs */
$all = allPages('factures', '/v2/supplier_invoices?per_page=100', 'supplier_invoices', $D['sis'], '/v2/supplier_invoices');
$einv = allPages('factures e-invoicing', '/v2/supplier_invoices?filter[source][]=e_invoicing&sort_by=updated_at:asc&per_page=100&filter[updated_at_from]=2025-01-01T00:00:00Z&filter[updated_at_to]=2026-12-31T23:59:59Z', 'supplier_invoices', $D['sis'], '/v2/supplier_invoices');
$sandboxAll = allPages('factures sandbox', '/v2/supplier_invoices?per_page=100', 'supplier_invoices', $D['sis'], '/v2/supplier_invoices', 'sandbox');
expect('factures e-invoicing présentes en production', count($einv) > 0);
expect('factures e-invoicing absentes de la sandbox', !in_array('e_invoicing', array_column($sandboxAll, 'source'), true));
$updated = array_column($einv, 'updated_at');
$sortedUpdated = $updated;
sort($sortedUpdated);
expect('tri updated_at:asc', $updated === $sortedUpdated);
foreach ($all as $si) {
	check('facture ' . $si['invoice_number'], 'GET', '/v2/supplier_invoices/' . $si['id'], 200, $D['si'], '/v2/supplier_invoices/{id}');
	expect('meta présent si et seulement si la facture vient d\'une intégration (' . $si['invoice_number'] . ')', array_key_exists('meta', $si) === ($si['source'] === 'integration'));
	expect('buyer et seller nuls hors e-facture (' . $si['invoice_number'] . ')', !empty($si['is_einvoice']) || ($si['buyer'] === null && $si['seller'] === null));
}
// Qonto ne distribue les e-factures reçues qu'en UBL ou en Factur-X : jamais de XML CII seul
$auth = ['Authorization' => $cred['slug'] . ':' . $cred['secret_key']];
foreach ($einv as $si) {
	$att = http('GET', $base . '/v2/attachments/' . $si['attachment_id'], $auth)['json']['attachment'] ?? null;
	$content = ($att === null) ? '' : http('GET', $att['url'])['body'];
	$isUbl = (bool) preg_match('#urn:oasis:names:specification:ubl:schema:xsd:(Invoice|CreditNote)-2#', $content);
	$isFacturx = strncmp($content, '%PDF-', 5) === 0 && strpos($content, 'factur-x.xml') !== false;
	expect('e-facture ' . $si['invoice_number'] . ' en UBL ou Factur-X', $isUbl || $isFacturx, ($att['file_name'] ?? '?') . ' : ' . substr($content, 0, 60));
}
check('factures tri invalide', 'GET', '/v2/supplier_invoices?sort_by=foo', 400, $D['sis'], '/v2/supplier_invoices');
check('facture inconnue', 'GET', '/v2/supplier_invoices/00000000-0000-4000-8000-000000000000', 404, $D['si'], '/v2/supplier_invoices/{id}');

/* Rejet et paiement (puis remise à zéro) */
$byStatus = [];
foreach ($einv as $si) {
	$byStatus[$si['status']][] = $si;
}
$toReview = $byStatus['to_review'][0] ?? null;
if ($toReview !== null) {
	$p = '/v2/supplier_invoices/' . $toReview['id'];
	check('rejet sans motif', 'POST', $p . '/reject', 400, $D['rej'], '/v2/supplier_invoices/{id}/reject', 'production', '{}');
	check('rejet e-facture sans code AFNOR', 'POST', $p . '/reject', 422, $D['rej'], '/v2/supplier_invoices/{id}/reject', 'production', '{"supplier_invoice":{"declined_note":"Montant erroné"}}');
	$rej = check('rejet', 'POST', $p . '/reject', 200, $D['rej'], '/v2/supplier_invoices/{id}/reject', 'production', '{"supplier_invoice":{"declined_note":"Montant erroné","declined_reason_code":"MONTANTTOTAL_ERR"}}');
	expect('facture rejetée', ($rej['status'] ?? '') === 'rejected');
	check('rejet d\'une facture déjà rejetée', 'POST', $p . '/reject', 400, $D['rej'], '/v2/supplier_invoices/{id}/reject', 'production', '{"supplier_invoice":{"declined_note":"x","declined_reason_code":"DOUBLON"}}');
}
$plain = null;
foreach ($all as $si) {
	if (empty($si['is_einvoice']) && $si['status'] === 'to_review') {
		$plain = $si;
		break;
	}
}
if ($plain !== null) {
	$p = '/v2/supplier_invoices/' . $plain['id'] . '/reject';
	check('rejet facture ordinaire avec code AFNOR', 'POST', $p, 422, $D['rej'], '/v2/supplier_invoices/{id}/reject', 'production', '{"supplier_invoice":{"declined_note":"Doublon","declined_reason_code":"DOUBLON"}}');
	check('rejet facture ordinaire sans code', 'POST', $p, 200, $D['rej'], '/v2/supplier_invoices/{id}/reject', 'production', '{"supplier_invoice":{"declined_note":"Doublon"}}');
}
$payable = $byStatus['awaiting_payment'][0] ?? null;
if ($payable !== null) {
	$p = '/v2/supplier_invoices/' . $payable['id'] . '/mark_as_paid';
	check('paiement sans corps', 'POST', $p, 400, $D['paid'], '/v2/supplier_invoices/{id}/mark_as_paid', 'production', '{}');
	$paid = check('paiement', 'POST', $p, 200, $D['paid'], '/v2/supplier_invoices/{id}/mark_as_paid', 'production', '{"supplier_invoice":{"payment_date":"2026-11-20"}}');
	expect('facture payée à la date donnée', ($paid['status'] ?? '') === 'paid' && ($paid['payment_date'] ?? '') === '2026-11-20');
	check('paiement répété, même date', 'POST', $p, 200, $D['paid'], '/v2/supplier_invoices/{id}/mark_as_paid', 'production', '{"supplier_invoice":{"payment_date":"2026-11-20"}}');
	check('paiement répété, autre date', 'POST', $p, 422, $D['paid'], '/v2/supplier_invoices/{id}/mark_as_paid', 'production', '{"supplier_invoice":{"payment_date":"2026-11-21"}}');
}
$scheduled = $byStatus['scheduled'][0] ?? null;
if ($scheduled !== null) {
	check('paiement d\'une facture programmée', 'POST', '/v2/supplier_invoices/' . $scheduled['id'] . '/mark_as_paid', 400, $D['paid'], '/v2/supplier_invoices/{id}/mark_as_paid', 'production', '{"supplier_invoice":{}}');
}

/* Paramètres e-invoicing */
check('paramètres e-invoicing', 'GET', '/v2/einvoicing/settings', 200, $D['eis'], '/v2/einvoicing/settings');
$r = http('GET', $base . '/sandbox/v2/einvoicing/settings', ['Authorization' => $cred['slug'] . ':' . $cred['secret_key'], 'X-Qonto-Staging-Token' => $cred['staging_token']]);
expect('e-invoicing absent de la sandbox', $r['status'] === 404);

/*
 * Exemples d'erreurs de la documentation : chacun est reproduit par une requête et la réponse doit être identique à
 * l'exemple (même JSON, même code HTTP). Le 403 n'a pas de cause reproductible (droits du jeton) : il passe par un
 * scénario sans corps, dont le corps par défaut doit être celui de la documentation.
 */
/**
 * @return mixed Valeur de l'exemple nommé de la documentation
 */
function docExample(string $doc, string $docPath, string $method, int $status, string $name)
{
	global $api;
	$spec = $api->spec($doc);
	$r = $spec['paths'][$docPath][strtolower($method)]['responses'][(string) $status] ?? null;
	while (is_array($r) && isset($r['$ref'])) {
		$t = $spec;
		foreach (explode('/', substr($r['$ref'], 2)) as $x) {
			$t = $t[$x];
		}
		$r = $t;
	}
	$examples = $r['content']['application/json']['examples'] ?? [];
	if (!isset($examples[$name]['value'])) {
		fwrite(STDERR, '❌ Exemple « ' . $name . ' » absent de ' . $doc . ' ' . $method . ' ' . $docPath . ' ' . $status . "\n");
		exit(2);
	}
	return json_decode((string) json_encode($examples[$name]['value']), true);
}
$auth = ['Authorization' => $cred['slug'] . ':' . $cred['secret_key']];
$someTx = $withAttachment ?? null;
$siAny = $all[0];
$operations = [
	// Page, chemin OpenAPI, méthode, chemin réel, corps
	[$D['org'], '/v2/organization', 'GET', '/v2/organization', null],
	[$D['txs'], '/v2/transactions', 'GET', '/v2/transactions?iban=' . $iban, null],
	[$D['tx'], '/v2/transactions/{id}', 'GET', '/v2/transactions/' . ($someTx['id'] ?? 'x'), null],
	[$D['sts'], '/v2/statements', 'GET', '/v2/statements', null],
	[$D['st'], '/v2/statements/{id}', 'GET', '/v2/statements/' . ($statements[0]['id'] ?? 'x'), null],
	[$D['att'], '/v2/attachments/{id}', 'GET', '/v2/attachments/' . $attachmentIds[0], null],
	[$D['sis'], '/v2/supplier_invoices', 'GET', '/v2/supplier_invoices', null],
	[$D['si'], '/v2/supplier_invoices/{id}', 'GET', '/v2/supplier_invoices/' . $siAny['id'], null],
	[$D['rej'], '/v2/supplier_invoices/{id}/reject', 'POST', '/v2/supplier_invoices/' . $siAny['id'] . '/reject', '{"supplier_invoice":{"declined_note":"x"}}'],
	[$D['paid'], '/v2/supplier_invoices/{id}/mark_as_paid', 'POST', '/v2/supplier_invoices/' . $siAny['id'] . '/mark_as_paid', '{"supplier_invoice":{}}'],
	[$D['eis'], '/v2/einvoicing/settings', 'GET', '/v2/einvoicing/settings', null],
	[$D['cert'], '/v2/bank_accounts/{id}/iban_certificate', 'GET', '/v2/bank_accounts/' . $accounts[0]['id'] . '/iban_certificate', null],
];
$cases = [];
foreach ($operations as [$doc, $docPath, $method, $path, $body]) {
	$cases[] = [$doc, $docPath, $method, 401, 'authorization_header_missing', $path, [], $body, null];
	$cases[] = [$doc, $docPath, $method, 401, 'authorization_token_invalid', $path, ['Authorization' => $cred['slug'] . ':mauvaise-cle'], $body, null];
	$cases[] = [$doc, $docPath, $method, 403, 'Insufficient permissions', $path, $auth, $body, ['status' => 403]];
	if (!in_array($docPath, ['/v2/transactions', '/v2/supplier_invoices/{id}/mark_as_paid', '/v2/einvoicing/settings', '/v2/bank_accounts/{id}/iban_certificate'], true)) {
		$cases[] = [$doc, $docPath, $method, 400, 'Authorization field missing', $path, ['Authorization' => ''], $body, null];
	}
}
$q = '/v2/transactions?iban=' . $iban;
foreach ([
	[400, 'Empty with_attachments', $q . '&with_attachments='],
	[400, 'Invalid date', $q . '&created_at_from=hier'],
	[400, 'Invalid date range', $q . '&created_at_from=2026-02-01T00:00:00.000Z&created_at_to=2026-01-01T00:00:00.000Z'],
	[400, 'Invalid sort field', $q . '&sort_by=foo:desc'],
	[400, 'Invalid sort order', $q . '&sort_by=settled_at:up'],
	[400, 'Invalid status', $q . '&status[]=foo'],
	[404, 'Bank account not found', '/v2/transactions?bank_account_id=00000000-0000-4000-8000-000000000000'],
	[422, 'Missing query parameter', '/v2/transactions'],
	[422, 'per_page sent as an array', $q . '&per_page[]=10'],
	[422, 'Invalid page', $q . '&page=abc'],
	[422, 'Page below 1', $q . '&page=0'],
	[422, 'Search limit reached', $q . '&per_page=100&page=101'],
] as [$status, $name, $path]) {
	$cases[] = [$D['txs'], '/v2/transactions', 'GET', $status, $name, $path, $auth, null, null];
}
$cases[] = [$D['txs'], '/v2/transactions', 'GET', 500, 'Internal error', $q, $auth, null, ['status' => 500]];
$cases[] = [$D['txs'], '/v2/transactions', 'GET', 503, 'Search unavailable', $q, $auth, null, ['status' => 503]];
$cases[] = [$D['tx'], '/v2/transactions/{id}', 'GET', 404, 'id not found', '/v2/transactions/00000000-0000-4000-8000-000000000000', $auth, null, null];
$cases[] = [$D['st'], '/v2/statements/{id}', 'GET', 404, 'id not found', '/v2/statements/00000000-0000-4000-8000-000000000000', $auth, null, null];
$cases[] = [$D['cert'], '/v2/bank_accounts/{id}/iban_certificate', 'GET', 400, 'unsupported_locale', '/v2/bank_accounts/' . $accounts[0]['id'] . '/iban_certificate?locale=xx', $auth, null, null];
$cases[] = [$D['sts'], '/v2/statements', 'GET', 422, 'Invalid filters', '/v2/statements?ibans[]=' . $iban . '&bank_account_ids[]=' . $accounts[0]['id'], $auth, null, null];
if ($scheduled !== null) {
	$cases[] = [$D['paid'], '/v2/supplier_invoices/{id}/mark_as_paid', 'POST', 400, 'invalid_transition', '/v2/supplier_invoices/' . $scheduled['id'] . '/mark_as_paid', $auth, '{"supplier_invoice":{}}', null];
}
if ($payable !== null) {
	http('POST', $base . '/v2/supplier_invoices/' . $payable['id'] . '/mark_as_paid', $auth, '{"supplier_invoice":{"payment_date":"2026-11-20"}}');
	$cases[] = [$D['paid'], '/v2/supplier_invoices/{id}/mark_as_paid', 'POST', 422, 'already_paid_with_different_payment_date', '/v2/supplier_invoices/' . $payable['id'] . '/mark_as_paid', $auth, '{"supplier_invoice":{"payment_date":"2026-11-21"}}', null];
}
$exampleCount = 0;
foreach ($cases as [$doc, $docPath, $method, $status, $name, $path, $headers, $body, $scenario]) {
	if ($scenario !== null) {
		http('POST', $base . '/__mock/scenarios', [], (string) json_encode($scenario + ['method' => $method, 'path' => strtok($path, '?'), 'times' => 1]));
	}
	$expectedBody = docExample($doc, $docPath, $method, $status, $name);
	$res = http($method, $base . $path, $headers, $body);
	$exampleCount++;
	expect('exemple « ' . $name . ' » de ' . $method . ' ' . $docPath, $res['status'] === $status && $res['json'] === $expectedBody,
		'code ' . $res['status'] . ' (attendu ' . $status . ")\n      doc  : " . json_encode($expectedBody, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n      nous : " . $res['body']);
}
http('DELETE', $base . '/__mock/scenarios');
echo '   ' . $exampleCount . " exemples d'erreurs de la documentation rejoués\n";

/* Scénarios d'erreur et remise à zéro */
http('POST', $base . '/__mock/scenarios', [], '{"method":"GET","path":"/v2/organization","status":503,"times":1}');
$r = http('GET', $base . '/v2/organization', ['Authorization' => $cred['slug'] . ':' . $cred['secret_key']]);
expect('scénario 503 appliqué', $r['status'] === 503 && ($r['headers']['retry-after'] ?? '') !== '');
$r = http('GET', $base . '/v2/organization', ['Authorization' => $cred['slug'] . ':' . $cred['secret_key']]);
expect('scénario consommé', $r['status'] === 200);
http('POST', $base . '/__mock/reset');
if ($toReview !== null) {
	$r = http('GET', $base . '/v2/supplier_invoices/' . $toReview['id'], ['Authorization' => $cred['slug'] . ':' . $cred['secret_key']]);
	expect('remise à zéro des écritures', ($r['json']['supplier_invoice']['status'] ?? '') === 'to_review');
}
http('POST', $base . '/__mock/reset');

/*
 * Couverture : une réponse identique à la documentation contient chaque propriété documentée de chaque objet (null
 * quand elle est sans valeur, comme le fait l'API), et chaque objet vide reste un objet.
 */
echo "\n🔎 Couverture des propriétés documentées\n";
$conditionalSeen = [];
foreach ($coverage as $op => $paths) {
	$missing = [];
	foreach ($paths as $path => [$seen, $present]) {
		if ($present < $seen) {
			$why = null;
			foreach (CONDITIONAL_PROPERTIES as $re => $reason) {
				if (preg_match($re, $path)) {
					$why = $reason;
					break;
				}
			}
			if ($why !== null) {
				$conditionalSeen[$why] = true;
				continue;
			}
			$missing[] = $path . ($present === 0 ? ' (jamais renvoyée)' : ' (absente de ' . ($seen - $present) . '/' . $seen . ' objets)');
		}
	}
	$shape = [];
	foreach (array_unique($shapeErrors[$op] ?? []) as $error) {
		if (preg_match('#^\$\.errors : liste alors que le type est object$#', $error)) {
			continue; // Écart connu des 404 (KNOWN_DEVIATIONS)
		}
		$shape[] = $error;
	}
	if ($missing || $shape) {
		$stats['fail']++;
		echo '❌ ' . $op . "\n      " . implode("\n      ", array_merge($shape, $missing)) . "\n";
	} else {
		$stats['ok']++;
	}
}
printf("   %d opérations, %d chemins de propriétés documentés\n", count($coverage), array_sum(array_map('count', $coverage)));
foreach (array_keys($conditionalSeen) as $why) {
	echo '   ℹ️  absente quand la doc le prévoit : ' . $why . "\n";
}

/*
 * Exemples de réponses 200 de la documentation : chaque clé d'un objet d'exemple doit exister dans nos objets au même
 * chemin, et un de nos objets qui a exactement les mêmes clés qu'un objet d'exemple doit les avoir dans le même ordre.
 */
echo "\n🔎 Comparaison avec les exemples de réponse de la documentation\n";
$exampleObjects = 0;
foreach ($bodies as $op => $b) {
	$spec = $api->spec($b['doc']);
	$r = $spec['paths'][$b['path']][strtolower($b['method'])]['responses']['200'] ?? [];
	$examples = [];
	foreach ($r['content']['application/json']['examples'] ?? [] as $e) {
		if (array_key_exists('value', $e)) {
			$examples[] = json_decode((string) json_encode($e['value']));
		}
	}
	if (!$examples) {
		continue;
	}
	$ex = [];
	foreach ($examples as $e) {
		objectKeys($e, '$', $ex);
	}
	$ours = [];
	foreach ($b['values'] as $v) {
		objectKeys($v, '$', $ours);
	}
	$problems = [];
	foreach ($ex as $path => $lists) {
		$exampleObjects += count($lists);
		if (!isset($ours[$path])) {
			$problems[] = $path . ' : objet de l\'exemple jamais renvoyé';
			continue;
		}
		$ourKeys = array_unique(array_merge(...$ours[$path]));
		$absent = array_diff(array_unique(array_merge(...$lists)), $ourKeys);
		if ($absent) {
			$problems[] = $path . ' : clés de l\'exemple jamais renvoyées : ' . implode(', ', $absent);
		}
		foreach ($lists as $exampleKeys) {
			foreach ($ours[$path] as $keys) {
				if ($keys !== $exampleKeys && count($keys) === count($exampleKeys) && !array_diff($keys, $exampleKeys)) {
					$problems[] = $path . " : ordre des clés différent\n        doc  : " . implode(',', $exampleKeys) . "\n        nous : " . implode(',', $keys);
					break 2;
				}
			}
		}
	}
	if ($problems) {
		$stats['fail']++;
		echo '❌ ' . $op . "\n      " . implode("\n      ", $problems) . "\n";
	} else {
		$stats['ok']++;
	}
}
printf("   %d objets d'exemple comparés\n", $exampleObjects);

echo "\n";
foreach ($deviationsSeen as $why => $n) {
	echo '   ℹ️  écart connu (' . $n . ' fois) : ' . $why . "\n";
}
printf("%s %d contrôles réussis, %d échecs, %d codes non documentés ; %d transactions, %d relevés, %d pièces jointes, %d factures, %d téléchargements\n",
	$stats['fail'] ? '❌' : '✅', $stats['ok'], $stats['fail'], $stats['undocumented'], $txCount, count($statements), count($attachmentIds), count($all), $downloads);
exit($stats['fail'] ? 1 : 0);
