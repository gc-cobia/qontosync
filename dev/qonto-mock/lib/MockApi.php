<?php
/*
 * QontoSync faux serveur Qonto : les points d'API émulés, d'après la documentation locale (dev/docs-qonto/).
 *
 * Deux environnements, mêmes données et mêmes identifiants :
 *   - production (hôte thirdparty.qonto.com, ou chemin direct /v2/...) ;
 *   - sandbox (hôte thirdparty-sandbox.staging.qonto.co, ou chemin direct /sandbox/v2/...) : l'en-tête
 *     X-Qonto-Staging-Token est exigé en plus, et la facturation électronique n'existe pas (comme chez Qonto) :
 *     /v2/einvoicing/settings répond 404 et les factures fournisseurs reçues par e-invoicing sont absentes.
 *
 * Routes de pilotage, sur le port direct seulement (jamais par le proxy) :
 *   GET    /__mock/health      état du serveur et volume des données
 *   POST   /__mock/reset       remet la copie de travail à zéro (écritures, scénarios, journal)
 *   POST   /__mock/scenarios   ajoute un scénario d'erreur, ex. {"method":"GET","path":"/v2/transactions","status":500,"times":1}
 *                              (path accepte * ; options : mode, delay_ms, body, headers)
 *   GET    /__mock/scenarios   scénarios actifs ;  DELETE /__mock/scenarios  les retire
 *   GET    /__mock/requests    requêtes reçues depuis la dernière remise à zéro
 * Téléchargements « pré-signés » (relevés, pièces jointes) : /__files/<chemin>?X-Amz-Date=…&X-Amz-Expires=…&X-Amz-Signature=…
 */

namespace QontoMock;

require_once __DIR__ . '/Http.php';
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Fake.php';

class MockApi
{
	const HOST_PRODUCTION = 'thirdparty.qonto.com';
	const HOST_SANDBOX = 'thirdparty-sandbox.staging.qonto.co';
	/** Durée de validité des URL de téléchargement (secondes) */
	const URL_TTL = 1800;
	/** Date d'entrée en vigueur du code AFNOR obligatoire pour rejeter une facture électronique française */
	const AFNOR_REASON_REQUIRED_FROM = '2026-09-01';

	const TRANSACTION_STATUSES = ['pending', 'declined', 'completed', 'reversed'];
	const REASON_CODES = ['TX_TVA_ERR', 'MONTANTTOTAL_ERR', 'CALCUL_ERR', 'NON_CONFORME', 'DOUBLON', 'DEST_ERR', 'TRANSAC_INC', 'EMMET_INC', 'CONTRAT_TERM', 'DOUBLE_FACT', 'CMD_ERR', 'ADR_ERR', 'REF_CT_ABSENT'];

	/** @var Store */
	private $store;
	/** @var string production ou sandbox (requête en cours) */
	private $mode = 'production';

	public function __construct(Store $store)
	{
		$this->store = $store;
	}

	/**
	 * Traiter une requête.
	 *
	 * @param Request $req Requête
	 * @return Response
	 */
	public function handle(Request $req): Response
	{
		$start = microtime(true);
		$path = $req->path;
		$host = strtolower(preg_replace('/:\d+$/', '', $req->headers['host'] ?? ''));
		$this->mode = ($host === self::HOST_SANDBOX) ? 'sandbox' : 'production';
		if ($req->direct && preg_match('#^/sandbox(/.*)$#', $path, $m)) {
			$this->mode = 'sandbox';
			$path = $m[1];
		}

		if (strncmp($path, '/__mock/', 8) === 0) {
			// Le pilotage ne passe pas par le proxy : seul le port direct l'expose
			return $req->direct ? $this->admin($req, $path) : Response::error(404, 'not_found', 'Not found');
		}
		if (strncmp($path, '/__files/', 9) === 0) {
			$res = $this->download($req, substr($path, 9));
		} else {
			$res = $this->api($req, $path);
		}
		$res->headers['X-Tyk-Trace-Id'] = bin2hex(random_bytes(16));
		$res->headers['X-Qonto-Mock-Mode'] = $this->mode;
		$this->store->logRequest([
			'at' => gmdate('Y-m-d\TH:i:s\Z'),
			'mode' => $this->mode,
			'method' => $req->method,
			'path' => $path,
			'query' => $req->rawQuery,
			'body' => $req->body !== '' ? mb_strimwidth($req->body, 0, 2000) : null,
			'status' => $res->status,
			'ms' => (int) round((microtime(true) - $start) * 1000),
		]);
		return $res;
	}

