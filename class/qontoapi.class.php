<?php
/*
 * QontoSync dolibarr module 
 * @file       class/qontoapi.class.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

if (!function_exists('qontosyncLogValue')) dol_include_once('/qontosync/lib/qontosync.lib.php');

/**
 * Client class for interacting with Qonto REST API v2.
 */
class QontoApi
{
	/** @var string */
	const BASE_URL_PROD = "https://thirdparty.qonto.com";
	/** @var string */
	const BASE_URL_SANDBOX = "https://thirdparty-sandbox.staging.qonto.co";

	/** @var string */
	public $error = '';
	/** @var string */
	public $traceId = '';
	/** @var string */
	private $apiKey;
	/** @var string */
	private $slug;
	/** @var bool */
	private $sandbox;
	/** @var string */
	private $sandboxToken;
	/** @var string */
	private $baseUrl;
	/** @var bool True when slug or API key is missing (the only error that blocks every request) */
	private $configMissing = false;

	/**
	 * QontoApi constructor (falls back to Dolibarr module constants when empty/null).
	 *
	 * @param string        $apiKey       API key
	 * @param string        $slug         Organization slug
	 * @param bool|int|null $sandbox      Sandbox mode
	 * @param string        $sandboxToken Sandbox token
	 */
	public function __construct(string $apiKey = '', string $slug = '', $sandbox = null, string $sandboxToken = '')
	{
		// Note: We do not call dolDecrypt() manually here. QONTOSYNC_API_KEY (_KEY) and
		// QONTOSYNC_SANDBOX_TOKEN (_TOKEN) are automatically encrypted at rest by
		// dolibarr_set_const() and automatically decrypted into $conf->global on boot
		// by Conf::setValues(), so getDolGlobalString() already returns plaintext
		// (including for keys previously stored with manual dolEncrypt()).
		$savedApiKey = getDolGlobalString('QONTOSYNC_API_KEY');
		if (!empty($savedApiKey) && preg_match('/^(dolcrypt|dolobfuscation)[^:]*:/', $savedApiKey)) {
			dol_syslog(__METHOD__ . ": Unable to decrypt the API key (key is corrupted or instance_unique_id has been modified)", LOG_ERR);
			$savedApiKey = '';
		}

		$savedSandboxToken = getDolGlobalString('QONTOSYNC_SANDBOX_TOKEN');
		if (!empty($savedSandboxToken) && preg_match('/^(dolcrypt|dolobfuscation)[^:]*:/', $savedSandboxToken)) {
			dol_syslog(__METHOD__ . ": Unable to decrypt the Sandbox token (token is corrupted or instance_unique_id has been modified)", LOG_ERR);
			$savedSandboxToken = '';
		}

		$apiKeyVal = !empty($apiKey) ? $apiKey : $savedApiKey;
		$slugVal = !empty($slug) ? $slug : getDolGlobalString('QONTOSYNC_SLUG');
		$sandboxTokenVal = !empty($sandboxToken) ? $sandboxToken : $savedSandboxToken;

		$this->apiKey = trim($apiKeyVal);
		$this->slug = trim($slugVal);
    	$this->sandbox = ($sandbox !== null) ? (bool) $sandbox : getDolGlobalBool('QONTOSYNC_SANDBOX');
		$this->sandboxToken = trim($sandboxTokenVal);
		$this->baseUrl = $this->sandbox ? self::BASE_URL_SANDBOX : self::BASE_URL_PROD;

		// Check if slug or API key is missing
		if (empty($this->slug) || empty($this->apiKey)) {
			$this->configMissing = true;
			$this->error = "ErrorConfigParameterMissing";
			dol_syslog(__METHOD__ . ": Configuration parameter missing (slug or API key)", LOG_ERR);
		} else {
			dol_syslog(__METHOD__ . ": API initialized. Sandbox mode: " . ($this->sandbox ? 'YES' : 'NO'), LOG_DEBUG);
		}
	}

	/**
	 * Tell whether the credentials needed to call the Qonto API (slug and API key) are set.
	 *
	 * @return bool True if the API can be called
	 */
	public function isConfigured(): bool
	{
		return !$this->configMissing;
	}