	/**
	 * Points d'API (/v2/...), après les scénarios d'erreur et l'authentification.
	 *
	 * @param Request $req  Requête
	 * @param string  $path Chemin (sans le préfixe /sandbox)
	 * @return Response
	 */
	private function api(Request $req, string $path): Response
	{
		$scenario = $this->store->takeScenario($req->method, $path, $this->mode);
		if ($scenario !== null) {
			if (!empty($scenario['delay_ms'])) {
				usleep(1000 * (int) $scenario['delay_ms']);
			}
			if (!empty($scenario['status'])) {
				return $this->scenarioResponse($scenario);
			}
		}

		$auth = $this->authenticate($req);
		if ($auth !== null) {
			return $auth;
		}

		$m = $req->method;
		if ($m === 'GET' && $path === '/v2/organization') {
			return Response::json(200, ['organization' => self::publicView($this->store->data('organization'))]);
		}
		if ($m === 'GET' && $path === '/v2/transactions') {
			return $this->listTransactions($req);
		}
		if ($m === 'GET' && preg_match('#^/v2/transactions/([^/]+)$#', $path, $mm)) {
			return $this->getTransaction($req, $mm[1]);
		}
		if ($m === 'GET' && $path === '/v2/statements') {
			return $this->listStatements($req);
		}
		if ($m === 'GET' && preg_match('#^/v2/statements/([^/]+)$#', $path, $mm)) {
			foreach ($this->store->data('statements') as $s) {
				if ($s['id'] === $mm[1]) {
					return Response::json(200, ['statement' => $this->statementView($req, $s)]);
				}
			}
			return Response::error(404, 'not_found', 'statement not found', ['parameter' => 'id']);
		}
		if ($m === 'GET' && preg_match('#^/v2/attachments/([^/]+)$#', $path, $mm)) {
			$a = $this->attachment($mm[1]);
			return ($a === null)
				? Response::error(404, 'not_found', 'Attachment not found', ['parameter' => 'id'])
				: Response::json(200, ['attachment' => $this->attachmentView($req, $a)]);
		}
		if ($m === 'GET' && $path === '/v2/supplier_invoices') {
			return $this->listSupplierInvoices($req);
		}
		if (preg_match('#^/v2/supplier_invoices/([^/]+)(/reject|/mark_as_paid)?$#', $path, $mm)) {
			$action = $mm[2] ?? '';
			if ($m === 'GET' && $action === '') {
				$si = $this->supplierInvoice($mm[1]);
				return ($si === null)
					? Response::error(404, 'not_found', 'Supplier invoice not found', ['parameter' => 'id'])
					: Response::json(200, ['supplier_invoice' => self::publicView($si)]);
			}
			if ($m === 'POST' && $action === '/reject') {
				return $this->rejectSupplierInvoice($req, $mm[1]);
			}
			if ($m === 'POST' && $action === '/mark_as_paid') {
				return $this->markSupplierInvoiceAsPaid($req, $mm[1]);
			}
		}
		if ($m === 'GET' && preg_match('#^/v2/bank_accounts/([^/]+)/iban_certificate$#', $path, $mm)) {
			return $this->ibanCertificate($req, $mm[1]);
		}
		if ($m === 'GET' && $path === '/v2/einvoicing/settings') {
			return ($this->mode === 'sandbox')
				? Response::error(404, 'not_found', 'Not found')
				: Response::json(200, $this->store->data('einvoicing_settings'));
		}
		return Response::error(404, 'not_found', 'Not found');
	}

	/**
	 * Contrôle des identifiants : « Authorization: <slug>:<clé secrète> », plus X-Qonto-Staging-Token en sandbox.
	 *
	 * @param Request $req Requête
	 * @return Response|null Erreur, ou null si la requête est authentifiée
	 */
	private function authenticate(Request $req): ?Response
	{
		$cred = $this->store->data('credentials');
		if (!array_key_exists('authorization', $req->headers)) {
			return Response::error(401, 'authorization_header_missing', 'authorization header missing');
		}
		// En-tête présent mais vide : exemple « Authorization field missing » (400) de la documentation
		$header = trim($req->headers['authorization']);
		if ($header === '') {
			return Response::error(400, 'bad_request', 'Authorization field missing');
		}
		if (!hash_equals($cred['slug'] . ':' . $cred['secret_key'], $header)) {
			return Response::error(401, 'authorization_token_invalid', 'authorization token invalid', null, ['X-Qonto-Mock-Reason' => 'Authorization must be <slug>:<secret_key> of dev/qonto-mock/data/credentials.json']);
		}
		if ($this->mode === 'sandbox' && !hash_equals((string) $cred['staging_token'], trim($req->headers['x-qonto-staging-token'] ?? ''))) {
			return Response::error(401, 'authorization_token_invalid', 'authorization token invalid', null, ['X-Qonto-Mock-Reason' => 'Sandbox requests need the X-Qonto-Staging-Token of dev/qonto-mock/data/credentials.json']);
		}
		return null;
	}

	/**
	 * Réponse d'un scénario d'erreur (corps par défaut selon le code, au format de l'API).
	 *
	 * @param array<string, mixed> $sc Scénario
	 * @return Response
	 */
	private function scenarioResponse(array $sc): Response
	{
		$status = (int) $sc['status'];
		$headers = array_map('strval', (array) ($sc['headers'] ?? []));
		if (isset($sc['body'])) {
			return Response::json($status, $sc['body'], $headers);
		}
		$defaults = [
			400 => ['bad_request', 'Bad request'],
			401 => ['authorization_token_invalid', 'authorization token invalid'],
			403 => ['forbidden', 'User does not have sufficient permissions for this action.'],
			404 => ['not_found', 'Not found'],
			422 => ['unprocessable_entity', 'Unprocessable entity'],
			429 => ['too_many_requests', 'Too many requests'],
			500 => ['internal_error', 'Internal server error'],
			503 => ['service_unavailable', 'The transaction search backend is unavailable, please retry.'],
		];
		if (in_array($status, [429, 503], true) && !isset($headers['Retry-After'])) {
			$headers['Retry-After'] = '60';
		}
		[$code, $detail] = $defaults[$status] ?? ['error', 'Error'];
		return Response::error($status, $code, $detail, null, $headers);
	}

	/* ---------- Transactions ---------- */

	/**
	 * GET /v2/transactions : filtres, tri et pagination comme décrits par la documentation.
	 *
	 * @param Request $req Requête
	 * @return Response
	 */
	private function listTransactions(Request $req): Response
	{
		$accountId = $req->param('bank_account_id');
		$iban = $req->param('iban');
		if (($accountId === null || $accountId === '') && ($iban === null || $iban === '')) {
			return Response::error(422, 'missing', 'bank_account_id or iban is missing');
		}
		$account = null;
		foreach ($this->store->data('organization')['bank_accounts'] as $acc) {
			if (($accountId !== null && $accountId !== '') ? $acc['id'] === $accountId : $acc['iban'] === str_replace(' ', '', (string) $iban)) {
				$account = $acc;
			}
		}
		if ($account === null) {
			return Response::error(404, 'not_found', 'Bank account not found', ['parameter' => ($accountId !== null && $accountId !== '') ? 'bank_account_id' : 'iban']);
		}

		$errors = [];
		$statuses = $req->list('status') ?: ['completed'];
		if (array_diff($statuses, self::TRANSACTION_STATUSES)) {
			$errors[] = ['code' => 'status_invalid', 'detail' => "status At least one status isn't valid", 'source' => ['pointer' => '/status']];
		}
		$ranges = [];
		foreach (['updated_at', 'created_at', 'emitted_at', 'settled_at'] as $field) {
			$bounds = [];
			foreach (['from', 'to'] as $side) {
				$name = $field . '_' . $side;
				$value = $req->param($name);
				if ($value === null || $value === '') {
					continue;
				}
				$ts = self::parseDate($value);
				if ($ts === null) {
					$errors[] = ['code' => 'date_invalid', 'detail' => $name . " The datetime in %s param isn't well formatted (ISO 8601) or year is out of range", 'source' => ['pointer' => '/' . $name]];
					continue;
				}
				$bounds[$side] = $ts;
			}
			if (isset($bounds['from'], $bounds['to']) && $bounds['from'] > $bounds['to']) {
				$errors[] = ['code' => 'invalid_date_range', 'detail' => $field . '_from ' . $field . '_from cannot be greater than ' . $field . '_to', 'source' => ['pointer' => '/' . $field . '_from']];
			}
			if ($bounds) {
				$ranges[$field] = $bounds;
			}
		}
		$withAttachments = $req->param('with_attachments');
		if ($withAttachments === '') {
			$errors[] = ['code' => 'invalid', 'detail' => 'with_attachments must be filled', 'source' => ['pointer' => '/with_attachments']];
		}
		$sortBy = $req->param('sort_by', 'settled_at:desc');
		if (!preg_match('/^(created_at|updated_at|settled_at|emitted_at)?(:(asc|desc)?)?$/', (string) $sortBy, $sm)) {
			$detail = preg_match('/:(.*)$/', (string) $sortBy, $o) && !in_array($o[1], ['asc', 'desc', ''], true) && preg_match('/^(created_at|updated_at|settled_at|emitted_at)?:/', (string) $sortBy)
				? 'sort_by Sort order is invalid' : 'sort_by Sort field is invalid';
			$errors[] = ['code' => 'sort_invalid', 'detail' => $detail, 'source' => ['pointer' => '/sort_by']];
		}
		if ($errors) {
			return Response::json(400, ['errors' => $errors]);
		}
		$pagination = $this->pagination($req, 100, true);
		if ($pagination instanceof Response) {
			return $pagination;
		}

		$side = $req->param('side');
		$opTypes = $req->list('operation_type');
		$rows = [];
		foreach ($this->store->data('transactions') as $t) {
			if ($t['bank_account_id'] !== $account['id'] || !in_array($t['status'], $statuses, true)) {
				continue;
			}
			if ($side !== null && $side !== '' && $t['side'] !== $side) {
				continue;
			}
			if ($opTypes && !in_array($t['operation_type'], $opTypes, true)) {
				continue;
			}
			if ($withAttachments !== null && (($withAttachments === 'true') !== !empty($t['attachment_ids']))) {
				continue;
			}
			foreach ($ranges as $field => $bounds) {
				$ts = $t[$field] !== null ? (int) strtotime($t[$field]) : null;
				if ($ts === null || (isset($bounds['from']) && $ts < $bounds['from']) || (isset($bounds['to']) && $ts > $bounds['to'])) {
					continue 2;
				}
			}
			$rows[] = $t;
		}
		$field = ($sm[1] ?? '') !== '' ? $sm[1] : 'settled_at';
		$order = ($sm[3] ?? '') !== '' ? $sm[3] : 'desc';
		usort($rows, static function ($a, $b) use ($field, $order) {
			// Sans date de règlement (en attente, refusée) : comptée comme la plus récente
			$va = $a[$field] ?? '9999';
			$vb = $b[$field] ?? '9999';
			$cmp = [$va, $a['id']] <=> [$vb, $b['id']];
			return $order === 'asc' ? $cmp : -$cmp;
		});
		[$page, $perPage] = $pagination;
		$includes = $req->list('includes');
		$items = array_map(fn($t) => $this->transactionView($req, $t, $includes), array_slice($rows, ($page - 1) * $perPage, $perPage));
		return Response::json(200, ['transactions' => $items, 'meta' => self::meta(count($rows), $page, $perPage)]);
	}

	/**
	 * GET /v2/transactions/{id}
	 *
	 * @param Request $req Requête
	 * @param string  $id  Identifiant
	 * @return Response
	 */
	private function getTransaction(Request $req, string $id): Response
	{
		foreach ($this->store->data('transactions') as $t) {
			if ($t['id'] === $id) {
				return Response::json(200, ['transaction' => $this->transactionView($req, $t, $req->list('includes'))]);
			}
		}
		return Response::error(404, 'not_found', 'Transaction not found', ['parameter' => 'id']);
	}