	/**
	 * Tell whether the API is used against the sandbox.
	 *
	 * @return bool True in sandbox mode
	 */
	public function isSandbox(): bool
	{
		return $this->sandbox;
	}

	/**
	 * Remove the query string of a URL before logging it: the query can hold the IBAN of the account.
	 *
	 * @param string $url Full URL
	 * @return string     URL without its query string, with a marker when one was removed
	 */
	private static function stripQueryString(string $url): string
	{
		$pos = strpos($url, '?');
		return ($pos === false) ? $url : substr($url, 0, $pos) . '?(query omitted)';
	}

	/**
	 * Build a query string. Lists are sent as "key[]=a&key[]=b" and nested arrays as "key[sub]=a",
	 * the way the Qonto API (Rack/Rails style) parses them. Keys already carrying brackets are kept as is.
	 *
	 * @param array  $params Query parameters
	 * @param string $prefix Key prefix (recursion)
	 * @return string        Query string without leading "?"
	 */
	private function buildQuery(array $params, string $prefix = ''): string
	{
		$parts = [];
		foreach ($params as $key => $value) {
			if ($value === null) {
				continue;
			}
			if ($prefix === '') {
				$name = (string) $key;
			} else {
				$name = is_int($key) ? $prefix . '[]' : $prefix . '[' . $key . ']';
			}
			if (is_array($value)) {
				$sub = $this->buildQuery($value, $name);
				if ($sub !== '') {
					$parts[] = $sub;
				}
			} else {
				if (is_bool($value)) {
					$value = $value ? 'true' : 'false';
				}
				$parts[] = str_replace(['%5B', '%5D'], ['[', ']'], rawurlencode($name)) . '=' . rawurlencode((string) $value);
			}
		}
		return implode('&', $parts);
	}