	/**
	 * Transaction telle que l'API la renvoie, avec les ressources demandées par includes[].
	 *
	 * @param Request              $req      Requête
	 * @param array<string, mixed> $t        Transaction de la base
	 * @param string[]             $includes vat_details, labels, attachments
	 * @return array<string, mixed>
	 */
	private function transactionView(Request $req, array $t, array $includes): array
	{
		$view = self::publicView($t);
		// La base est lue en tableaux PHP : l'objet vide « logo »: {} doit rester un objet en JSON
		if ($view['logo'] === []) {
			$view['logo'] = new \stdClass();
		}
		if (in_array('vat_details', $includes, true)) {
			$view['vat_details'] = $t['_vat_details'] ?? ['items' => []];
		}
		// Ordre de l'exemple « With includes » de la documentation : vat_details, attachments, labels
		if (in_array('attachments', $includes, true)) {
			$view['attachments'] = [];
			foreach ($t['attachment_ids'] as $id) {
				$a = $this->attachment($id);
				if ($a !== null) {
					$view['attachments'][] = $this->attachmentView($req, $a);
				}
			}
		}
		if (in_array('labels', $includes, true)) {
			$view['labels'] = [];
			foreach ($this->store->data('labels') as $label) {
				if (in_array($label['id'], $t['label_ids'], true)) {
					$view['labels'][] = $label;
				}
			}
		}
		return $view;
	}

	/* ---------- Relevés et pièces jointes ---------- */

	/**
	 * GET /v2/statements
	 *
	 * @param Request $req Requête
	 * @return Response
	 */
	private function listStatements(Request $req): Response
	{
		$ibans = array_map(static fn($i) => str_replace(' ', '', $i), $req->list('ibans'));
		$accountIds = $req->list('bank_account_ids');
		if ($ibans && $accountIds) {
			return Response::error(422, 'invalid_filters_params', 'cannot filter by both ibans and bank_account_ids', ['pointer' => '/']);
		}
		$errors = [];
		$periods = [];
		foreach (['period_from', 'period_to'] as $name) {
			$value = $req->param($name);
			if ($value === null || $value === '') {
				continue;
			}
			$p = self::parsePeriod($value);
			if ($p === null) {
				$errors[] = ['code' => 'invalid', 'detail' => $name . ' is invalid', 'source' => ['parameter' => $name]];
			} else {
				$periods[$name] = $p;
			}
		}
		$sortBy = $req->param('sort_by', 'period:desc');
		if (!preg_match('/^period(:(asc|desc))?$/', (string) $sortBy, $sm)) {
			$errors[] = ['code' => 'sort_invalid', 'detail' => 'sort_by Sort field is invalid', 'source' => ['parameter' => 'sort_by']];
		}
		if ($errors) {
			return Response::json(400, ['errors' => $errors]);
		}
		$pagination = $this->pagination($req, 100, false);
		if ($pagination instanceof Response) {
			return $pagination;
		}
		$accounts = [];
		foreach ($this->store->data('organization')['bank_accounts'] as $acc) {
			if ((!$ibans && !$accountIds) || in_array($acc['iban'], $ibans, true) || in_array($acc['id'], $accountIds, true)) {
				$accounts[] = $acc['id'];
			}
		}
		$rows = [];
		foreach ($this->store->data('statements') as $s) {
			$p = self::parsePeriod($s['period']);
			if (!in_array($s['bank_account_id'], $accounts, true)
				|| (isset($periods['period_from']) && $p < $periods['period_from'])
				|| (isset($periods['period_to']) && $p > $periods['period_to'])) {
				continue;
			}
			$rows[] = $s;
		}
		$desc = ($sm[2] ?? 'desc') === 'desc';
		usort($rows, static function ($a, $b) use ($desc) {
			$cmp = [self::parsePeriod($a['period']), $a['id']] <=> [self::parsePeriod($b['period']), $b['id']];
			return $desc ? -$cmp : $cmp;
		});
		[$page, $perPage] = $pagination;
		$items = array_map(fn($s) => $this->statementView($req, $s), array_slice($rows, ($page - 1) * $perPage, $perPage));
		return Response::json(200, ['statements' => $items, 'meta' => self::meta(count($rows), $page, $perPage)]);
	}

	/**
	 * @param Request              $req Requête
	 * @param array<string, mixed> $s   Relevé de la base
	 * @return array<string, mixed>
	 */
	private function statementView(Request $req, array $s): array
	{
		$view = self::publicView($s);
		$view['file']['file_url'] = $this->signedUrl($req, $s['file']['_path']);
		return $view;
	}

	/**
	 * @param string $id Identifiant
	 * @return array<string, mixed>|null Pièce jointe de la base
	 */
	private function attachment(string $id): ?array
	{
		foreach ($this->store->data('attachments') as $a) {
			if ($a['id'] === $id) {
				// En sandbox, les documents des factures reçues par e-invoicing n'existent pas
				if ($this->mode === 'sandbox' && strncmp($a['_path'], 'files/einvoices/', 16) === 0) {
					foreach ($this->store->data('supplier_invoices') as $si) {
						if (($si['source'] === 'e_invoicing') && in_array($id, [$si['attachment_id'], $si['display_attachment_id']], true)) {
							return null;
						}
					}
				}
				return $a;
			}
		}
		return null;
	}