	/**
	 * Send an authenticated request to the Qonto API via getURLContent().
	 *
	 * Only a missing configuration (slug / API key) blocks the request: the error of a previous failed
	 * call is reset, so the next call runs.
	 *
	 * @param string            $method       HTTP method (GET, POST, PUT, PATCH, DELETE)
	 * @param string            $endpoint     API endpoint path (e.g. "/v2/organization"), may already hold a query string
	 * @param array             $query        Query parameters (see buildQuery())
	 * @param array|string|null $body         Request body: array (sent as JSON), raw string or null
	 * @param string[]          $extraHeaders Additional "Name: value" header lines; an Accept line replaces the default one (JSON)
	 * @return array{status_code:int,content:string,data:?array,trace_id:string,error:string} Result, status_code 0 on transport error, error empty on success (HTTP 2xx)
	 */
	public function request(string $method, string $endpoint, array $query = [], $body = null, array $extraHeaders = []): array
	{
		if (!function_exists('getURLContent')) require_once DOL_DOCUMENT_ROOT.'/core/lib/geturl.lib.php';

		$this->traceId = ''; // Init trace ID
		$result = ['status_code' => 0, 'content' => '', 'data' => null, 'trace_id' => '', 'error' => ''];

		// 1. Guard clause: without slug / API key nothing can be sent. Any other previous error is forgotten.
		if ($this->configMissing) {
			$this->error = "ErrorConfigParameterMissing";
			dol_syslog(__METHOD__ . ": Request aborted: " . $this->error, LOG_WARNING);
			$result['error'] = $this->error;
			return $result;
		}
		$this->error = '';

		$method = dol_strtoupper($method);
		$curlMethods = [
			'GET'    => 'GET',
			'POST'   => 'POSTALREADYFORMATED',
			'PUT'    => 'PUTALREADYFORMATED',
			'PATCH'  => 'PATCHALREADYFORMATED',
			'DELETE' => 'DELETE',
		];
		if (!isset($curlMethods[$method])) {
			$this->error = 'ErrorBadParameters';
			$result['error'] = $this->error;
			dol_syslog(__METHOD__ . ": Unsupported HTTP method " . $method, LOG_ERR);
			return $result;
		}

		// 2. Build the full URL
		$url = $this->baseUrl . $endpoint;
		$queryString = $this->buildQuery($query);
		if ($queryString !== '') {
			$url .= (strpos($url, '?') === false ? '?' : '&') . $queryString;
		}
		// The query string is never logged: it can hold the IBAN of the account
		$urlForLog = qontosyncLogValue(self::stripQueryString($url), 200);
		dol_syslog(__METHOD__ . ": Sending " . $method . " request to " . $urlForLog, LOG_DEBUG);

		// 3. Build the HTTP headers dynamically using credentials and staging token if Sandbox is active
		$headers = [
			"Authorization: " . $this->slug . ":" . $this->apiKey,
			"User-Agent: Dolibarr QontoSync"
		];
		if (empty(preg_grep('/^accept\s*:/i', $extraHeaders))) {
			$headers[] = "Accept: application/json";
		}
		if ($this->sandbox && !empty($this->sandboxToken)) {
			$headers[] = "X-Qonto-Staging-Token: " . $this->sandboxToken;
		}

		$payload = '';
		if ($body !== null && $body !== '') {
			if (is_array($body)) {
				$payload = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
				$headers[] = "Content-Type: application/json";
			} else {
				$payload = (string) $body;
			}
		}
		foreach ($extraHeaders as $extraHeader) {
			$headers[] = $extraHeader;
		}

		// 4. Capture the response headers (Trace-ID) through a header callback
		$responseHeaders = [];
		$curlOptions = [
			CURLOPT_HEADERFUNCTION => function ($ch, $headerLine) use (&$responseHeaders) {
				$len = strlen($headerLine);
				$parts = explode(':', $headerLine, 2);
				if (count($parts) === 2) {
					$responseHeaders[dol_strtolower(trim($parts[0]))] = trim($parts[1]);
				}
				return $len;
			},
			// The request headers carry "Authorization: <slug>:<secret key>". getURLContent() turns on
			// CURLINFO_HEADER_OUT, then writes the request headers in the Dolibarr log (LOG_INFO, while the
			// default SYSLOG_LEVEL is LOG_DEBUG), and CURLOPT_VERBOSE, which prints them on the PHP stderr.
			// $otherCurlOptions are applied after the core settings, so these two values win.
			CURLINFO_HEADER_OUT => false,
			CURLOPT_VERBOSE => false,
		];

		// 5. Execute the HTTP request through the Dolibarr core function
		//    No redirection, HTTPS only, external URL only, TLS peer check requested (the global
		//    MAIN_CURL_DISABLE_VERIFYPEER of the core can still turn it off), timeouts 10s/30s
		$response = getURLContent($url, $curlMethods[$method], $payload, 0, $headers, ['https'], 0, 1, 10, 30, $curlOptions);

		// 6. Transport-level errors (DNS, timeout, SSRF/URL refused by the core...).
		//    getURLContent() sets curl_error_no != 0 in those cases.
		if (!empty($response['curl_error_no'])) {
			$this->error = !empty($response['curl_error_msg']) ? $response['curl_error_msg'] : 'cURL error ' . $response['curl_error_no'];
			dol_syslog(__METHOD__ . ": cURL error: " . qontosyncLogValue($this->error, 200), LOG_ERR);
			$result['error'] = $this->error;
			return $result;
		}

		$httpcode = (int) $response['http_code'];
		$content = (string) $response['content'];
		$decoded = ($content !== '') ? json_decode($content, true) : null;

		$result['status_code'] = $httpcode;
		$result['content'] = $content;
		$result['data'] = is_array($decoded) ? $decoded : null;

		// 7. Trace-ID: from the HTTP header, else from the JSON body of the error
		if (!empty($responseHeaders['x-tyk-trace-id'])) {
			$this->traceId = $responseHeaders['x-tyk-trace-id'];
		} elseif (is_array($decoded) && isset($decoded['trace_id']) && is_string($decoded['trace_id'])) {
			$this->traceId = $decoded['trace_id'];
		}
		$result['trace_id'] = $this->traceId;

		// 8. Success: any 2xx (200 / 201 / 204)
		if ($httpcode >= 200 && $httpcode < 300) {
			dol_syslog(__METHOD__ . ": Request successful (" . $httpcode . "). Trace-ID: " . qontosyncLogValue($this->traceId, 200), LOG_DEBUG);
			return $result;
		}

		// Format the HTTP code as a clean translation key pattern
		$this->error = "ErrorHTTPCode" . $httpcode;

		// If a Trace-ID has been intercepted, add it to the error message for the interface
		if (!empty($this->traceId)) {
			$this->error .= " (Trace-ID: " . $this->traceId . ")";
		}
		$result['error'] = $this->error;

		// Log in Dolibarr (SYSLOG)
		dol_syslog(__METHOD__ . ": API Error HTTP " . $httpcode . " on URL " . $urlForLog, LOG_ERR);
		dol_syslog(__METHOD__ . ": Trace-ID: " . qontosyncLogValue($this->traceId, 200), LOG_ERR);
		dol_syslog(__METHOD__ . ": API error response (truncated): " . qontosyncLogValue($content, 200), LOG_ERR);

		return $result;
	}