	/**
	 * @param Request              $req Requête
	 * @param array<string, mixed> $a   Pièce jointe de la base
	 * @return array<string, mixed>
	 */
	private function attachmentView(Request $req, array $a): array
	{
		$view = self::publicView($a);
		// Ordre de l'exemple de la documentation : url avant probative_attachment
		$probative = $view['probative_attachment'] ?? null;
		unset($view['probative_attachment']);
		$view['url'] = $this->signedUrl($req, $a['_path']);
		if ($probative !== null) {
			$probative['url'] = $this->signedUrl($req, $a['probative_attachment']['_path']);
			$view['probative_attachment'] = $probative;
		}
		return $view;
	}

	/**
	 * URL de téléchargement signée et limitée dans le temps (comme les URL S3 pré-signées de Qonto).
	 *
	 * @param Request $req  Requête (origine de l'URL)
	 * @param string  $path Chemin du fichier dans data/
	 * @return string
	 */
	private function signedUrl(Request $req, string $path): string
	{
		$date = gmdate('Ymd\THis\Z');
		$signature = hash_hmac('sha256', $path . '|' . $date . '|' . self::URL_TTL, $this->store->signingSecret());
		return $req->origin . '/__files/' . implode('/', array_map('rawurlencode', explode('/', $path)))
			. '?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Date=' . $date . '&X-Amz-Expires=' . self::URL_TTL . '&X-Amz-Signature=' . $signature;
	}