	/**
	 * Send an authenticated GET request to the Qonto API.
	 *
	 * @param string        $endpoint API endpoint path (e.g. "/v2/organization")
	 * @return string|false           Raw JSON response string, or false on error
	 */
	private function sendRequest(string $endpoint)
	{
		$result = $this->request('GET', $endpoint);

		if ($result['error'] !== '') {
			return false;
		}

		return $result['content'];
	}

	/**
	 * Get transactions from Qonto API (auto-paginated).
	 *
	 * @param array        $parameters Query parameters (iban, settled_at_from, settled_at_to, status, sort_by, etc.)
	 * @return array|false             Array of transactions, or false on error
	 */
	public function getTransactions(array $parameters = [])
	{
		// Clean the IBAN by removing spaces if provided
		if (!empty($parameters['iban'])) {
			$parameters['iban'] = str_replace(' ', '', $parameters['iban']);
		}

		if (!isset($parameters['per_page'])) {
			$parameters['per_page'] = 100;
		}

		$base_endpoint = "/v2/transactions";
		$base_endpoint .= "?" . http_build_query($parameters);

		$all_transactions = [];
		$current_page = 1;

		do {
			$endpoint = $base_endpoint . "&page=" . $current_page;
			$response = $this->sendRequest($endpoint);
			
			if ($response === false) {
				return false;
			}

			$data = json_decode($response, true);
			
			if (isset($data['transactions']) && is_array($data['transactions'])) {
				$all_transactions = array_merge($all_transactions, $data['transactions']);
			}

			// Check if there is a next page according to Qonto API meta object
			if (isset($data['meta']) && !empty($data['meta']['next_page'])) {
				$current_page = (int) $data['meta']['next_page'];
			} else {
				$current_page = null;
			}
			
		} while ($current_page !== null);

		dol_syslog(__METHOD__ . ": fetched " . count($all_transactions) . " transactions.", LOG_DEBUG);

		return $all_transactions;
	}
	
	/**
	 * Get a single transaction from Qonto API by its ID.
	 *
	 * @param string       $transaction_id ID of the transaction
	 * @return array|false                 Transaction data array, or false on error
	 */
	public function getTransaction(string $transaction_id)
	{
		$endpoint = "/v2/transactions/" . urlencode(trim($transaction_id));
		
		$response = $this->sendRequest($endpoint);
		
		if ($response === false) {
			return false;
		}

		$data = json_decode($response, true);
		
		if (isset($data['transaction'])) {
			dol_syslog(__METHOD__ . ": retrieve transaction " . qontosyncLogValue($transaction_id, 36) . " from Qonto.", LOG_DEBUG);
			return $data['transaction'];
		}

		return false;
	}

	/**
	 * Test the connection to the Qonto API via /v2/organization.
	 *
	 * @return bool True if connection succeeded, false otherwise
	 */
	public function testConnection(): bool
	{
		$response = $this->sendRequest("/v2/organization");
		dol_syslog(__METHOD__ . ": Testing the Qonto connection.", LOG_DEBUG);
		return $response !== false;
	}