	/**
	 * GET /__files/... : fichier d'une URL signée. Les erreurs imitent S3 (XML, 403).
	 *
	 * @param Request $req  Requête
	 * @param string  $path Chemin du fichier dans data/
	 * @return Response
	 */
	private function download(Request $req, string $path): Response
	{
		$s3 = static fn(string $code, string $message) => new Response(403, '<?xml version="1.0" encoding="UTF-8"?>' . "\n<Error><Code>" . $code . '</Code><Message>' . $message . '</Message></Error>', ['Content-Type' => 'application/xml']);
		$date = (string) $req->param('X-Amz-Date', '');
		$ttl = (string) $req->param('X-Amz-Expires', '');
		$signature = (string) $req->param('X-Amz-Signature', '');
		if ($req->method !== 'GET' || !hash_equals(hash_hmac('sha256', $path . '|' . $date . '|' . $ttl, $this->store->signingSecret()), $signature)) {
			return $s3('SignatureDoesNotMatch', 'The request signature we calculated does not match the signature you provided.');
		}
		$signedAt = \DateTimeImmutable::createFromFormat('Ymd\THis\Z', $date, new \DateTimeZone('UTC'));
		if ($signedAt === false || $signedAt->getTimestamp() + (int) $ttl < time()) {
			return $s3('AccessDenied', 'Request has expired');
		}
		$file = $this->store->filePath($path);
		if ($file === null) {
			return new Response(404, '<?xml version="1.0" encoding="UTF-8"?>' . "\n<Error><Code>NoSuchKey</Code><Message>The specified key does not exist.</Message></Error>", ['Content-Type' => 'application/xml']);
		}
		$types = ['pdf' => 'application/pdf', 'xml' => 'application/xml'];
		return new Response(200, (string) file_get_contents($file), [
			'Content-Type' => $types[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream',
			'Content-Disposition' => 'attachment; filename="' . basename($file) . '"',
		]);
	}

	/* ---------- Comptes ---------- */

	/**
	 * GET /v2/bank_accounts/{id}/iban_certificate : certificat d'IBAN (PDF) d'un compte de l'organisation.
	 *
	 * Refus documentés, rejoués à l'identique : locale hors liste (unsupported_locale), IBAN pas encore créé
	 * (pending_iban : IBAN masqué, le pays suivi de X seulement). kyb_not_accepted ne se produit pas, la fausse
	 * organisation a passé ses contrôles : l'obtenir par un scénario avec body.
	 * La documentation réserve aussi le certificat aux comptes actifs et non externes, sans donner la réponse : le faux
	 * serveur renvoie alors une 400 iban_generation_failed sur le modèle des refus documentés (réponse non documentée).
	 *
	 * @param Request $req Requête
	 * @param string  $id  Identifiant du compte
	 * @return Response
	 */
	private function ibanCertificate(Request $req, string $id): Response
	{
		$locale = $req->param('locale');
		if ($locale !== null && !in_array($locale, ['en', 'fr', 'it', 'de', 'es', 'pt', 'nl'], true)) {
			return Response::error(400, 'not_included', 'locale must be one of: en, fr, it, de, es, pt, nl', ['pointer' => '/locale']);
		}
		$org = $this->store->data('organization');
		$account = null;
		foreach ($org['bank_accounts'] as $a) {
			if ($a['id'] === $id) {
				$account = $a;
				break;
			}
		}
		if ($account === null) {
			return Response::error(404, 'not_found', 'Bank account not found', ['parameter' => 'id']);
		}
		if (preg_match('/^[A-Z]{2}X+$/', (string) $account['iban'])) {
			return Response::error(400, 'iban_generation_failed', 'IBAN is not created');
		}
		if (!empty($account['is_external_account'])) {
			return Response::error(400, 'iban_generation_failed', 'Qonto cannot generate an IBAN certificate for an external business account');
		}
		if ($account['status'] !== 'active') {
			return Response::error(400, 'iban_generation_failed', 'The business account must be active');
		}
		$title = 'Certificat d\'IBAN ' . $account['name'];
		return new Response(200, Fake::pdf([[
			'Certificat d\'IBAN',
			'',
			'Titulaire : ' . $org['legal_name'],
			'Adresse : ' . $org['legal_address'],
			'Compte : ' . $account['name'],
			'IBAN : ' . $account['iban'],
			'BIC : ' . $account['bic'],
			'',
			'Langue : ' . ($locale ?? $org['locale']),
			'Document de test généré pour le faux serveur Qonto de QontoSync.',
		]], $title), ['Content-Type' => 'application/pdf']);
	}

	/* ---------- Factures fournisseurs ---------- */

	/**
	 * @param string $id Identifiant
	 * @return array<string, mixed>|null Facture (copie de travail appliquée), null si absente de l'environnement
	 */
	private function supplierInvoice(string $id): ?array
	{
		foreach ($this->visibleSupplierInvoices() as $si) {
			if ($si['id'] === $id) {
				return $si;
			}
		}
		return null;
	}

	/**
	 * Factures de l'environnement courant : en sandbox, pas de factures reçues par e-invoicing.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function visibleSupplierInvoices(): array
	{
		$all = $this->store->supplierInvoices();
		if ($this->mode !== 'sandbox') {
			return $all;
		}
		return array_values(array_filter($all, static fn($si) => $si['source'] !== 'e_invoicing'));
	}

	/**
	 * GET /v2/supplier_invoices
	 *
	 * @param Request $req Requête
	 * @return Response
	 */
	private function listSupplierInvoices(Request $req): Response
	{
		$errors = [];
		$statuses = array_merge($req->list('filter[status]'));
		$sources = $req->list('filter[source]');
		$ids = $req->list('filter[ids]');
		$supplierIds = $req->list('filter[supplier_id]');
		$currencies = $req->list('filter[currency]');
		$ranges = [];
		foreach (['updated_at', 'created_at'] as $field) {
			foreach (['from', 'to'] as $side) {
				$name = 'filter[' . $field . '_' . $side . ']';
				$value = $req->param($name);
				if ($value === null || $value === '') {
					continue;
				}
				$ts = self::parseDate($value);
				if ($ts === null) {
					$errors[] = ['code' => 'invalid', 'detail' => $name . ' must be a RFC3339 date', 'source' => ['parameter' => $name]];
				} else {
					$ranges[$field][$side] = $ts;
				}
			}
		}
		$sortBy = (string) $req->param('sort_by', 'created_at:desc');
		$sortable = ['created_at', 'updated_at', 'issue_date', 'due_date', 'payment_date', 'total_amount', 'supplier_name', 'name', 'invoice_number'];
		if (!preg_match('/^(' . implode('|', $sortable) . ')(:(asc|desc))?$/', $sortBy, $sm)) {
			$errors[] = ['code' => 'sort_invalid', 'detail' => 'sort_by is invalid', 'source' => ['parameter' => 'sort_by']];
		}
		if ($errors) {
			return Response::json(400, ['errors' => $errors]);
		}
		$pagination = $this->pagination($req, 25, false);
		if ($pagination instanceof Response) {
			return $pagination;
		}
		$excludeCreditNotes = ($req->param('filter[exclude_credit_notes]') === 'true');
		$search = strtolower(trim((string) $req->param('query', '')));

		$rows = [];
		foreach ($this->visibleSupplierInvoices() as $si) {
			if (($statuses && !in_array($si['status'], $statuses, true))
				|| ($sources && !in_array($si['source'], $sources, true))
				|| ($ids && !in_array($si['id'], $ids, true))
				|| ($supplierIds && !in_array($si['supplier_id'] ?? '', $supplierIds, true))
				|| ($currencies && !in_array($si['total_amount']['currency'], $currencies, true))
				|| ($excludeCreditNotes && !empty($si['is_credit_note']))
				|| ($search !== '' && strpos(strtolower(($si['invoice_number'] ?? '') . ' ' . ($si['supplier_name'] ?? '')), $search) === false)) {
				continue;
			}
			foreach ($ranges as $field => $bounds) {
				$ts = (int) strtotime($si[$field]);
				if ((isset($bounds['from']) && $ts < $bounds['from']) || (isset($bounds['to']) && $ts > $bounds['to'])) {
					continue 2;
				}
			}
			$rows[] = $si;
		}
		$field = ($sm[1] === 'name') ? 'supplier_name' : $sm[1];
		$desc = ($sm[3] ?? 'asc') === 'desc';
		usort($rows, static function ($a, $b) use ($field, $desc) {
			$va = ($field === 'total_amount') ? (float) $a['total_amount']['value'] : (string) ($a[$field] ?? '');
			$vb = ($field === 'total_amount') ? (float) $b['total_amount']['value'] : (string) ($b[$field] ?? '');
			$cmp = [$va, $a['id']] <=> [$vb, $b['id']];
			return $desc ? -$cmp : $cmp;
		});
		[$page, $perPage] = $pagination;
		$items = array_map([self::class, 'publicView'], array_slice($rows, ($page - 1) * $perPage, $perPage));
		return Response::json(200, ['supplier_invoices' => $items, 'meta' => self::meta(count($rows), $page, $perPage)]);
	}

	/**
	 * POST /v2/supplier_invoices/{id}/reject
	 * Comme mark_as_paid, la documentation renvoie la facture seule (schéma SupplierInvoice), sans l'enveloppe
	 * « supplier_invoice » du GET.
	 *
	 * @param Request $req Requête
	 * @param string  $id  Identifiant
	 * @return Response
	 */
	private function rejectSupplierInvoice(Request $req, string $id): Response
	{
		$si = $this->supplierInvoice($id);
		if ($si === null) {
			return Response::error(404, 'not_found', 'Supplier invoice not found', ['parameter' => 'id']);
		}
		$body = $req->json();
		$data = is_array($body) ? ($body['supplier_invoice'] ?? null) : null;
		if (!is_array($data) || !isset($data['declined_note']) || !is_string($data['declined_note'])) {
			return Response::error(400, 'bad_request', 'supplier_invoice.declined_note is missing', ['pointer' => '/supplier_invoice/declined_note']);
		}
		if (!in_array($si['status'], ['to_review', 'to_approve', 'awaiting_payment'], true)) {
			return Response::error(400, 'invalid_transition', 'Cannot reject invoice while in ' . $si['status'] . ' status');
		}
		$code = $data['declined_reason_code'] ?? null;
		if ($code !== null && !in_array($code, self::REASON_CODES, true)) {
			return Response::error(422, 'invalid', 'declined_reason_code is not a valid AFNOR reason code', ['pointer' => '/supplier_invoice/declined_reason_code']);
		}
		$french = !empty($si['is_einvoice']) && ($this->store->data('organization')['legal_country'] ?? '') === 'FR';
		if ($french && $code === null && gmdate('Y-m-d') >= self::AFNOR_REASON_REQUIRED_FROM) {
			return Response::error(422, 'declined_reason_code_required', 'declined_reason_code is required to reject a French e-invoice', ['pointer' => '/supplier_invoice/declined_reason_code']);
		}
		// « Must be omitted for any other invoice » : un code sur une facture qui n'est pas une e-facture française
		if (!$french && $code !== null) {
			return Response::error(422, 'declined_reason_code_not_allowed', 'declined_reason_code must be omitted for an invoice that is not a French e-invoice', ['pointer' => '/supplier_invoice/declined_reason_code']);
		}
		$now = self::now();
		$si['status'] = 'rejected';
		$si['declined_note'] = $data['declined_note'];
		$si['updated_at'] = $now;
		$si['payable_amount'] = ['value' => '0.00', 'currency' => $si['total_amount']['currency']];
		$si['available_actions']['pay'] = false;
		if (!empty($si['is_einvoice'])) {
			$si['einvoicing_lifecycle_events'][] = ['status_code' => 210, 'reason' => (string) ($code ?? 'rejected'), 'reason_message' => $data['declined_note'], 'timestamp' => $now];
		}
		$this->store->saveSupplierInvoice($si);
		return Response::json(200, self::publicView($si));
	}

	/**
	 * POST /v2/supplier_invoices/{id}/mark_as_paid
	 *
	 * @param Request $req Requête
	 * @param string  $id  Identifiant
	 * @return Response
	 */
	private function markSupplierInvoiceAsPaid(Request $req, string $id): Response
	{
		$si = $this->supplierInvoice($id);
		if ($si === null) {
			return Response::error(404, 'not_found', 'Supplier invoice not found', ['parameter' => 'id']);
		}
		$body = $req->json();
		if (!is_array($body) || !is_array($body['supplier_invoice'] ?? null)) {
			return Response::error(400, 'bad_request', 'supplier_invoice is missing', ['pointer' => '/supplier_invoice']);
		}
		// Date facultative : absente, nulle ou vide, c'est la date du jour
		$date = $body['supplier_invoice']['payment_date'] ?? null;
		$date = ($date === '') ? null : $date;
		if ($date !== null && (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)))) {
			return Response::error(400, 'invalid', 'payment_date must be a date (YYYY-MM-DD)', ['pointer' => '/supplier_invoice/payment_date']);
		}
		$date = $date ?? gmdate('Y-m-d');
		if (!in_array($si['status'], ['to_review', 'to_approve', 'pending', 'awaiting_payment', 'to_pay', 'paid', 'archived'], true)) {
			return Response::error(400, 'invalid_transition', 'Cannot mark invoice as paid while in ' . $si['status'] . ' status');
		}
		if ($si['status'] === 'paid') {
			if (($si['payment_date'] ?? null) !== $date) {
				return Response::error(422, 'already_paid_with_different_payment_date', 'Invoice is already marked as paid with a different payment date');
			}
			return Response::json(200, self::publicView($si));
		}
		$now = self::now();
		$si['status'] = 'paid';
		$si['payment_date'] = $date;
		$si['updated_at'] = $now;
		$si['payable_amount'] = ['value' => '0.00', 'currency' => $si['total_amount']['currency']];
		$si['available_actions']['pay'] = false;
		if (!empty($si['is_einvoice'])) {
			$si['einvoicing_lifecycle_events'][] = ['status_code' => 212, 'reason' => 'paid', 'reason_message' => 'Facture encaissée', 'timestamp' => $now];
		}
		$this->store->saveSupplierInvoice($si);
		return Response::json(200, self::publicView($si));
	}

	/* ---------- Pilotage ---------- */

	/**
	 * Routes /__mock/ (port direct).
	 *
	 * @param Request $req  Requête
	 * @param string  $path Chemin
	 * @return Response
	 */
	private function admin(Request $req, string $path): Response
	{
		$m = $req->method;
		if ($m === 'GET' && $path === '/__mock/health') {
			$cred = $this->store->data('credentials');
			return Response::json(200, [
				'status' => 'ok',
				'credentials' => ['slug' => $cred['slug'], 'secret_key' => $cred['secret_key'], 'staging_token' => $cred['staging_token']],
				'bank_accounts' => array_map(static fn($a) => ['id' => $a['id'], 'name' => $a['name'], 'iban' => $a['iban'], 'status' => $a['status']], $this->store->data('organization')['bank_accounts']),
				'counts' => [
					'transactions' => count($this->store->data('transactions')),
					'statements' => count($this->store->data('statements')),
					'attachments' => count($this->store->data('attachments')),
					'supplier_invoices' => count($this->store->data('supplier_invoices')),
				],
				'scenarios' => count($this->store->scenarios()),
			]);
		}
		if ($m === 'POST' && $path === '/__mock/reset') {
			$this->store->reset();
			return Response::json(200, ['status' => 'reset']);
		}
		if ($path === '/__mock/scenarios') {
			if ($m === 'GET') {
				return Response::json(200, ['scenarios' => $this->store->scenarios()]);
			}
			if ($m === 'DELETE') {
				$this->store->clearScenarios();
				return Response::json(200, ['scenarios' => []]);
			}
			if ($m === 'POST') {
				$sc = $req->json();
				if (!is_array($sc) || (empty($sc['status']) && empty($sc['delay_ms']))) {
					return Response::error(400, 'bad_request', 'Expected JSON {"method":"GET","path":"/v2/transactions","status":500,"times":1} (path accepts *, optional: mode, delay_ms, body, headers)');
				}
				return Response::json(201, ['scenarios' => $this->store->addScenario($sc)]);
			}
		}
		if ($m === 'GET' && $path === '/__mock/requests') {
			return Response::json(200, ['requests' => $this->store->requests()]);
		}
		return Response::error(404, 'not_found', 'Unknown mock route');
	}

	/* ---------- Utilitaires ---------- */

	/**
	 * Pagination : page et per_page validés comme le décrit la documentation des transactions.
	 *
	 * @param Request $req          Requête
	 * @param int     $default      per_page par défaut
	 * @param bool    $searchLimit  Appliquer la limite page × per_page ≤ 10 000 (transactions)
	 * @return array{0:int, 1:int}|Response
	 */
	private function pagination(Request $req, int $default, bool $searchLimit)
	{
		if (count($req->query['per_page'] ?? []) > 1 || isset($req->query['per_page[]'])) {
			return Response::error(422, 'invalid_per_page', 'per_page must be a number', ['parameter' => 'per_page']);
		}
		$rawPage = $req->param('page', '1');
		if (!preg_match('/^-?\d+$/', (string) $rawPage)) {
			return Response::error(422, 'invalid', 'page must be an integer', ['pointer' => '/pagination/page']);
		}
		$page = (int) $rawPage;
		if ($page < 1) {
			return Response::error(422, 'invalid', 'page must be greater than 0', ['pointer' => '/pagination/page']);
		}
		$rawPerPage = $req->param('per_page');
		if ($rawPerPage === null || $rawPerPage === '') {
			$perPage = $default;
		} else {
			// Un nombre non entier (« 50.0 ») vaut 1 ; les autres sont ramenés entre 1 et 100
			$perPage = preg_match('/^-?\d+$/', $rawPerPage) ? max(1, min(100, (int) $rawPerPage)) : 1;
		}
		if ($searchLimit && $page * $perPage > 10000) {
			return Response::error(422, 'search_limit_reached', 'pagination is invalid. Search limit of 10000 transactions reached. Please use a smaller filter set.', ['pointer' => '/pagination']);
		}
		return [$page, $perPage];
	}

	/**
	 * Objet meta de pagination.
	 *
	 * @return array<string, int|null>
	 */
	private static function meta(int $total, int $page, int $perPage): array
	{
		$pages = (int) ceil($total / $perPage);
		return [
			'current_page' => $page,
			'next_page' => ($page < $pages) ? $page + 1 : null,
			'prev_page' => ($page > 1) ? $page - 1 : null,
			'total_pages' => $pages,
			'total_count' => $total,
			'per_page' => $perPage,
		];
	}

	/**
	 * Retirer les champs internes (préfixe « _ ») d'un objet de la base.
	 *
	 * @param mixed $value Valeur
	 * @return mixed
	 */
	public static function publicView($value)
	{
		if (!is_array($value)) {
			return $value;
		}
		$out = [];
		foreach ($value as $k => $v) {
			if (is_string($k) && $k !== '' && $k[0] === '_') {
				continue;
			}
			$out[$k] = self::publicView($v);
		}
		return $out;
	}

	/**
	 * Date ISO 8601 (ou RFC 3339) en horodatage, null si elle est mal formée.
	 *
	 * @param string $value Date
	 * @return int|null
	 */
	private static function parseDate(string $value): ?int
	{
		if (!preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$/', $value)) {
			return null;
		}
		try {
			return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->getTimestamp();
		} catch (\Exception $e) {
			return null;
		}
	}

	/**
	 * Période de relevé « MM-YYYY » (format de l'API) ou « YYYY-MM[-DD] » en nombre comparable YYYYMM.
	 *
	 * @param string $value Période
	 * @return int|null
	 */
	private static function parsePeriod(string $value): ?int
	{
		if (preg_match('/^(\d{2})-(\d{4})$/', $value, $m) && (int) $m[1] >= 1 && (int) $m[1] <= 12) {
			return (int) $m[2] * 100 + (int) $m[1];
		}
		if (preg_match('/^(\d{4})-(\d{2})(-\d{2})?$/', $value, $m) && (int) $m[2] >= 1 && (int) $m[2] <= 12) {
			return (int) $m[1] * 100 + (int) $m[2];
		}
		return null;
	}

	/** Date courante au format de l'API */
	private static function now(): string
	{
		$t = microtime(true);
		return gmdate('Y-m-d\TH:i:s', (int) $t) . sprintf('.%03dZ', (int) (($t - floor($t)) * 1000));
	}
}