	/**
	 * Get the authenticated organization via /v2/organization, with its bank accounts, external accounts connected
	 * to Qonto included (include_external_accounts=true).
	 *
	 * @return array|false Organization (legal_name, legal_address, legal_country, bank_accounts...), or false on error
	 */
	public function getOrganization()
	{
		$response = $this->sendRequest("/v2/organization?include_external_accounts=true");

		if ($response === false) {
			return false;
		}

		$data = json_decode($response, true);

		if (!isset($data['organization']['bank_accounts']) || !is_array($data['organization']['bank_accounts'])) {
			dol_syslog(__METHOD__ . ": No bank_accounts list in the /v2/organization response", LOG_ERR);
			return false;
		}

		dol_syslog(__METHOD__ . ": fetched the organization and " . count($data['organization']['bank_accounts']) . " bank accounts.", LOG_DEBUG);

		return $data['organization'];
	}

	/**
	 * Get the bank accounts of the authenticated organization (see getOrganization()).
	 *
	 * @return array|false Array of bank accounts (organization.bank_accounts), or false on error
	 */
	public function getBankAccounts()
	{
		$organization = $this->getOrganization();

		return ($organization === false) ? false : $organization['bank_accounts'];
	}

	/**
	 * Get statements list from Qonto API filtered by IBAN and year (auto-paginated).
	 *
	 * @param string       $iban IBAN of the bank account
	 * @param int          $year Year
	 * @return array|false       Array of statements, or false on error
	 */
	public function getStatements(string $iban, int $year)
	{
		$all_statements = [];
		$current_page = 1;

		// Clean the IBAN by removing spaces
		$clean_iban = str_replace(' ', '', $iban);

		$period_from	= "01-" . (int) $year;
		$period_to		= "12-" . (int) $year;

		$base_endpoint = "/v2/statements?per_page=100&ibans[]=" . urlencode($clean_iban) . "&period_from=" . $period_from . "&period_to=" . $period_to;

		do {
			$endpoint = $base_endpoint . "&page=" . $current_page;
			$response = $this->sendRequest($endpoint);
			
			if ($response === false) {
				return false;
			}

			$data = json_decode($response, true);
			
			if (isset($data['statements']) && is_array($data['statements'])) {
				$all_statements = array_merge($all_statements, $data['statements']);
			}

			// Check if there is a next page according to Qonto API meta object
			if (isset($data['meta']) && !empty($data['meta']['next_page'])) {
				$current_page = (int) $data['meta']['next_page'];
			} else {
				$current_page = null;
			}
			
		} while ($current_page !== null);

		dol_syslog(__METHOD__ . ": fetched " . count($all_statements) . " statements for year " . $year, LOG_DEBUG);

		return $all_statements;
	}

	/**
	 * Download the IBAN certificate (PDF) of a bank account of the organization, in the language of the organization
	 * (GET /v2/bank_accounts/{id}/iban_certificate, no locale sent). Qonto delivers it only for an active account, not
	 * external, of an organization that has passed its compliance checks.
	 *
	 * @param string $bank_account_id ID of the Qonto bank account
	 * @return string|false           Content of the PDF, or false on error: $this->error is then
	 *                                'QontoIbanCertificateUnavailable' when Qonto cannot generate it (iban_generation_failed),
	 *                                'QontoIbanCertificateNotPdf' when the answer is not a PDF, else the error of request()
	 */
	public function getIbanCertificate(string $bank_account_id)
	{
		$bank_account_id = trim($bank_account_id);
		if ($bank_account_id === '') {
			$this->error = 'ErrorBadParameters';
			dol_syslog(__METHOD__ . ": Empty Qonto bank account ID", LOG_ERR);
			return false;
		}

		$result = $this->request('GET', '/v2/bank_accounts/' . urlencode($bank_account_id) . '/iban_certificate', [], null, ['Accept: application/pdf']);
		if ($result['error'] !== '') {
			$codes = array_column(is_array($result['data']['errors'] ?? null) ? $result['data']['errors'] : [], 'code');
			if ($result['status_code'] === 400 && in_array('iban_generation_failed', $codes, true)) {
				$this->error = 'QontoIbanCertificateUnavailable';
			}
			return false;
		}
		if (strncmp($result['content'], '%PDF-', 5) !== 0) {
			$this->error = 'QontoIbanCertificateNotPdf';
			dol_syslog(__METHOD__ . ": The IBAN certificate received is not a PDF", LOG_ERR);
			return false;
		}

		dol_syslog(__METHOD__ . ": IBAN certificate received (" . strlen($result['content']) . " bytes)", LOG_DEBUG);
		return $result['content'];
	}
}