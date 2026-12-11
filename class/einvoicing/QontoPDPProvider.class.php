<?php
/*
 * QontoSync dolibarr module
 * @file       class/einvoicing/QontoPDPProvider.class.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

if (!defined('DOL_DOCUMENT_ROOT')) {
	http_response_code(403);
	exit('Access Forbidden');
}

if (!class_exists('AbstractPDPProvider')) dol_include_once('/einvoicing/class/providers/AbstractPDPProvider.class.php', 'AbstractPDPProvider');
if (!class_exists('ProtocolManager')) dol_include_once('/einvoicing/class/protocols/ProtocolManager.class.php', 'ProtocolManager');
if (!class_exists('EInvoicing')) dol_include_once('/einvoicing/class/einvoicing.class.php', 'EInvoicing');
if (!function_exists('einvoicingReceptionDisabled')) dol_include_once('/einvoicing/lib/einvoicing.lib.php');
// Needed by AbstractPDPProvider::logCall(), which records the API calls.
if (!class_exists('Call')) dol_include_once('/einvoicing/class/call.class.php', 'Call');
if (!class_exists('QontoApi')) dol_include_once('/qontosync/class/qontoapi.class.php', 'QontoApi');
if (!function_exists('qontosyncLogValue')) dol_include_once('/qontosync/lib/qontosync.lib.php');
if (!class_exists('QontoGed')) dol_include_once('/qontosync/class/qontoged.class.php', 'QontoGed');

/**
 * Qonto as a PDP / Access Point provider of the community module EInvoicing.
 *
 * Reception only: the supplier e-invoices received by the Qonto accredited platform are imported, and the
 * supplier lifecycle statuses Qonto supports (rejection, payment) are sent back. Customer invoices are not
 * sent through Qonto by this provider.
 *
 * There is no OAuth here: the authentication is the Qonto API key managed by QontoSync (QontoApi), which
 * stays the single owner of the credentials and of every HTTP call to Qonto.
 */
class QontoPDPProvider extends AbstractPDPProvider
{
	/**
	 * @var string		Name
	 */
	public $name = 'Qonto';

	/**
	 * @var string		Help to get credentials and set up the provider configuration.
	 */
	public $helpToGetCredentials = '';

	/**
	 * Highest number of list pages (100 invoices each) a single synchronization walks through.
	 * A backstop reported to the operator, not a business rule.
	 *
	 * @const int
	 */
	const MAX_SYNC_BATCHES = 50;

	/**
	 * Reason codes Qonto accepts to reject a French e-invoice (AFNOR codes).
	 *
	 * @const string[]
	 */
	const QONTO_REJECT_REASON_CODES = array(
		'TX_TVA_ERR', 'MONTANTTOTAL_ERR', 'CALCUL_ERR', 'NON_CONFORME', 'DOUBLON', 'DEST_ERR', 'TRANSAC_INC',
		'EMMET_INC', 'CONTRAT_TERM', 'DOUBLE_FACT', 'CMD_ERR', 'ADR_ERR', 'REF_CT_ABSENT'
	);

	/**
	 * Supplier invoice statuses Qonto can reject (to_pay is the deprecated name of to_review).
	 *
	 * @const string[]
	 */
	const QONTO_REJECTABLE_STATUSES = array('to_review', 'to_pay', 'to_approve', 'awaiting_payment');

	/** @var QontoApi|null Client of the Qonto API (credentials of QontoSync) */
	private $qontoApi = null;

	/** @var QontoGed|null Downloader of the pre-signed attachment URLs */
	private $qontoGed = null;


	/**
	 * Constructor
	 *
	 * No token to load (the Qonto API key is the credential), and no protocol loaded here.
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $langs;

		parent::__construct($db);

		$langs->loadLangs(array('qontosync@qontosync', 'qontoeinvoicing@qontosync'));

		$this->config = array(
			'provider_url'  => 'https://qonto.com',
			'prod_auth_url' => '',
			'test_auth_url' => '',
			'prod_api_url'  => QontoApi::BASE_URL_PROD,
			'test_api_url'  => QontoApi::BASE_URL_SANDBOX,
			'dol_prefix'    => 'EINVOICING_QONTO',
			'has_validator' => 0,
			'live'          => getDolGlobalInt('EINVOICING_LIVE', 0),
		);

		$this->tokenData = array();
	}

	/**
	 * Get the Qonto API client (created on first use).
	 *
	 * @return QontoApi
	 */
	private function getApi()
	{
		if ($this->qontoApi === null) {
			$this->qontoApi = new QontoApi();
		}

		return $this->qontoApi;
	}

	/**
	 * Get the downloader of Qonto attachments (created on first use).
	 *
	 * @return QontoGed
	 */
	private function getGed()
	{
		if ($this->qontoGed === null) {
			$this->qontoGed = new QontoGed($this->db);
		}

		return $this->qontoGed;
	}


	/**
	 * Get the document of a Qonto supplier invoice, as the base class does for an access point flow.
	 *
	 * Qonto has no "flows/{id}?docType=" endpoint: the flow id is the UUID of the Qonto supplier invoice, so the
	 * invoice is read from v2/supplier_invoices/{id}, then its attachments (attachment_id, display_attachment_id)
	 * are downloaded. Original and Converted give the most structured document (CII > Factur-X > UBL > plain PDF),
	 * ReadableView gives the readable PDF (plain PDF > Factur-X), Metadata gives the supplier invoice array.
	 * When Converted only finds a UBL, it is converted to a CII (EN16931), the syntax the EInvoicing pages read
	 * (the raw UBL is returned if the conversion fails). Original always gives the raw document.
	 *
	 * @param	string	$flowId		UUID of the Qonto supplier invoice
	 * @param	string	$docType	Metadata, Original, Converted or ReadableView (any other value means Converted)
	 * @param	string	$callType	Type of call used when calling the API
	 * @return	array{status_code:int,response:null|string|array<string,mixed>,errorCode?:string,errorMessage?:string,id?:int,call_id?:string}
	 */
	public function fetchFlowData($flowId, $docType, $callType = '')
	{
		global $langs;

		$langs->loadLangs(array('qontosync@qontosync', 'qontoeinvoicing@qontosync'));

		if (!in_array($docType, array('Metadata', 'Original', 'Converted', 'ReadableView'))) {
			$docType = 'Converted';
		}

		$flowId = trim((string) $flowId);

		if (!$this->getApi()->isConfigured()) {
			return array('status_code' => 400, 'response' => null, 'errorMessage' => $langs->trans('QontoPDPConfigMissing'));
		}

		$callResult = $this->callApi('v2/supplier_invoices/' . rawurlencode($flowId), 'GET', false, array(), $callType ?: 'get_flow_for_supplier_invoice');
		if (
			(int) ($callResult['status_code'] ?? 0) !== 200
			|| !is_array($callResult['response'] ?? null)
			|| !is_array($callResult['response']['supplier_invoice'] ?? null)
		) {
			if (empty($callResult['errorMessage'])) {
				$callResult['errorMessage'] = $langs->trans('QontoPDPNoFlowDocument', $flowId);
			}
			if (!isset($callResult['status_code']) || (int) $callResult['status_code'] === 200) {
				$callResult['status_code'] = 404;
			}
			return $callResult;
		}

		$supplierInvoice = $callResult['response']['supplier_invoice'];
		$callId = $callResult['call_id'] ?? null;

		if ($docType === 'Metadata') {
			return array('status_code' => 200, 'response' => $supplierInvoice, 'call_id' => $callId);
		}

		// Attachments to download, distinct and non-empty
		$attachmentIds = array();
		foreach (array('attachment_id', 'display_attachment_id') as $key) {
			$id = trim((string) ($supplierInvoice[$key] ?? ''));
			if ($id !== '' && !in_array($id, $attachmentIds, true)) {
				$attachmentIds[] = $id;
			}
		}

		// Kinds by order of preference (the first one allows to stop downloading)
		$preferred = ($docType === 'ReadableView') ? array('pdf', 'facturx') : array('cii', 'facturx', 'ubl', 'pdf');

		$best = null;
		$bestRank = PHP_INT_MAX;
		$bestKind = '';
		$gedError = '';
		foreach ($attachmentIds as $attachmentId) {
			$download = $this->downloadQontoAttachment($attachmentId);
			$content = $download['content'];
			if ($content === null) {
				$gedError = $download['error'];
				continue;
			}
			if (strncmp($content, "\xEF\xBB\xBF", 3) === 0) {
				$content = substr($content, 3);
			}

			$kind = self::classifyQontoDocument($content);
			$rank = array_search($kind, $preferred, true);
			if ($rank === false || $rank >= $bestRank) {
				continue;
			}
			$best = $content;
			$bestKind = $kind;
			$bestRank = $rank;
			if ($rank === 0) {
				break;		// The preferred kind is found: no need to download the other attachment
			}
		}

		if ($best === null) {
			$message = $langs->trans('QontoPDPNoFlowDocument', $flowId);
			if ($gedError !== '') {
				$message .= ' (' . $gedError . ')';
			}
			return array('status_code' => 404, 'response' => null, 'errorMessage' => $message, 'call_id' => $callId);
		}

		// EInvoicing cannot read UBL: give it a CII. On failure, keep the UBL as is.
		if ($docType === 'Converted' && $bestKind === 'ubl') {
			if (!class_exists('QontoUBLToCIIConverter')) dol_include_once('/qontosync/class/einvoicing/QontoUBLToCIIConverter.class.php', 'QontoUBLToCIIConverter');
			$converter = new QontoUBLToCIIConverter($this->db);
			$cii = $converter->convert($best);
			if ($cii !== null) {
				$best = $cii;
			} else {
				dol_syslog(__METHOD__ . ' UBL to CII conversion failed for ' . qontosyncLogValue($flowId, 36) . ': ' . qontosyncLogValue((string) $converter->error, 200), LOG_WARNING);
			}
		}

		return array('status_code' => 200, 'response' => $best, 'call_id' => $callId);
	}

	/**
	 * Classify the content of a Qonto attachment.
	 *
	 * @param	string	$content	Raw content, without BOM
	 * @return	string				'cii', 'facturx' (PDF embedding an e-invoice XML), 'ubl', 'pdf' (other PDF) or '' (unknown)
	 */
	private static function classifyQontoDocument(string $content): string
	{
		if (strncmp(ltrim($content), '%PDF-', 5) === 0) {
			foreach (array('factur-x.xml', 'zugferd-invoice.xml', 'xrechnung.xml', 'urn:factur-x') as $marker) {
				if (stripos($content, $marker) !== false) {
					return 'facturx';
				}
			}
			return 'pdf';
		}
		if (strpos($content, 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice') !== false) {
			return 'cii';
		}
		if (strpos($content, 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2') !== false || strpos($content, 'urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2') !== false) {
			return 'ubl';
		}
		return '';
	}

	/**
	 * Set the setup factory specific to the provider.
	 *
	 * No credential field: the Qonto credentials are managed in the setup of QontoSync.
	 *
	 * @param FormSetup $formSetup 			The form setup object to initialize
	 * @param string 	$prefix 			The prefix for configuration keys ('EINVOICING_QONTO_' here)
	 * @param string 	$prefixenv 			'prod' or 'test', depending on EINVOICING_LIVE
	 * @param array 	$providersConfig 	The array containing providers configuration
	 * @param array 	$TFieldProtocols 	The array of available protocols to set in the select field
	 * @param array 	$TFieldProfiles 	The array of available profiles to set in the select field
	 * @return void
	 */
	public function initFormSetup(&$formSetup, $prefix, $prefixenv, $providersConfig, $TFieldProtocols, $TFieldProfiles)
	{
		global $langs;

		$langs->loadLangs(array('qontosync@qontosync', 'qontoeinvoicing@qontosync', 'einvoicing@einvoicing'));

		$setupUrl = dol_buildpath('/qontosync/admin/setup.php', 1);

		// Shown by admin/setup.php above the form of the provider
		$this->helpToGetCredentials = '<div class="formborderx info">';
		$this->helpToGetCredentials .= img_picto('', 'url', 'class="pictofixedwidth"').'<a href="https://app.qonto.com" target="_new" rel="noopener noreferrer">https://app.qonto.com</a>';
		$this->helpToGetCredentials .= '</div><br>';

		$html = '<div>'.img_picto('', 'setup', 'class="pictofixedwidth"').$langs->trans('QontoPDPCredentialsInfo', '<a href="'.dol_escape_htmltag($setupUrl).'">'.dol_escape_htmltag($langs->transnoentitiesnoconv('QontoSyncSetup')).'</a>').'</div>';
		$html .= '<div class="margintoponly opacitymedium">'.$langs->trans('QontoPDPReceptionOnlyInfo').'</div>';
		if (getDolGlobalInt('QONTOSYNC_SANDBOX')) {
			$html .= '<div class="margintoponly warning">'.img_picto('', 'warning', 'class="pictofixedwidth"').$langs->trans('QontoPDPSandboxWarning').'</div>';
		}
		$html .= '<div class="margintoponly opacitymedium">'.$langs->trans('QontoPDPLiveNoEffect').'</div>';

		$item = $formSetup->newItem($prefix.'INFO');
		$item->nameText = 'Qonto';
		$item->cssClass = 'minwidth500';
		$item->fieldOverride = $html;
		$item->setValueFromPostCallBack(function () {
			return 0;	// Display only, nothing to save
		});

		// Actions read by admin/setup.php (call<prefix>HEALTHCHECK, call<prefix>REMOTEINFO)
		$item = $formSetup->newItem($prefix.'ACTIONS');
		$item->nameText = "&nbsp;";
		$item->cssClass = 'minwidth500';
		$item->fieldOverride = '<a class="reposition" href="'.$_SERVER["PHP_SELF"].'?action=call'.$prefix.'HEALTHCHECK&token='.newToken().'"><i class="fa fa-heartbeat pictofixedwidth centerimp"></i>'.$langs->trans('testConnection').' (Healthcheck)</a>';
		$item->fieldOverride .= ' - <a class="reposition" href="'.$_SERVER["PHP_SELF"].'?action=call'.$prefix.'REMOTEINFO&token='.newToken().'"><i class="fa fa-info-circle pictofixedwidth centerimp"></i>'.$langs->trans('showRemoteInfo').'</a><br>';
		$item->setValueFromPostCallBack(function () {
			return 0;	// Display only, nothing to save
		});
	}


	/**
	 * Validate configuration parameters before API calls.
	 *
	 * Qonto has no token: the configuration is valid as soon as the slug and the API key of QontoSync are set.
	 * Same answer whatever the mode.
	 *
	 * @param 	int		$mode 	Not used (0 or 1)
	 * @return 	bool 			True if configuration is valid.
	 */
	public function validateConfiguration($mode = 1)
	{
		global $langs;

		if (!$this->getApi()->isConfigured()) {
			$this->errors[] = $langs->trans('QontoPDPConfigMissing');
			return false;
		}

		return true;
	}

	/**
	 * Report Qonto as connected to the home page of the EInvoicing module.
	 *
	 * That page only considers a provider connected when its token data holds a token, and Qonto has none.
	 * Once the API key of QontoSync is set, a fixed marker stands for the token. It is not a credential:
	 * it is never sent to Qonto and never shows the API key.
	 *
	 * @return array<string,mixed>	Token data
	 */
	public function getTokenData()
	{
		$tokenData = parent::getTokenData();

		if ($this->getApi()->isConfigured()) {
			$tokenData['token'] = 'qonto-api-key';
		}

		return $tokenData;
	}

	/**
	 * A Qonto API key never expires, so there is never a token to refresh.
	 *
	 * @return boolean	Always false
	 */
	public function isTokenExpired()
	{
		return false;
	}

	/**
	 * There is no access token with Qonto: the API key of QontoSync is used.
	 *
	 * @return string|null 		Always null
	 */
	public function getAccessToken()
	{
		global $langs;

		$this->error = $langs->trans('QontoPDPNoTokenNeeded');
		$this->errors[] = $this->error;

		return null;
	}

	/**
	 * There is no access token with Qonto: the API key of QontoSync is used.
	 *
	 * @return string|null 		Always null
	 */
	public function refreshAccessToken()
	{
		return $this->getAccessToken();
	}


	/**
	 * Perform a health check call for the provider endpoint.
	 *
	 * @return array{status_code:int,message:string}	Result of the check
	 */
	public function checkHealth()
	{
		global $langs;

		$api = $this->getApi();

		if (!$api->isConfigured()) {
			return $this->healthFailure(400, $langs->trans('QontoPDPConfigMissing'));
		}

		$error = '';
		if ($this->readQontoObject('v2/organization', 'organization', 'healthcheck', $error) === null) {
			return $this->healthFailure(502, $langs->trans('QontoPDPHealthFailed').' ('.dol_escape_htmltag($error).')');
		}

		if ($api->isSandbox()) {
			// The e-invoicing endpoints do not exist in the Qonto sandbox: the connection works, the reception does not.
			return $this->healthFailure(412, $langs->trans('QontoPDPHealthSandbox'));
		}

		$settings = $this->readQontoObject('v2/einvoicing/settings', '', 'healthcheck_einvoicing_settings', $error);
		if ($settings === null) {
			return $this->healthFailure(502, $langs->trans('QontoPDPHealthSettingsFailed').' ('.dol_escape_htmltag($error).')');
		}

		list($receiving, $sending) = $this->extractEInvoicingStatuses($settings);

		$message = $langs->trans('APApiReachable', $this->name).' - receiving_status: '.dol_escape_htmltag($receiving).' / sending_status: '.dol_escape_htmltag($sending);
		if (dol_strtolower($receiving) !== 'enabled') {
			$message .= ' - '.$langs->trans('QontoPDPReceivingNotEnabled');
		}

		return array('status_code' => 200, 'message' => $message);
	}

	/**
	 * Build a failed health check result. The setup page only prints a generic message for a failure,
	 * so the cause is also pushed to the event messages.
	 *
	 * @param int    $statusCode Status code to report
	 * @param string $message    Cause
	 * @return array{status_code:int,message:string}
	 */
	private function healthFailure($statusCode, $message)
	{
		$this->errors[] = $message;
		setEventMessages($message, null, 'errors');

		return array('status_code' => $statusCode, 'message' => $message);
	}

	/**
	 * Read the receiving and sending statuses from the answer of the e-invoicing settings endpoint.
	 *
	 * @param array $settings Decoded answer
	 * @return string[]       array(receiving_status, sending_status)
	 */
	private function extractEInvoicingStatuses(array $settings)
	{
		$source = isset($settings['einvoicing_settings']) && is_array($settings['einvoicing_settings']) ? $settings['einvoicing_settings'] : $settings;

		return array((string) ($source['receiving_status'] ?? ''), (string) ($source['sending_status'] ?? ''));
	}

	/**
	 * Retrieve and format remote account/company information from Qonto, for display to the user.
	 *
	 * @return array{status_code:int,message:string}
	 */
	public function getRemoteInfo()
	{
		global $langs;

		$api = $this->getApi();

		if (!$api->isConfigured()) {
			return array('status_code' => 400, 'message' => $langs->trans('QontoPDPConfigMissing'));
		}

		$error = '';
		$organization = $this->readQontoObject('v2/organization', 'organization', 'get_remote_info', $error);
		if ($organization === null) {
			return array('status_code' => 502, 'message' => $langs->trans('QontoPDPHealthFailed').' ('.dol_escape_htmltag($error).')');
		}

		$lines = array();
		$name = (string) ($organization['legal_name'] ?? ($organization['name'] ?? ''));
		$lines[] = $langs->trans('QontoPDPOrganization').': <b>'.dol_escape_htmltag($name !== '' ? $name : (string) ($organization['slug'] ?? '')).'</b>'
			.(!empty($organization['slug']) ? ' ('.dol_escape_htmltag((string) $organization['slug']).')' : '')
			.(!empty($organization['legal_country']) ? ' - '.dol_escape_htmltag((string) $organization['legal_country']) : '');

		$lines[] = $langs->trans('QontoPDPEnvironment').': '.dol_escape_htmltag($api->isSandbox() ? 'Sandbox' : 'Production');

		if ($api->isSandbox()) {
			$lines[] = $langs->trans('QontoPDPHealthSandbox');
		} else {
			$settings = $this->readQontoObject('v2/einvoicing/settings', '', 'get_remote_info_einvoicing_settings', $error);
			if ($settings !== null) {
				list($receiving, $sending) = $this->extractEInvoicingStatuses($settings);
				$lines[] = $langs->trans('QontoPDPReceivingStatus').': <b>'.dol_escape_htmltag($receiving !== '' ? $receiving : '-').'</b>';
				$lines[] = $langs->trans('QontoPDPSendingStatus').': <b>'.dol_escape_htmltag($sending !== '' ? $sending : '-').'</b>';
			} else {
				$lines[] = $langs->trans('QontoPDPHealthSettingsFailed').' ('.dol_escape_htmltag($error).')';
			}
		}

		return array('status_code' => 200, 'message' => implode('<br>', $lines));
	}

	/**
	 * GET a Qonto resource through callApi() (so the call is logged) and return its decoded answer.
	 *
	 * @param  string $resource Resource relative URL (e.g. 'v2/organization')
	 * @param  string $key      Key of the answer to return (e.g. 'organization'), '' for the whole answer
	 * @param  string $callType Functional type of the call, for the call log
	 * @param  string $error    Set to the cause on failure
	 * @return array|null       Decoded data, null on failure
	 */
	private function readQontoObject($resource, $key, $callType, &$error)
	{
		$error = '';
		$result = $this->callApi($resource, 'GET', false, array(), $callType);
		$data = $result['response'] ?? null;
		if ((int) $result['status_code'] === 200 && is_array($data)) {
			if ($key === '') {
				return $data;
			}
			if (isset($data[$key]) && is_array($data[$key])) {
				return $data[$key];
			}
		}

		$error = !empty($result['errorMessage']) ? (string) $result['errorMessage'] : 'HTTP '.(int) $result['status_code'];

		return null;
	}

	/**
	 * Download a Qonto attachment. Its metadata (holding a pre-signed URL) is read through callApi(), so the call
	 * shows up in the call log, then the file is downloaded from the pre-signed URL.
	 *
	 * @param  string $attachmentId UUID of the attachment
	 * @return array{content:?string,error:string} Content (null on failure, never empty) and cause of the failure
	 */
	private function downloadQontoAttachment($attachmentId)
	{
		global $langs;

		$langs->loadLangs(array('qontosync@qontosync', 'qontoeinvoicing@qontosync'));

		$attachmentId = trim((string) $attachmentId);
		if ($attachmentId === '') {
			return array('content' => null, 'error' => $langs->trans('QontoPDPAttachmentNoId'));
		}

		$error = '';
		$attachment = $this->readQontoObject('v2/attachments/'.rawurlencode($attachmentId), 'attachment', 'get_attachment', $error);
		$url = is_array($attachment) ? str_replace(array('\\u0026', '&'), '&', trim((string) ($attachment['url'] ?? ''))) : '';
		if ($url === '') {
			$message = ($error !== '') ? $langs->trans('QontoPDPAttachmentReadFailed', $attachmentId, $error) : $langs->trans('QontoPDPAttachmentNoUrl', $attachmentId);
			return array('content' => null, 'error' => $message);
		}

		$content = $this->getGed()->downloadUrl($url);
		if ($content === false || $content === '') {
			// QontoGed::$error is a translation key of the core, whose texts are about local files: say what happened instead
			$causes = array(
				'ErrorBadUrl' => 'QontoPDPAttachmentBadUrl',
				'ErrorFileSizeTooLarge' => 'QontoPDPAttachmentTooLarge',
			);
			return array('content' => null, 'error' => $langs->trans($causes[$this->getGed()->error] ?? 'QontoPDPAttachmentDownloadFailed', $attachmentId));
		}

		return array('content' => $content, 'error' => '');
	}


	/**
	 * Call the Qonto API (every call of this provider to the Qonto API goes through here, so the call log is complete;
	 * only the download of a file from its pre-signed URL, outside the Qonto API, does not).
	 *
	 * @param string 						$resource 	    Resource relative URL, without leading slash (e.g. 'v2/supplier_invoices?per_page=100')
	 * @param 'POST'|'GET'|'HEAD'|'PUT'|'PUTALREADYFORMATED'|'POSTALREADYFORMATED'|'DELETE'|'PATCH' $method	HTTP method
	 * @param string|array|false 			$options 	    Body of the request (array, or JSON encoded string)
	 * @param array<string, string>			$extraHeaders   Optional additional headers (name => value)
	 * @param string|null					$callType       Functional type of the API call for logging purposes
	 * @return array{status_code:int,response:null|string|array<string,mixed>,call_id:null|string,errorMessage?:string}
	 */
	public function callApi($resource, $method, $options = false, $extraHeaders = [], $callType = '')
	{
		$method = dol_strtoupper((string) $method);
		$method = preg_replace('/ALREADYFORMATED$/', '', $method);

		$headers = array();
		foreach ((array) $extraHeaders as $headerName => $headerValue) {
			$headers[] = $headerName.': '.$headerValue;
		}

		$body = null;
		if (is_array($options)) {
			$body = $options;
		} elseif (is_string($options) && $options !== '') {
			$body = $options;
			$headers[] = 'Content-Type: application/json';
		}

		$result = $this->getApi()->request($method, '/'.ltrim((string) $resource, '/'), array(), $body, $headers);

		$response = ($result['data'] !== null) ? $result['data'] : $result['content'];

		// Record the call, so it shows up in the "API calls" list of the module. The Qonto trace id is kept
		// as request id, it is what Qonto support asks for. The pre-signed download URL of an attachment is
		// a temporary credential: it is masked in the log, the caller still gets it.
		$loggedResponse = (is_array($response) && strpos(ltrim((string) $resource, '/'), 'v2/attachments/') === 0) ? self::maskUrls($response) : $response;
		$logres = $this->logCall($callType ?: 'qonto_api', (string) $resource, $method, (is_array($body) ? $body : (string) $body), $loggedResponse, (int) $result['status_code'], (string) $result['trace_id']);

		$return = array('status_code' => (int) $result['status_code'], 'response' => $response, 'call_id' => $logres['call_id'] ?? null);
		if ($result['error'] !== '') {
			$return['errorMessage'] = $this->extractErrorMessage($result);
		}

		return $return;
	}

	/**
	 * Mask every 'url' value of a decoded answer (pre-signed download URLs), at any depth.
	 *
	 * @param  array<mixed> $data Decoded answer
	 * @return array<mixed>       Same answer, URLs masked
	 */
	private static function maskUrls(array $data)
	{
		foreach ($data as $key => $value) {
			if (is_array($value)) {
				$data[$key] = self::maskUrls($value);
			} elseif ($key === 'url' && is_string($value) && $value !== '') {
				$data[$key] = '***masked***';
			}
		}

		return $data;
	}

	/**
	 * Escape a message that can carry values of a received e-invoice, before it is put in HTML (synchronization
	 * report, tooltips, call log): keeps the line and bold tags of the messages EInvoicing builds, escapes the rest.
	 *
	 * Uses einvoicingSafeMessageHtml() of EInvoicing when it has it (Dolibarr/dolibarr-community-modules#1291),
	 * else the same code here, for the EInvoicing releases without it.
	 *
	 * TODO EINVOICING-1.5 (Dolibarr/dolibarr-community-modules PR #1291, "SEC: Escape received e-invoice values in the
	 * back office (stored XSS)") - to review once that PR is merged and in an EInvoicing release (1.5.0 if merged before
	 * it: check the release that actually holds it), in the comparative audit against that release. Then:
	 * - raise ActionsQontosync::EINVOICING_MIN_VERSION to that release, call einvoicingSafeMessageHtml() directly and
	 *   remove this method and its local copy;
	 * - compare runSyncFlows() with SuperPDPProvider::syncFlows() of that release (escaping of $flow['flowId'], of the
	 *   values of 'actiondata', transnoentitiesnoconv() instead of trans(), messages through einvoicingSafeMessageHtml())
	 *   and take back what the merged PR changed since, in the places marked "PR #1291" in this file;
	 * - check whether the protocol now escapes its messages at their source (CommonProtocol, CIIProtocol): the escaping
	 *   QontoSync adds on top (Qonto error texts, exception messages, importFlow() and importFromContent() messages,
	 *   message stored in the manual-action queue) stays harmless, the helper does not encode twice, but may become
	 *   redundant.
	 *
	 * @param  mixed  $message Message, already escaped at its source or not
	 * @return string          Safe HTML text
	 */
	private static function safeMessageHtml($message)
	{
		if (function_exists('einvoicingSafeMessageHtml')) {
			return einvoicingSafeMessageHtml((string) $message);
		}

		$message = (string) $message;
		if ($message === '') {
			return '';
		}
		// Protect the kept tags (every <br> variant becomes the plain tag: an attribute on it would survive the escaping),
		// escape the rest without encoding twice what is already escaped, then restore the kept tags.
		$protected = preg_replace('/<br\b[^>]*>/i', '__QONTOKEEPBR__', $message);
		$protected = str_replace(array('<b>', '</b>'), array('__QONTOKEEPB__', '__QONTOKEEPENDB__'), $protected);
		$escaped = dol_escape_htmltag($protected, 0, 0, 'br', 0, 1);

		return str_replace(array('__QONTOKEEPBR__', '__QONTOKEEPB__', '__QONTOKEEPENDB__'), array('<br>', '<b>', '</b>'), $escaped);
	}

	/**
	 * Build a readable error message from a failed call of QontoApi::request().
	 *
	 * @param array{status_code:int,content:string,data:?array,trace_id:string,error:string} $result Result of the call
	 * @return string
	 */
	private function extractErrorMessage(array $result)
	{
		$detail = '';
		$data = $result['data'];
		if (is_array($data)) {
			if (!empty($data['errors']) && is_array($data['errors'])) {
				$messages = array();
				foreach ($data['errors'] as $err) {
					if (is_array($err)) {
						$messages[] = trim((string) ($err['detail'] ?? ($err['message'] ?? ($err['code'] ?? ''))));
					} elseif (is_string($err)) {
						$messages[] = $err;
					}
				}
				$detail = implode(' | ', array_filter($messages));
			} elseif (!empty($data['message']) && is_string($data['message'])) {
				$detail = $data['message'];
			} elseif (!empty($data['error']) && is_string($data['error'])) {
				$detail = $data['error'];
			}
		}

		// QontoApi::$error is a translation key ('ErrorHTTPCode422 (Trace-ID: ...)'), not a message: on an HTTP
		// error the callers already print the status code, so only the Qonto detail and the trace id are kept.
		// A transport or configuration error (no HTTP code) keeps its own text, translated when it is a key.
		global $langs;

		$statusCode = (int) $result['status_code'];
		if ($statusCode > 0) {
			$message = ($detail !== '') ? $detail : 'HTTP '.$statusCode;
			if ((string) $result['trace_id'] !== '') {
				$message .= ' (Trace-ID: '.$result['trace_id'].')';
			}
			return $message;
		}

		return trim($langs->transnoentitiesnoconv((string) $result['error']).($detail !== '' ? ' - '.$detail : ''));
	}


	/**
	 * Send an electronic invoice. Not supported: this provider only receives supplier e-invoices.
	 *
	 * @param  Facture $object 	Invoice object
	 * @return string|false		Always false
	 */
	public function sendInvoice($object)
	{
		global $langs;

		$this->errors[] = $langs->trans('QontoPDPSendInvoiceNotSupported');

		return false;
	}


	/**
	 * Get the Qonto UUID of a supplier invoice: the flow id of the document EInvoicing stored for it
	 * when this provider imported it (the only link kept between Dolibarr and Qonto).
	 *
	 * @param  FactureFournisseur $object Supplier invoice
	 * @return string                      UUID, empty if unknown
	 */
	private function findQontoUuid($object)
	{
		global $conf;

		$uuidRegex = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

		$sql = "SELECT flow_id FROM ".$this->db->prefix()."einvoicing_document";
		$sql .= " WHERE fk_element_type = 'invoice_supplier'";
		$sql .= " AND fk_element_id = ".((int) $object->id);
		$sql .= " AND provider = '".$this->db->escape($this->getProviderCode())."'";
		$sql .= " AND entity = ".((int) $conf->entity);
		$sql .= " ORDER BY rowid DESC";
		$sql .= $this->db->plimit(1);

		$resql = $this->db->query($sql);
		if ($resql) {
			$obj = $this->db->fetch_object($resql);
			$this->db->free($resql);
			if ($obj && preg_match($uuidRegex, (string) $obj->flow_id)) {
				return (string) $obj->flow_id;
			}
		} else {
			dol_syslog(__METHOD__." Error reading the flow ID.", LOG_ERR);
		}

		return '';
	}

	/**
	 * Provider code stored in the tables of EInvoicing ('QONTO').
	 *
	 * @return string
	 */
	private function getProviderCode()
	{
		return (string) preg_replace('/ViaPartner$/', '', (string) ($this->providerName ?: 'QONTO'));
	}

	/**
	 * Send status message of an invoice to Qonto (lifecycle of the supplier e-invoice).
	 *
	 * Supported: 210 (refused, rejects the invoice), 211 and 212 (payment sent / paid, marks it as paid).
	 * 205 (approved) has no Qonto equivalent: nothing is sent, the status is only recorded with a note, so that
	 * approving or validating a received invoice in Dolibarr is not refused. Qonto has no equivalent for the
	 * other statuses.
	 *
	 * @param mixed		$object			Invoice object (SupplierInvoice)
	 * @param int		$statusCode		Status code to send
	 * @param string	$reasonCode		Reason code to send (optional)
	 * @param array{amount?:float,date?:int|string,reason?:string} $paymentData Payment data, 'date' is the date of the payment (timestamp or YYYY-MM-DD)
	 * @return array{res:int, message:string}	'res' 1 on success, -1 on failure
	 */
	public function sendStatusMessage($object, $statusCode, $reasonCode = '', $paymentData = array())
	{
		global $langs, $db;

		$langs->loadLangs(array('qontosync@qontosync', 'qontoeinvoicing@qontosync', 'einvoicing@einvoicing'));

		if (!is_object($object) || $object->element !== 'invoice_supplier') {
			return array('res' => -1, 'message' => $langs->trans('QontoPDPStatusOnlySupplierInvoices'));
		}

		if ($reasonCode == '-1') {
			$reasonCode = '';
		}
		$statusCode = (int) $statusCode;

		$uuid = $this->findQontoUuid($object);
		if ($uuid === '') {
			return array('res' => -1, 'message' => $langs->trans('QontoPDPInvoiceUnknown', (string) $object->ref));
		}

		$api = $this->getApi();
		if (!$api->isConfigured()) {
			return array('res' => -1, 'message' => $langs->trans('QontoPDPConfigMissing'));
		}

		$einvoicing = new EInvoicing($db);
		$statusLabel = $einvoicing->getStatusLabel($statusCode);

		$response = array();
		$skipNote = '';		// Set when Qonto already holds the status: nothing is sent, the status is only recorded

		if ($statusCode == EInvoicing::STATUS_APPROVED) {
			// No approval endpoint on Qonto. EInvoicing sends 205 when a received invoice is approved from its card
			// (the validation is rolled back if the status fails) or validated with EINVOICING_SEND_APPROVED_ON_VALIDATION:
			// refusing it would block these actions for nothing, so the status is only recorded.
			$skipNote = $langs->transnoentitiesnoconv('QontoPDPApprovedNotOnQonto');
		} elseif ($statusCode == EInvoicing::STATUS_REFUSED) {
			// Qonto requires a valid AFNOR reason code to reject a French e-invoice (since 2026-09-01). Its list is
			// a subset of the one of EInvoicing for the status "Refused", with the very same codes.
			$code = (string) $reasonCode;
			if ($code === '') {
				return array('res' => -1, 'message' => $langs->trans('QontoPDPRejectReasonRequired'));
			}
			if (!in_array($code, self::QONTO_REJECT_REASON_CODES, true)) {
				return array('res' => -1, 'message' => $langs->trans('QontoPDPRejectReasonNotSupported', $code));
			}

			$note = $code;
			if (!empty(EInvoicing::REASONS[$code]['label'])) {
				$note = $langs->transnoentitiesnoconv(EInvoicing::REASONS[$code]['label']);
				if ($note === EInvoicing::REASONS[$code]['label']) {
					$note = $code;
				}
			}

			// Qonto only rejects some statuses and answers 400 (invalid transition) to a second reject: read the
			// invoice first, as for the payment. A failed read is not blocking: the reject is tried.
			$current = $this->callApi('v2/supplier_invoices/'.rawurlencode($uuid), 'GET', false, array(), 'get_supplier_invoice_status');
			$remote = (is_array($current['response'] ?? null) && is_array($current['response']['supplier_invoice'] ?? null)) ? $current['response']['supplier_invoice'] : array();
			$remoteStatus = (string) ($remote['status'] ?? '');

			if ($remoteStatus === 'rejected') {
				$skipNote = $langs->transnoentitiesnoconv('QontoPDPAlreadyRejectedOnQonto');
			} elseif ($remoteStatus !== '' && !in_array($remoteStatus, self::QONTO_REJECTABLE_STATUSES, true)) {
				return array('res' => -1, 'message' => $langs->trans('QontoPDPRejectNotAllowed', dol_escape_htmltag($remoteStatus)));
			} else {
				// The AFNOR code is required for a French e-invoice and refused (422) for any other invoice, but the
				// Qonto documentation does not tell reliably which one an invoice is (is_einvoice is documented "for
				// German organizations only"). The code is sent by default, and the only documented 422 of reject is
				// this rule: on a 422, the reject is tried once more without the code.
				$payload = array('declined_note' => $note, 'declined_reason_code' => $code);
				$response = $this->callApi(
					'v2/supplier_invoices/'.rawurlencode($uuid).'/reject',
					'POST',
					array('supplier_invoice' => $payload),
					array(),
					'send_status_message'
				);
				if ((int) $response['status_code'] === 422) {
					unset($payload['declined_reason_code']);
					$retry = $this->callApi(
						'v2/supplier_invoices/'.rawurlencode($uuid).'/reject',
						'POST',
						array('supplier_invoice' => $payload),
						array(),
						'send_status_message'
					);
					// On a second failure, the first error is kept: it is the one about the invoice as sent
					if ((int) $retry['status_code'] >= 200 && (int) $retry['status_code'] < 300) {
						$response = $retry;
					}
				}
			}
		} elseif ($statusCode == EInvoicing::STATUS_PAYMENT_SENT || $statusCode == EInvoicing::STATUS_PAID) {
			// The payment is often already known by Qonto (invoice paid or scheduled from Qonto itself). mark_as_paid
			// would then fail: 422 on a paid invoice whose payment date differs, 400 on a scheduled one. Nothing has to
			// be sent in that case, the status is only recorded. A failed read is not blocking: mark_as_paid is tried.
			$current = $this->callApi('v2/supplier_invoices/'.rawurlencode($uuid), 'GET', false, array(), 'get_supplier_invoice_status');
			$remote = (is_array($current['response'] ?? null) && is_array($current['response']['supplier_invoice'] ?? null)) ? $current['response']['supplier_invoice'] : array();
			$remoteStatus = (string) ($remote['status'] ?? '');

			if ($remoteStatus === 'paid') {
				$skipNote = $this->alreadyPaidNote($remote);
			} elseif ($remoteStatus === 'scheduled') {
				$skipNote = $langs->transnoentitiesnoconv('QontoPDPPaymentScheduledOnQonto');
			} else {
				$paymentDate = dol_print_date(dol_now(), 'dayrfc', 'tzserver');
				if (!empty($paymentData['date'])) {
					if (is_numeric($paymentData['date'])) {
						$paymentDate = dol_print_date((int) $paymentData['date'], 'dayrfc', 'tzserver');
					} elseif (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', (string) $paymentData['date'])) {
						$paymentDate = (string) $paymentData['date'];
					}
				}

				// TODO EINVOICING-1.5 (Dolibarr/dolibarr-community-modules issue #1283, PR #1284) - to review and enable
				// in the comparative audit against EInvoicing 1.5. The PR gives the trigger the date of the latest
				// payment, so the automatic 211 already reaches this method with the right date. A status sent by hand
				// from the invoice card still comes with no date: EInvoicing then falls back on the latest payment in
				// CdarHandler, which this provider does not use (Qonto takes an API call, not a CDAR file), so the
				// same fallback is done here. No backward compatibility: enabled with the release of QontoSync that requires
				// EInvoicing 1.5 (raise ActionsQontosync::EINVOICING_MIN_VERSION to 1.5.0 at the same time).
				// Before enabling, check that #1284 is merged and that the method kept this name and signature.
				/*
				if (empty($paymentData['date'])) {
					$lastPaymentDate = (int) (new EInvoicing($this->db))->getLastSupplierPaymentDate((int) $object->id);
					if ($lastPaymentDate > 0) {
						$paymentDate = dol_print_date($lastPaymentDate, 'dayrfc', 'tzserver');
					}
				}
				*/

				$response = $this->callApi(
					'v2/supplier_invoices/'.rawurlencode($uuid).'/mark_as_paid',
					'POST',
					array('supplier_invoice' => array('payment_date' => $paymentDate)),
					array(),
					'send_status_message'
				);

				// Paid on Qonto between the read above and this call
				if ((int) $response['status_code'] === 422 && $this->hasQontoErrorCode($response['response'], 'already_paid_with_different_payment_date')) {
					$skipNote = $this->alreadyPaidNote(array());
				}
			}
		} else {
			return array('res' => -1, 'message' => $langs->trans('QontoPDPStatusNotSupported', $statusLabel ?: (string) $statusCode));
		}

		if ($skipNote === '' && ($response['status_code'] < 200 || $response['status_code'] >= 300)) {
			// Only returned, not added to $this->errors too: the card of the invoice prints both, so the
			// message would show twice (the other providers return it the same way).
			$message = $langs->transnoentitiesnoconv('QontoPDPStatusSendFailed', $this->name, (int) $response['status_code'], dol_escape_htmltag((string) ($response['errorMessage'] ?? 'No message')));
			return array('res' => -1, 'message' => $message);
		}

		// Qonto answers synchronously: the status is accepted (or Qonto already holds it). Record it the way the
		// other providers do.
		$rowid = $einvoicing->storeStatusMessage($object->id, $object->element, $statusCode, '', 'out', $uuid, '', '', null, (string) $reasonCode);
		if ($rowid > 0) {
			$einvoicing->updateStatusMessageValidation($rowid, '', 'Ok', $skipNote);
		} else {
			dol_syslog(__METHOD__." Failed to store the status message of supplier invoice ".$object->id, LOG_WARNING);
		}

		$eventLabel = "EINVOICING - ".$langs->transnoentitiesnoconv("SendingStatus").' ['.$statusLabel.']';
		$eventMessage = "EINVOICING - ".$langs->transnoentitiesnoconv("SendingStatus")." (From sendStatusMessage) - [Dolibarr: ".$statusLabel.", ".$this->name.": Ok]";
		if ($skipNote !== '') {
			$eventMessage .= " - ".$skipNote;
		}
		if ($this->addEvent('STATUS', $eventLabel, $eventMessage, $object) < 0) {
			dol_syslog(__METHOD__." Failed to log event for supplier invoice ".$object->id, LOG_WARNING);
		}

		return array('res' => 1, 'message' => ($skipNote !== '' ? dol_escape_htmltag($skipNote) : ''));
	}

	/**
	 * Note recorded instead of a mark_as_paid call when Qonto already holds the invoice as paid.
	 *
	 * @param  array<string,mixed> $remote Qonto supplier invoice (may be empty)
	 * @return string                      Note, not HTML escaped
	 */
	private function alreadyPaidNote(array $remote)
	{
		global $langs;

		$date = (string) ($remote['payment_date'] ?? '');
		if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}/', $date)) {
			return $langs->transnoentitiesnoconv('QontoPDPAlreadyPaidOnQontoOn', dol_substr($date, 0, 10));
		}

		return $langs->transnoentitiesnoconv('QontoPDPAlreadyPaidOnQonto');
	}

	/**
	 * Tell whether a decoded Qonto error answer holds a given error code (errors[].code).
	 *
	 * @param  mixed  $response Decoded answer
	 * @param  string $code     Error code looked for
	 * @return bool
	 */
	private function hasQontoErrorCode($response, $code)
	{
		if (!is_array($response) || empty($response['errors']) || !is_array($response['errors'])) {
			return false;
		}
		foreach ($response['errors'] as $error) {
			if (is_array($error) && (string) ($error['code'] ?? '') === $code) {
				return true;
			}
		}

		return false;
	}


	/**
	 * Send a sample electronic invoice for testing purposes.
	 *
	 * Qonto receives only: the sample can be generated, never sent.
	 *
	 * @param 	int 			$onlymake		1=to only make the sample
	 * @return 	array|int						Array of messages, 0 on failure.
	 */
	public function sendSampleInvoice($onlymake = 0)
	{
		global $langs;

		$outputLog = array();

		$einvoicing = new EInvoicing($this->db);

		try {
			if (empty($this->exchangeProtocol)) {
				$exchangeProtocolConf = getDolGlobalString('EINVOICING_PROTOCOL');
				$ProtocolManager = new ProtocolManager($this->db);
				$this->exchangeProtocol = $ProtocolManager->getProtocol($exchangeProtocolConf);
			}

			$resarray = $this->exchangeProtocol->generateSampleInvoice($einvoicing);	// QontoSync requires Dolibarr 24+
			if ($resarray === -1) {
				$this->errors[] = $this->exchangeProtocol->error;
				return 0;
			}
			$invoice_path = (string) $resarray['path'];
			$ref = $resarray['ref'];
		} catch (\Throwable $e) {
			$this->errors[] = $e->getMessage();
			return 0;
		}

		if (empty($ref) || empty($invoice_path)) {
			$this->errors[] = 'Failed to generate the sample invoice';
			return 0;
		}

		$outputLog[] = "Sample invoice generated successfully: ".$invoice_path;

		if ($onlymake) {
			return $outputLog;
		}

		$this->errors[] = $langs->trans('QontoPDPSendInvoiceNotSupported');

		return 0;
	}

	/**
	 * Validate an electronic invoice file. Qonto has no validator.
	 *
	 * @param 	int 	$idinvoice 	ID of the invoice to check
	 * @param 	string 	$filePath 	Path to the invoice file to validate
	 * @return 	array{res:int,message:string}	Validation result
	 */
	public function validateEInvoiceFile($idinvoice, $filePath)
	{
		global $langs;

		return array('res' => -1, 'message' => $langs->trans('NoAvailableValidatorforThisAccessPoint'));
	}


	/**
	 * Synchronize flows with Qonto: the supplier e-invoices received by the platform.
	 *
	 * Same contract as SuperPDPProvider::syncFlows(). The flow id is the UUID of the Qonto supplier invoice.
	 *
	 * @param   int   $syncFromDate     Timestamp from which to start synchronization. If 0, begins from epoch.
	 * @param   int   $limit            Maximum number of flows to synchronize. 0 means no limit.
	 * @return 	bool|array{res:int, messages:string[], alreadyrunning?:int, totalFlows?:?int, alreadyExist?:int, syncedFlows?:int, batchlimit?:int, actions?:array<string,array{actionurl:string,actioncode:string,action:string,businessmessage:string}>, details?:string[], errors?:string[]}
	 */
	public function syncFlows($syncFromDate = 0, $limit = 0)
	{
		global $langs;

		$langs->loadLangs(array('qontosync@qontosync', 'qontoeinvoicing@qontosync', 'einvoicing@einvoicing'));

		// Reception disabled in EInvoicing ("Enable import of purchase invoices" off, or generation only mode): EInvoicing
		// still runs the synchronization, for the statuses of the invoices sent, and leaves the check to the provider.
		// Qonto only receives, so there is nothing else to synchronize. Nothing is read nor stored: the invoices received
		// meanwhile are imported by the first synchronization once the reception is enabled again (the built-in providers
		// record them as processed instead, see Dolibarr/dolibarr-community-modules#1293).
		if (einvoicingReceptionDisabled()) {
			dol_syslog(__METHOD__." Reception of supplier invoices disabled in EInvoicing, nothing synchronized", LOG_INFO, 0, "_einvoicing");
			return array('res' => 1, 'messages' => array($langs->trans('QontoPDPReceptionDisabled')),
				'totalFlows' => null, 'alreadyExist' => 0, 'syncedFlows' => 0, 'batchlimit' => $limit);
		}

		// The cron job and the "Synchronize" button can run at the same time: both would read the same new
		// invoices and store each of them twice. Only one run at a time, the other one stops at once.
		// syncFlow() takes the same lock, for the retries of a pending flow.
		// TODO EINVOICING-1.5 (Dolibarr/dolibarr-community-modules issue #1285, PR #1286) - to review and remove
		// in the comparative audit against EInvoicing 1.5, if #1286 is part of it. Its syncFlowsLocked() then
		// takes a lock of its own around syncFlows() (cron job, Synchronize button), and the PR takes it around
		// syncFlow() in sync_pending_list.php (retries of a pending flow) and in Document::reimport() (commit
		// c5dd6e64: two reimports of a document at the same time left the lines of its draft several times).
		// Every call of our provider is then locked by EInvoicing. Remove then: this lock (syncFlows() calls
		// runSyncFlows() directly, and runSyncFlows() can be merged back into it), the lock of syncFlow()
		// (importFlow() becomes syncFlow() again), acquireQontoSyncLock(), releaseQontoSyncLock(),
		// getQontoSyncLockName() and the key QontoPDPSyncAlreadyRunning in the four qontoeinvoicing.lang files.
		// Raise ActionsQontosync::EINVOICING_MIN_VERSION to 1.5.0 at the same time. Until then, keep our names
		// apart from the #1286 public acquireSyncLock()/releaseSyncLock() and protected getSyncLockName():
		// a private method of the same name is a PHP fatal error once that PR is merged.
		$lock = $this->acquireQontoSyncLock();
		if ($lock === false) {
			// Not a failure: the running one imports the new invoices. Same answer as syncFlowsLocked() of #1286:
			// the cron job ends without error and the Synchronize page shows a notice, not an error.
			dol_syslog(__METHOD__." Another synchronization is running, this one is skipped", LOG_WARNING, 0, "_einvoicing");
			return array('res' => 1, 'alreadyrunning' => 1, 'messages' => array($langs->trans('QontoPDPSyncAlreadyRunning')),
				'totalFlows' => null, 'alreadyExist' => 0, 'syncedFlows' => 0, 'batchlimit' => $limit);
		}

		try {
			return $this->runSyncFlows($syncFromDate, $limit);
		} finally {
			if ($lock === true) {
				$this->releaseQontoSyncLock();
			}
		}
	}

	/**
	 * Name of the lock that serializes the synchronizations of an entity. MySQL lock names are shared by the
	 * whole server, so the database name is part of it (64 characters max).
	 *
	 * @return string
	 */
	private function getQontoSyncLockName()
	{
		global $conf;

		return 'qontosync_sync_'.md5((string) $this->db->database_name).'_'.((int) $conf->entity);
	}

	/**
	 * Take the synchronization lock, without waiting.
	 *
	 * A named lock (MySQL/MariaDB) or an advisory lock (PostgreSQL): both are tied to the database connection,
	 * so they are released if the process dies. Other drivers have no such lock: the run goes on without it.
	 *
	 * @return bool|null True if taken, false if another run holds it, null if no lock is available
	 */
	private function acquireQontoSyncLock()
	{
		$name = $this->getQontoSyncLockName();
		if ($this->db->type == 'mysqli') {
			$resql = $this->db->query("SELECT GET_LOCK('".$this->db->escape($name)."', 0) as acquired");
		} elseif ($this->db->type == 'pgsql') {
			$resql = $this->db->query("SELECT pg_try_advisory_lock(".((int) crc32($name)).") as acquired");
		} else {
			return null;
		}
		if (!$resql) {
			dol_syslog(__METHOD__." Synchronization lock not available.", LOG_WARNING);
			return null;
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);

		return !empty($obj) && ($obj->acquired === 't' || (string) $obj->acquired === '1');
	}

	/**
	 * Release the lock taken by acquireQontoSyncLock().
	 *
	 * @return void
	 */
	private function releaseQontoSyncLock()
	{
		$name = $this->getQontoSyncLockName();
		if ($this->db->type == 'mysqli') {
			$this->db->query("SELECT RELEASE_LOCK('".$this->db->escape($name)."')");
		} elseif ($this->db->type == 'pgsql') {
			$this->db->query("SELECT pg_advisory_unlock(".((int) crc32($name)).")");
		}
	}

	/**
	 * Body of syncFlows(), run under the synchronization lock.
	 *
	 * @param   int   $syncFromDate     Timestamp from which to start synchronization. If 0, begins from epoch.
	 * @param   int   $limit            Maximum number of flows to synchronize. 0 means no limit.
	 * @return 	array<string,mixed>     Same as syncFlows()
	 */
	private function runSyncFlows($syncFromDate, $limit)
	{
		global $db, $conf, $langs, $user;
		global $form;

		if (!is_object($form)) {
			if (!class_exists('Form')) require_once DOL_DOCUMENT_ROOT . '/core/class/html.form.class.php';
			$form = new Form($db);
		}

		// Start the run with a clean "last unprocessed invoice" diagnostic; failed flows re-create it.
		$this->clearIncomingDiagnosticFiles();

		$results_messages = array();	// result message (technical error)
		$error_messages = array();		// subset of the above holding only what made the run fail
		$actions = array();				// business message (manual action to do)

		self::$EINVOICING_LAST_IMPORT_KEY = dol_print_date(dol_now(), 'dayhourlog');

		$batchlimit = $limit;			// What the operator asked for, kept for the recap
		$maxToProcess = $limit;			// Ceiling on new flows imported or skipped (see $newProcessedFlows), 0 for none
		$totalFlows = null;
		$error = 0;
		$alreadyExist = 0;
		$syncedFlows = 0;
		$postponedFlows = 0;	// Flows skipped with EINVOICING_ENABLE_POSTPONE_FLOWS, nothing stored for them (see the 'postponeflow' branch below)
		$pendingQueued = 0;		// Flows recorded in the manual-action queue instead of aborting the whole run
		$providershort = $this->getProviderCode();
		if (!class_exists('EInvoicingSyncPending')) dol_include_once('/einvoicing/class/einvoicingsyncpending.class.php', 'EInvoicingSyncPending');
		$syncPending = new EInvoicingSyncPending($db);
		$call_id = null;
		$i = 0;
		$flow = null;

		if (!$this->validateConfiguration()) {
			$errormessage = $langs->trans('QontoPDPConfigMissing');
			$results_messages[] = $errormessage;
			$error_messages[] = $errormessage;
			return array('res' => 0, 'messages' => $results_messages, 'errors' => $error_messages);
		}

		// 1. List the supplier e-invoices received by Qonto, updated since the last synchronization.
		// The window is closed at the start of the run and read in ascending updated_at order (as the Qonto
		// sync guide recommends): an invoice updated while the pages are walked leaves the window instead of
		// shifting the pagination, and is read by the next run. Ascending order also keeps the cursor of the
		// next run (the last updated date stored) safe when the run stops early (limit, MAX_SYNC_BATCHES, error).
		$batchSize = 100;
		$baseResource = 'v2/supplier_invoices?filter[source][]=e_invoicing&sort_by='.rawurlencode('updated_at:asc').'&per_page='.$batchSize;
		if ($syncFromDate > 0) {
			$baseResource .= '&filter[updated_at_from]='.rawurlencode(dol_print_date((int) $syncFromDate, 'dayhourrfc', 'gmt'));
		}
		$baseResource .= '&filter[updated_at_to]='.rawurlencode(dol_print_date(dol_now(), 'dayhourrfc', 'gmt'));

		dol_syslog(__METHOD__ . " syncFlows start from " . ($syncFromDate > 0 ? dol_print_date($syncFromDate, 'standard') : 'epoch') . " limit " . $limit, LOG_DEBUG, 0, "_einvoicing");

		$listedIds = array();	// Ids already listed in this run: equal updated_at values can repeat one across pages
		$alreadyProcessedFlowIds = array();
		$newProcessedFlows = 0;	// New flows imported or skipped (res 0) by this run: what the ceiling counts
		$stop = false;			// Leaves the walk of the pages: error, or ceiling reached
		$page = 1;
		$batchNumber = 0;
		while ($page && !$stop) {
			$batchNumber++;
			if ($batchNumber > self::MAX_SYNC_BATCHES) {
				$results_messages[] = "Stopped after " . self::MAX_SYNC_BATCHES . " pages, the window still holds invoices. Run the synchronization again to continue.";
				break;
			}

			// Only the first call is typed as a synchronization: it creates the Call row the whole run is reported on.
			$response = $this->callApi($baseResource.'&page='.$page, 'GET', false, array(), ($batchNumber == 1 ? "synchronization" : "synchronization_page"));

			if ($response['status_code'] != 200 || !is_array($response['response'])) {
				$errormessage = "Failed to retrieve flows for synchronization." . ' (HTTP ' . ((int) $response['status_code']) . (empty($response['errorMessage']) ? '' : ' - ' . dol_escape_htmltag((string) $response['errorMessage'])) . ')';
				$this->errors[] = $errormessage;
				$results_messages[] = $errormessage;
				$error_messages[] = $errormessage;

				dol_syslog(__METHOD__ . " Failed to retrieve the list of flows for synchronization.", LOG_DEBUG, 0, "_einvoicing");
				return array('res' => 0, 'messages' => $results_messages, 'errors' => $error_messages);
			}

			if ($batchNumber == 1) {
				$call_id = $response['call_id'] ?? null;
				// Size of the listing, already processed flows included (same meaning as the "total" of the other providers)
				if (isset($response['response']['meta']['total_count']) && is_numeric($response['response']['meta']['total_count'])) {
					$totalFlows = (int) $response['response']['meta']['total_count'];
				}
			}

			$pageItems = array();
			$items = $response['response']['supplier_invoices'] ?? array();
			if (is_array($items)) {
				foreach ($items as $item) {
					if (is_array($item) && !empty($item['id']) && ($item['status'] ?? '') !== 'discarded' && !isset($listedIds[(string) $item['id']])) {
						$listedIds[(string) $item['id']] = true;
						$pageItems[] = $item;
					}
				}
			}

			// 2. Flows of this page already processed (stored in einvoicing_document)
			if (!empty($pageItems)) {
				$sanitizedFlowIds = array();
				foreach ($pageItems as $item) {
					$sanitizedFlowIds[] = "'" . $db->escape((string) $item['id']) . "'";
				}
				$sql = "SELECT flow_id FROM " . $db->prefix() . "einvoicing_document";
				$sql .= " WHERE flow_id IN (" . implode(',', $sanitizedFlowIds) . ")";
				$sql .= " AND provider = '" . $db->escape($providershort) . "'";
				$sql .= " AND entity = " . ((int) $conf->entity);
				$resql = $db->query($sql);
				if (!$resql) {
					$errormessage = "Failed to retrieve from database the list of flows already processed. ".$db->lasterror();
					$this->errors[] = $errormessage;
					$results_messages[] = $errormessage;
					$error_messages[] = $errormessage;

					dol_syslog(__METHOD__ . " Failed to retrieve flows already processed among the list of flows received.", LOG_DEBUG, 0, "_einvoicing");
					return array('res' => 0, 'messages' => $results_messages, 'errors' => $error_messages);
				}
				while ($obj = $db->fetch_object($resql)) {
					$alreadyProcessedFlowIds[$obj->flow_id] = $obj->flow_id;
				}
				$db->free($resql);
			}

			// TODO EINVOICING-1.5 (Dolibarr/dolibarr-community-modules PR #1291) - see safeMessageHtml(). The escaping of
			// the messages and of the received values below mirrors SuperPDPProvider::syncFlows() of that PR: realign it on
			// the release that holds the PR.
			// 3. Process the new flows of this page before reading the next one, in ascending updated_at order: the
			// pages come that way from the API, and the page is sorted anyway (stable on equal dates), because the
			// cursor of the next run is the last updated date stored. Flows postponed or queued for a manual action
			// are not stored and do not count towards the ceiling, so they cannot keep the next pages from being read.
			usort($pageItems, function ($a, $b) {
				return $this->updatedAtTimestamp($a['updated_at'] ?? '') <=> $this->updatedAtTimestamp($b['updated_at'] ?? '');
			});
			foreach ($pageItems as $qontoInvoice) {
				$i++;

				$flow = array(
					'flowId' => (string) $qontoInvoice['id'],
					'flowDirection' => 'In',
					'flowType' => 'SupplierInvoice',
					'trackingId' => (string) ($qontoInvoice['invoice_number'] ?? ''),
					'updatedAt' => (string) ($qontoInvoice['updated_at'] ?? ''),
				);

				if (isset($alreadyProcessedFlowIds[$flow['flowId']])) {
					dol_syslog(__METHOD__ . " #" . $i . " Flow " . qontosyncLogValue($flow['flowId'], 36) . " already processed, discard it.", LOG_DEBUG, 0, "_einvoicing");
					$alreadyExist++;
					continue;
				}

				$rescode = '';
				try {
					dol_syslog(__METHOD__ . " #" . $i . " Process flow " . qontosyncLogValue($flow['flowId'], 36), LOG_DEBUG, 0, "_einvoicing");

					// Do a unitary sync of flow $flow['flowId'] (importFlow(): this run already holds the lock)
					$res = $this->importFlow($flow['flowId'], $call_id);

					// If res < 0, rollback
					if ($res['res'] < 0) {
						if (getDolGlobalInt('EINVOICING_ENABLE_POSTPONE_FLOWS') && !empty($res['postponeflow'])) {
							// Nothing was stored for this flow, and nothing records that it was seen: a later run tries it
							// again only while its window still lists it. The scheduled job starts the window at the last
							// updated date stored minus EINVOICING_SYNC_MARGIN_TIME_HOURS (Document::cronSyncFlows()), and
							// the Synchronize form suggests the same date. So once an invoice updated later than this flow
							// by more than that margin is stored, the flow is no longer listed and its invoice is never
							// imported, unless a synchronization is run by hand from an earlier date. Same behaviour as
							// the providers of EInvoicing 1.4.0 (its doc/POSTPONED-FLOWS.md), and the reason why the option
							// is hidden and off by default: without it, each run stops on the flow (see below).
							// Report it with the action to do and carry on.
							// TODO EINVOICING-1.5 (Dolibarr/dolibarr-community-modules PR #1060, PR #1331 to #1334) - to
							// review in the comparative audit against EInvoicing 1.5: record the postponed flows durably
							// instead of relying on the window, and decide then whether the run still has to stop on such
							// a flow without the option. #1060 queues them in llx_einvoicing_sync_pending and takes them
							// again by flow id at the head of syncFlows(). #1331 to #1334 keep every listed flow in a
							// reception journal, and #1334 removes EInvoicingSyncPending and sync_pending_list.php. None
							// is merged: nothing is built on EInvoicingSyncPending here before one of them is released.
							$actions[$res['actioncode']] = array(
								'actionurl' => ($res['actionurl'] ?? ''),
								'actioncode' => $res['actioncode'],
								'action' => $res['action'],
								'businessmessage' => (empty($res['businessmessage']) ? $langs->transnoentitiesnoconv("CantReadTheDocumentOfTheImportedInvoice", dol_escape_htmltag((string) $flow['flowId'])) : $res['businessmessage'])
									. $form->textwithpicto('', "ERROR_SYNCFLOW - Failed to synchronize flow " . dol_escape_htmltag((string) $flow['flowId']) . ": " . self::safeMessageHtml($res['message'] ?? ''), 1, 'help', '', 0, 2, 'help')
							);

							dol_syslog(__METHOD__ . " Flow " . qontosyncLogValue($flow['flowId'], 36) . " postponed: " . qontosyncLogValue((string) $res['message'], 200), LOG_WARNING, 0, "_einvoicing");
							$results_messages[] = "Flow " . dol_escape_htmltag((string) $flow['flowId']) . " postponed (nothing stored, tried again only while a later synchronization still lists it): " . self::safeMessageHtml($res['message'] ?? '');

							$postponedFlows++;
							continue;
						}

						if (isset($res['action']) && $res['action'] != '') {	// Save the business errors if it is
							$rescode = $res['actioncode'] ?? '0';
							$actions[$rescode] = array(
								'actionurl' => $res['actionurl'] ?? '',
								'actioncode' => ($res['actioncode'] ?? '0'),
								'action' => $res['action'],
								'actiondata' => $res['actiondata'] ?? array()
							);
							// Some error return directly the business action to do.
							if (!empty($res['businessmessage'])) {
								$actions[$rescode]['businessmessage'] = $res['businessmessage'] . $form->textwithpicto('', "ERROR_SYNCFLOW - Failed to synchronize flow " . dol_escape_htmltag((string) $flow['flowId']) . ": " . self::safeMessageHtml($res['message'] ?? ''), 1, 'help', '', 0, 2, 'help');
							}

							// Complete the $actions array with the Business error message for common known cases.
							$technicalTip = $form->textwithpicto('', "ERROR_SYNCFLOW - Failed to synchronize flow " . dol_escape_htmltag((string) $flow['flowId']) . ": " . self::safeMessageHtml($res['message'] ?? ''), 1, 'help', '', 0, 2, 'help');
							if ($rescode == 'THIRDPARTY_NOT_FOUND') {
								$infostring = '';
								foreach ($res['actiondata'] ?? [] as $datakey => $dataval) {
									if ($datakey && $dataval && in_array($datakey, array('name', 'email', 'vatnumber', 'idprof1'))) {
										$transdatakey = dol_ucfirst($datakey);
										if ($transdatakey == 'Vatnumber') {
											$transdatakey = 'VATIntraShort';
										}
										if ($transdatakey == 'Idprof1') {
											$transdatakey = 'ProfId1';
										}
										$infostring .= ($infostring ? ', ' : '');
										$infostring .= $langs->transnoentitiesnoconv($transdatakey);
										$infostring .= ': '.dol_escape_htmltag((string) $dataval);
									}
								}
								$actions[$rescode]['businessmessage'] = $langs->transnoentitiesnoconv("CantFindThirdpartyFromTheImportedInvoice", $infostring) . $technicalTip;
							}
							if ($rescode == 'THIRDPARTY_DUPLICATE_VAT') {
								$actions[$rescode]['businessmessage'] = $langs->transnoentitiesnoconv("SuppliersWithDuplicateVATCode", dol_escape_htmltag((string) ($res['actiondata']['vatnumber'] ?? ''))) . $technicalTip;
							}
							if ($rescode == 'THIRDPARTY_DUPLICATE_SUPPLIER_CODE') {
								$actions[$rescode]['businessmessage'] = $langs->transnoentitiesnoconv("SuppliersWithDuplicateCode", dol_escape_htmltag((string) ($res['actiondata']['suppliercode'] ?? ''))) . $technicalTip;
							}
							if ($rescode == 'PRODUCT_NOT_FOUND') {
								$langs->load("products");
								$infostring = '';
								if (!empty($res['actiondata']['socid'])) {
									$tmpthirdparty = new Societe($db);
									$tmpthirdparty->fetch($res['actiondata']['socid']);
									$infostring .= $langs->transnoentitiesnoconv("Supplier") . ': ' . dol_escape_htmltag((string) $tmpthirdparty->name);
								}
								foreach ($res['actiondata'] ?? [] as $datakey => $dataval) {
									if ($datakey && $dataval && in_array($datakey, array('supplierref', 'label'))) {
										$transdatakey = dol_ucfirst($datakey);
										if ($transdatakey == 'Supplierref') {
											$transdatakey = 'SupplierRef';
										}
										if ($transdatakey == 'Label') {
											$transdatakey = 'ProductLabel';
										}
										$infostring .= ($infostring ? ', ' : '');
										$infostring .= $langs->transnoentitiesnoconv($transdatakey);
										$infostring .= ': '.dol_escape_htmltag((string) $dataval);
									}
								}
								$actions[$rescode]['businessmessage'] = $langs->transnoentitiesnoconv("CantFindProductFromTheImportedInvoice", $infostring) . $technicalTip;
							}
						}

						// Opt-in skip-and-continue queue (hidden option EINVOICING_ENABLE_MANUAL_ACTION_QUEUE), same as the other providers.
						if (getDolGlobalInt('EINVOICING_ENABLE_MANUAL_ACTION_QUEUE')
							&& in_array($rescode, array('THIRDPARTY_NOT_FOUND', 'PRODUCT_NOT_FOUND', 'DEFAULT_ROUTING_MIXED_UNSET', 'SUPPLIER_INVOICE_FOUND_WITH_BAD_AMOUNT'))) {
							$manualactions = array();
							if (!empty($res['allactiondata']) && is_array($res['allactiondata'])) {
								foreach ($res['allactiondata'] as $akey => $adata) {
									if (!empty($adata['url'])) {
										$manualactions[] = array('key' => $akey, 'url' => $adata['url'], 'label' => ($adata['label'] ?? ''));
									}
								}
							} elseif (!empty($res['actionurl'])) {
								$manualactions[] = array('key' => ($rescode == 'THIRDPARTY_NOT_FOUND' ? 'createthirdparty' : 'create'), 'url' => $res['actionurl'], 'label' => '');
							}
							$syncPending->queueFromFlow($flow, $providershort, $rescode, self::safeMessageHtml($res['message'] ?? ''), $manualactions, $user, ($res['action'] ?? ''), ($res['actiondata'] ?? array()));
							dol_syslog(__METHOD__ . " Flow " . qontosyncLogValue($flow['flowId'], 36) . " queued for manual action (" . $rescode . "), synchronization continues.", LOG_WARNING, 0, "_einvoicing");
							$results_messages[] = "<span class=\"opacitylow\">Flow " . dol_escape_htmltag((string) $flow['flowId']) . " queued for manual action (" . dol_escape_htmltag((string) $rescode) . "): " . self::safeMessageHtml($res['message'] ?? '') . "</span>";
							$pendingQueued++;
							continue;
						}

						dol_syslog(__METHOD__ . " Failed to synchronize flow " . qontosyncLogValue($flow['flowId'], 36) . ": " . qontosyncLogValue((string) $res['message'], 200), LOG_DEBUG, 0, "_einvoicing");
						$errormessage = "ERROR_SYNCFLOW - Failed to synchronize flow " . dol_escape_htmltag((string) $flow['flowId']) . ": " . self::safeMessageHtml($res['message'] ?? '');
						$results_messages[] = $errormessage;
						$error_messages[] = $errormessage;

						$error++;
					}

					// If res == 0, commit but count it as already existed
					if ($res['res'] == 0) {
						$results_messages[] = "<span class=\"opacitylow\">Flow " . dol_escape_htmltag((string) $flow['flowId']) . " skipped: " . self::safeMessageHtml($res['message'] ?? '') . "</span>";
						$alreadyExist++;
					}

					// If res == 1, commit and count as synced
					if ($res['res'] > 0) {
						$syncedFlows++;
					}

					// Imported or skipped (res 0): the flow is done with, it counts towards the ceiling
					if ($res['res'] >= 0) {
						$newProcessedFlows++;
					}

					// A flow that finally synchronized (or now already exists) leaves the manual-action queue, linked to the
					// supplier invoice it created. 'res' is a status, not an id: the invoice is the one booked on the document
					// of the flow (same fix as Dolibarr/dolibarr-community-modules#1289, issue #1288).
					if (getDolGlobalInt('EINVOICING_ENABLE_MANUAL_ACTION_QUEUE') && $res['res'] >= 0) {
						$resolvedElementId = $this->findSupplierInvoiceByFlowId((string) $flow['flowId']);
						$syncPending->resolveByFlowId($flow['flowId'], $providershort, $user, ($resolvedElementId > 0 ? 'invoice_supplier' : ''), $resolvedElementId);
					}
				} catch (\Throwable $e) {
					$errormessage = "Exception occurred while synchronizing flow " . dol_escape_htmltag((string) $flow['flowId']) . ": " . dol_escape_htmltag($e->getMessage());
					$results_messages[] = $errormessage;
					$error_messages[] = $errormessage;
					$error++;
				}

				if ($error > 0) {
					if (in_array($rescode, array(
						'THIRDPARTY_NOT_FOUND',
						'PRODUCT_NOT_FOUND',
						'DEFAULT_ROUTING_MIXED_UNSET',
						'THIRDPARTY_DUPLICATE_VAT',
						'THIRDPARTY_DUPLICATE_SUPPLIER_CODE'
					))) {
						$results_messages[] = "Aborting synchronization due to a business error. There is a manual action to do.";
					} else {
						$results_messages[] = "Aborting synchronization due to errors.";
					}
					$stop = true;
					break;
				}

				// The ceiling counts the new flows imported or skipped, not those postponed or queued
				if ($maxToProcess > 0 && $newProcessedFlows >= $maxToProcess) {
					$stop = true;
					break;
				}
			}

			$next = $response['response']['meta']['next_page'] ?? null;
			$page = (!empty($next) && (int) $next > $page) ? (int) $next : 0;
		}

		$globalres = ($error > 0 ? -1 : 1);

		// $error only grows inside the loop, after $flow is set (earlier failures return): an aborted run always names its flow
		$globalresultmessage = ($globalres == 1) ? $langs->trans("SyncCompletedSuccessfuly") . ($batchlimit > 0 ? ' <span class="opacitylow">(' . $langs->trans("maxNumberToProcess") . ': ' . $batchlimit . ")</span>" : "") : ($langs->trans("SyncAborted", $i, $limit, $flow['flowId']));

		dol_syslog(__METHOD__ . " syncFlows end : " . qontosyncLogValue($globalresultmessage, 200), LOG_DEBUG, 0, "_einvoicing");

		$messages = array();
		$messages[] = $globalresultmessage;
		if ($globalres == 1) {
			if (!is_null($totalFlows)) {
				$messages[] = $langs->trans("TotalToSync") . ": <b>" . $totalFlows . "</b>";
			}
		}
		$messages[] = $langs->trans("TotalSkippedSync") . ": <b>" . $alreadyExist . "</b> - " . $langs->trans("TotalNewSync") . ": <b>" . $syncedFlows . "</b>";
		if ($postponedFlows > 0) {
			$messages[] = $langs->trans("TotalPostponedSync") . ": <b>" . $postponedFlows . "</b>";
		}
		if ($pendingQueued > 0) {
			$messages[] = $langs->trans("TotalQueuedForManualAction") . ": <b>" . $pendingQueued . "</b> "
				. '<a href="' . dol_buildpath('/einvoicing/sync_pending_list.php', 1) . '" class="paddingleft">' . $langs->trans("GoToPendingQueue") . ' &rarr;</a>';
		}

		// Processing result that will be saved in DB
		$processingResult = '';
		if (!empty($results_messages)) {
			$processingResult .= implode("<br>----------------------<br>", $results_messages);
		}
		$processingResult .= "<br>----------------------<br>" . implode("<br>", $messages);
		$processingResult = "Processing result:<br>" . $processingResult;
		$processingResult = $this->makeStorableDebugPayload($processingResult);

		// Save sync recap (only when this sync is attached to a Call row)
		if ($call_id) {
			$sql = "UPDATE " . $db->prefix() . "einvoicing_call";
			$sql .= " SET totalflow = " . (is_null($totalFlows) ? "null" : ((int) $totalFlows)) . ",
                successflow = " . ((int) $syncedFlows) . ",
                skippedflow = " . ((int) $alreadyExist) . ",
                batchlimit = " . ((int) $batchlimit) . ",
                processing_result = '" . $db->escape($processingResult) . "',
                    fk_user_modif = " . ((int) $user->id) . "
            WHERE call_id = '" . $db->escape($call_id) . "'";
			$db->query($sql);
		}

		return [
			'res' => $globalres,
			'messages' => $messages,
			'totalFlows' => $totalFlows,
			'alreadyExist' => $alreadyExist,
			'syncedFlows' => $syncedFlows,
			'pendingQueued' => $pendingQueued,
			'batchlimit' => $batchlimit,
			'actions' => $actions,
			'details' => $results_messages,
			'errors' => $error_messages
		];
	}

	/**
	 * Convert a date returned by Qonto (RFC3339, with or without time zone) into a timestamp.
	 *
	 * @param  string $value Date as returned by Qonto
	 * @return int           Timestamp, 0 if empty or invalid
	 */
	private function updatedAtTimestamp($value)
	{
		if (empty($value)) {
			return 0;
		}

		try {
			$dt = new DateTimeImmutable((string) $value, new DateTimeZone('UTC'));	// The zone is only used when the value has none
			return (int) $dt->getTimestamp();
		} catch (Exception $e) {
			return 0;
		}
	}


	/**
	 * Synchronize one flow: read a received Qonto supplier e-invoice and create the supplier invoice it carries.
	 *
	 * @param string 		$flowId        	Flow id: UUID of the Qonto supplier invoice
	 * @param string|null 	$call_id  		Call ID for logging purposes
	 * @return array{res:int<-1,1>, message:string, postponeflow?:int, actioncode?:string|null, actionurl?:string|null, action?:string|null, actiondata?:array<string,mixed>, businessmessage?:string}
	 */
	public function syncFlow($flowId, $call_id = null)
	{
		global $langs;

		// Reception disabled in EInvoicing: a retry of a pending flow or an "import again" imports nothing either. The
		// flow stays pending, and is imported once the reception is enabled again (see syncFlows()).
		if (einvoicingReceptionDisabled()) {
			$langs->loadLangs(array('qontosync@qontosync', 'qontoeinvoicing@qontosync'));
			return array('res' => -1, 'message' => $langs->trans('QontoPDPReceptionDisabled'));
		}

		// EInvoicing calls syncFlow() on its own to retry a pending flow (sync_pending_list.php) or to import a
		// stored flow again (Document::reimport()): under the lock of syncFlows(), so that neither a run nor a
		// second reimport of the same document imports the same flow meanwhile (two reimports at the same time
		// left the lines of the draft several times). Refused at once if another call holds it.
		// TODO EINVOICING-1.5 (Dolibarr/dolibarr-community-modules issue #1285, PR #1286) - see syncFlows().
		$lock = $this->acquireQontoSyncLock();
		if ($lock === false) {
			$langs->loadLangs(array('qontosync@qontosync', 'qontoeinvoicing@qontosync'));
			return array('res' => -1, 'message' => $langs->trans('QontoPDPSyncAlreadyRunning'));
		}

		try {
			return $this->importFlow($flowId, $call_id);
		} finally {
			if ($lock === true) {
				$this->releaseQontoSyncLock();
			}
		}
	}

	/**
	 * Body of syncFlow(), run under the synchronization lock (taken by syncFlow() or by syncFlows()).
	 *
	 * @param string 		$flowId        	Flow id: UUID of the Qonto supplier invoice
	 * @param string|null 	$call_id  		Call ID for logging purposes
	 * @return array{res:int<-1,1>, message:string, postponeflow?:int, actioncode?:string|null, actionurl?:string|null, action?:string|null, actiondata?:array<string,mixed>, businessmessage?:string}
	 */
	private function importFlow($flowId, $call_id = null)
	{
		global $conf, $user, $langs;

		$langs->loadLangs(array('qontosync@qontosync', 'qontoeinvoicing@qontosync', 'einvoicing@einvoicing'));

		if (!class_exists('Document')) dol_include_once('/einvoicing/class/document.class.php', 'Document');
		if (!class_exists('FactureFournisseur')) require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';

		if (empty(self::$EINVOICING_LAST_IMPORT_KEY)) {
			self::$EINVOICING_LAST_IMPORT_KEY = dol_print_date(dol_now(), 'dayhourlog');
		}

		// Ensure einvoicing temp directory is configured
		if (empty($conf->einvoicing)) {
			$conf->einvoicing = new stdClass();
		}
		if (empty($conf->einvoicing->dir_temp)) {
			$conf->einvoicing->dir_temp = DOL_DATA_ROOT . '/einvoicing/temp';
		}

		$flowId = trim((string) $flowId);

		// syncFlows() checks the configuration first, the retry of a pending flow and "import again" come here directly
		if (!$this->getApi()->isConfigured()) {
			return array('res' => -1, 'message' => $langs->trans('QontoPDPConfigMissing'));
		}

		// 1. Metadata of the invoice
		$response = $this->callApi('v2/supplier_invoices/' . rawurlencode($flowId), 'GET', false, array(), 'get_flow_for_supplier_invoice');
		if ($response['status_code'] != 200 || !is_array($response['response']) || !is_array($response['response']['supplier_invoice'] ?? null)) {
			return array('res' => -1, 'message' => "ERROR_FLOW_METADATA Failed to retrieve the Qonto supplier invoice for flowId: " . dol_escape_htmltag($flowId) . ' (HTTP ' . ((int) $response['status_code']) . (empty($response['errorMessage']) ? '' : ' - ' . dol_escape_htmltag((string) $response['errorMessage'])) . ')');
		}
		$qontoInvoice = $response['response']['supplier_invoice'];

		if (($qontoInvoice['status'] ?? '') === 'discarded') {
			return array('res' => 0, 'message' => "Qonto supplier invoice " . $flowId . " is discarded");
		}

		$providershort = $this->getProviderCode();

		$document = new Document($this->db);
		$document->date_creation        = dol_now();
		$document->fk_user_creat        = $user->id;
		$document->call_id              = $call_id;		// Call id for unitary fetch
		$document->flow_id              = $flowId;
		$document->tracking_idref       = !empty($qontoInvoice['invoice_number']) ? (string) $qontoInvoice['invoice_number'] : ($providershort . ' ' . $flowId);
		$document->flow_type            = 'SupplierInvoice';
		$document->flow_direction       = 'In';
		$document->flow_syntax          = null;
		$document->flow_profile         = null;
		$document->processing_rule      = null;
		$document->ack_status           = 'Ok';
		$document->ack_reason_code      = null;
		$document->ack_info             = null;
		$document->document_body        = null;
		$document->fk_element_id        = null;
		$document->fk_element_type      = 'invoice_supplier';
		$createdTs = $this->updatedAtTimestamp($qontoInvoice['created_at'] ?? '');
		$updatedTs = $this->updatedAtTimestamp($qontoInvoice['updated_at'] ?? '');
		$document->submittedat          = $createdTs > 0 ? $createdTs : dol_now();
		$document->updatedat            = $updatedTs > 0 ? $updatedTs : null;
		$document->provider             = $providershort ?: null;
		$document->entity               = $conf->entity;
		$document->flow_uiid            = null;

		if (getDolGlobalString('EINVOICING_DEBUG_MODE')) {
			// callApi() returns the answer decoded: store it as the JSON text the column holds for the other providers
			$document->response_for_debug = $this->makeStorableDebugPayload(
				is_array($response['response']) ? (string) json_encode($response['response'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : (string) $response['response']
			);
		}

		$returnRes = 1;
		$returnMessage = '';

		// 2. Download the document(s) and create the supplier invoice
		$import = $this->importQontoInvoice($qontoInvoice, $flowId);
		if ($import['res'] < 0) {
			return $import;
		}

		$res = $import['result'];

		$supplierInvoiceObj = new FactureFournisseur($this->db);
		$supplierInvoiceObj->fetch($res['res']);
		$document->fk_element_id = !empty($supplierInvoiceObj->id) ? $supplierInvoiceObj->id : 0;
		$document->tracking_idref = !empty($supplierInvoiceObj->ref) ? $supplierInvoiceObj->ref : 'Error'; // Should always be found here
		$document->flow_syntax = $import['protocol_name'];

		// The XML kept on the document is what EInvoicing reads back later without calling the platform (bank account of
		// the payee offered on the invoice card, identity of the vendor, consistency check on validation). EInvoicing
		// reads no UBL: for a UBL invoice, the CII converted from it is kept instead (as fetchFlowData() gives it for
		// the Converted document). A failure here must not prevent the flow from being stored.
		$xmlToKeep = (string) ($res['xml_data'] ?? '');
		if ($import['protocol_name'] === 'UBL' && $xmlToKeep !== '') {
			if (!class_exists('QontoUBLToCIIConverter')) dol_include_once('/qontosync/class/einvoicing/QontoUBLToCIIConverter.class.php', 'QontoUBLToCIIConverter');
			$converter = new QontoUBLToCIIConverter($this->db);
			$cii = $converter->convert($xmlToKeep);
			if ($cii === null) {
				dol_syslog(__METHOD__ . " UBL to CII conversion failed for flowId " . qontosyncLogValue($flowId, 36) . ", no XML kept on the document: " . qontosyncLogValue((string) $converter->error, 200), LOG_WARNING, 0, "_einvoicing");
			}
			$xmlToKeep = (string) $cii;
		}
		try {
			$cleanedXmlData = Document::cleanXmlData($xmlToKeep);
			if (!empty($cleanedXmlData) && Document::checkXmlDataMaxSize($cleanedXmlData)) {
				$document->xml_data = $cleanedXmlData;
			}
		} catch (\Throwable $e) {
			dol_syslog(__METHOD__ . " XML data of flowId " . qontosyncLogValue($flowId, 36) . " not stored on the document: " . qontosyncLogValue($e->getMessage(), 200), LOG_WARNING, 0, "_einvoicing");
		}

		// Only when this call is what brought the invoice in: a flow read again must not write a second import event.
		if (!empty($res['created']) && !empty($supplierInvoiceObj->id)) {
			$this->addSupplierInvoiceImportEvent($supplierInvoiceObj, $document);
		}

		$returnRes = 1;		// If invoice did already exists, we process one more line from list of flows, so we must return 1, even if nothing was done.
		$returnMessage = "Supplier invoice " . dol_escape_htmltag((string) $supplierInvoiceObj->ref) . " created or already existing for flowId: " . dol_escape_htmltag($flowId) . ". " . self::safeMessageHtml($res['message'] ?? '');

		$resCreate = $document->create($user);
		if ($resCreate < 0) {
			return array('res' => -1, 'message' => "Failed to store flow data for flowId: " . $flowId . ". Errors: " . implode(", ", $document->errors));
		}

		// Refused in the Qonto app before its import: record that refusal, so EInvoicing abandons the invoice
		// like one refused from Dolibarr. After $document->create(): EInvoicing only treats a supplier invoice
		// as an e-invoice once its document row exists.
		if (($qontoInvoice['status'] ?? '') === 'rejected' && !empty($supplierInvoiceObj->id)) {
			$returnMessage .= ' ' . $this->recordRefusedOnQonto($supplierInvoiceObj, $flowId, (string) ($qontoInvoice['declined_note'] ?? ''));
		}

		return array('res' => $returnRes, 'message' => $returnMessage);
	}

	/**
	 * Record the refusal of a supplier invoice made in the Qonto app before its import.
	 *
	 * Qonto has already sent the refusal (210) to the vendor: the status is stored as sent and accepted ('Ok'),
	 * which makes EInvoicing abandon the invoice (SupplierInvoiceHelper::abandonRefusedSupplierInvoice(): validated
	 * if draft, then canceled with the close code 'pdp_refused', kept out of the accountancy transfer). The
	 * Qonto API gives no AFNOR reason code, only the note of the refusal, kept as the validation message.
	 * Recorded once: nothing is done when a refusal is already recorded for the invoice.
	 *
	 * @param  FactureFournisseur $supplierInvoice Imported supplier invoice
	 * @param  string             $flowId          UUID of the Qonto supplier invoice
	 * @param  string             $declinedNote    Note of the refusal on Qonto
	 * @return string                              Technical message for the synchronization report
	 */
	private function recordRefusedOnQonto($supplierInvoice, $flowId, $declinedNote)
	{
		global $langs;

		$einvoicing = new EInvoicing($this->db);
		if ($einvoicing->hasSentStatusMessage($supplierInvoice->id, $supplierInvoice->element, EInvoicing::STATUS_REFUSED)) {
			return '';
		}

		$note = $langs->transnoentitiesnoconv('QontoPDPRefusedOnQonto') . (trim($declinedNote) !== '' ? ': ' . trim($declinedNote) : '');

		$rowid = $einvoicing->storeStatusMessage($supplierInvoice->id, $supplierInvoice->element, EInvoicing::STATUS_REFUSED, '', 'out', $flowId, '', '', null, '');
		if ($rowid <= 0) {
			dol_syslog(__METHOD__ . " Failed to record the refusal on Qonto of supplier invoice " . $supplierInvoice->id, LOG_WARNING);
			return "Refused on Qonto, but the refusal could not be recorded.";
		}
		$einvoicing->updateStatusMessageValidation($rowid, '', 'Ok', $note);

		$statusLabel = $einvoicing->getStatusLabel(EInvoicing::STATUS_REFUSED);
		if ($this->addEvent('STATUS', "EINVOICING - " . $statusLabel . " (Qonto)", "EINVOICING - " . $note, $supplierInvoice) < 0) {
			dol_syslog(__METHOD__ . " Failed to log event for supplier invoice " . $supplierInvoice->id, LOG_WARNING);
		}

		// The abandon is best-effort on the EInvoicing side (a failed validation leaves the draft): say what happened.
		$check = new FactureFournisseur($this->db);
		if ($check->fetch($supplierInvoice->id) > 0 && (int) $check->status === FactureFournisseur::STATUS_ABANDONED) {
			return "Refused on Qonto: supplier invoice " . $check->ref . " abandoned.";
		}

		return "Refused on Qonto: the refusal is recorded, but supplier invoice " . $supplierInvoice->ref . " could not be abandoned (see the log), abandon it by hand.";
	}

	/**
	 * Download the attachments of a Qonto supplier invoice (Factur-X PDF, or CII/UBL XML with a readable PDF)
	 * and import them as a supplier invoice through the exchange protocol of EInvoicing.
	 *
	 * @param  array  $qontoInvoice Qonto supplier invoice
	 * @param  string $uuid         Qonto supplier invoice UUID
	 * @return array                On success array('res'=>1, 'result'=>array returned by the protocol, 'protocol_name'=>string), else the array of syncFlow() with res -1
	 */
	private function importQontoInvoice(array $qontoInvoice, $uuid)
	{
		global $langs;

		$attachmentId = !empty($qontoInvoice['attachment_id'])
			? trim((string) $qontoInvoice['attachment_id'])
			: (!empty($qontoInvoice['display_attachment_id']) ? trim((string) $qontoInvoice['display_attachment_id']) : '');
		$displayAttachmentId = !empty($qontoInvoice['display_attachment_id']) ? trim((string) $qontoInvoice['display_attachment_id']) : '';

		if ($attachmentId === '') {
			return $this->documentUnavailableFailure($langs->transnoentitiesnoconv('QontoPDPNoAttachment'), $uuid);
		}

		// 1. Main e-invoice file (Factur-X PDF or CII/UBL XML)
		$download = $this->downloadQontoAttachment($attachmentId);
		$fileContent = $download['content'];
		if ($fileContent === null) {
			return $this->documentUnavailableFailure($download['error'], $uuid);	// Names the attachment and the cause
		}

		$mainIsPdf = (strncmp(ltrim($fileContent), '%PDF-', 5) === 0);

		if ($mainIsPdf) {
			// Case A: the primary attachment is a PDF (typically Factur-X). Import it directly first, to avoid
			// downloading display_attachment_id unnecessarily.
			$primary = $this->importFromContent($fileContent, $uuid, null);
			if ($primary['res'] > 0) {
				return $primary;
			}

			// Lazy fallback: only when the primary PDF was not a valid Factur-X (and nothing is waiting on a business action).
			if ($displayAttachmentId !== '' && $displayAttachmentId !== $attachmentId && !empty($primary['formatissue'])) {
				$second = $this->downloadQontoAttachment($displayAttachmentId)['content'];
				if ($second !== null) {
					if (strncmp(ltrim($second), '%PDF-', 5) !== 0) {
						// attachment_id was the plain PDF and display_attachment_id is the XML
						$fallback = $this->importFromContent($second, $uuid, $fileContent);
						if ($fallback['res'] > 0) {
							return $fallback;
						}
					} else {
						// Both are PDFs: try the second PDF in case it is the Factur-X container
						$fallback = $this->importFromContent($second, $uuid, null);
						if ($fallback['res'] > 0) {
							return $fallback;
						}
					}
				}
			}

			// Restore the error of the primary attachment
			return $primary;
		}

		// Case B: the primary attachment is XML (CII or UBL). Skip display_attachment_id if the XML already
		// embeds its own readable PDF in base64 (BT-125).
		$hasEmbeddedPdf = (
			stripos($fileContent, 'EmbeddedDocumentBinaryObject') !== false
			|| stripos($fileContent, 'AttachmentBinaryObject') !== false
		) && stripos($fileContent, 'application/pdf') !== false;

		$readableViewContent = null;
		if (!$hasEmbeddedPdf && $displayAttachmentId !== '' && $displayAttachmentId !== $attachmentId) {
			$downloadedReadable = $this->downloadQontoAttachment($displayAttachmentId)['content'];
			if ($downloadedReadable !== null && strncmp(ltrim($downloadedReadable), '%PDF-', 5) === 0) {
				$readableViewContent = $downloadedReadable;
			}
		}

		return $this->importFromContent($fileContent, $uuid, $readableViewContent);
	}

	/**
	 * Import a supplier invoice from raw file content (Factur-X PDF, CII or UBL XML) through the protocol of EInvoicing.
	 *
	 * @param  string      $fileContent         Raw PDF (Factur-X) or XML content
	 * @param  string      $uuid                Qonto supplier invoice UUID (flow id)
	 * @param  string|null $readableViewContent Readable PDF when $fileContent is pure XML
	 * @return array        On success array('res'=>1, 'result'=>array of the protocol, 'protocol_name'=>string). On failure array('res'=>-1, 'message'=>..., optional actioncode/action/actionurl/actiondata/businessmessage/postponeflow, 'formatissue'=>true when the document itself is not readable)
	 */
	private function importFromContent($fileContent, $uuid, $readableViewContent = null)
	{
		global $langs;

		try {
			if (strncmp($fileContent, "\xEF\xBB\xBF", 3) === 0) {
				$fileContent = substr($fileContent, 3);
			}

			// Detect protocol (FACTURX, CII or UBL) from raw content
			$protocol = null;
			$protocolName = '';
			$protocolInfo = ProtocolManager::getProtocolFromContent($fileContent);
			$detected = (string) ($protocolInfo['detected_protocol_name'] ?? '');
			if (!empty($protocolInfo['success']) && is_object($protocolInfo['protocol_object'])) {
				$protocol = $protocolInfo['protocol_object'];
				$protocolName = $detected;
			} elseif (
				$detected === 'UBL'
				|| strpos($fileContent, 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2') !== false
				|| strpos($fileContent, 'urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2') !== false
			) {
				// EInvoicing has no UBL reader: QontoSync ships one.
				if (!class_exists('QontoUBLProtocol')) {
					dol_include_once('/qontosync/class/einvoicing/QontoUBLProtocol.class.php', 'QontoUBLProtocol');
				}
				if (class_exists('QontoUBLProtocol')) {
					$protocol = new QontoUBLProtocol($this->db);
					$protocolName = 'UBL';
				}
			}

			if (!is_object($protocol)) {
				if (($protocolInfo['error_code'] ?? 0) === ProtocolManager::EXCEPTION_UNSUPPORTED_FORMAT && $detected !== '') {
					$message = $langs->trans('QontoPDPUnsupportedProtocol', $detected);
				} else {
					$message = $langs->trans('QontoPDPUnknownFormat');
				}
				return $this->unsupportedFormatFailure($message, $uuid);
			}

			// Delegate thirdparty sync/creation, supplier invoice creation, line mapping, and GED attachments to EInvoicing
			$res = $protocol->createSupplierInvoiceFromSource($fileContent, $readableViewContent, $uuid);
		} catch (\Throwable $e) {
			$rawMsg = $e->getMessage();
			dol_syslog(__METHOD__ . ': Exception during the import of Qonto invoice ' . qontosyncLogValue((string) $uuid, 36) . ': ' . qontosyncLogValue($rawMsg, 200) . ' in ' . $e->getFile() . ':' . $e->getLine(), LOG_ERR);
			if (stripos($rawMsg, 'No invoice attachment found in the PDF') !== false || stripos(get_class($e), 'NoPdfAttachment') !== false) {
				return $this->unsupportedFormatFailure($langs->trans('QontoPDPPdfNotFacturX'), $uuid);
			}
			return array('res' => -1, 'message' => dol_escape_htmltag($rawMsg) . ' (' . dol_escape_htmltag(basename($e->getFile())) . ':' . $e->getLine() . ')');
		}

		if (!is_array($res) || !isset($res['res']) || (int) $res['res'] < 0) {
			$retarray = array(
				'res' => -1,
				'message' => "Failed to create supplier invoice from E-invoice document for flowId: " . dol_escape_htmltag((string) $uuid) . ". " . (is_array($res) ? self::safeMessageHtml($res['message'] ?? '') : '')
			);
			if (is_array($res)) {
				$retarray['actioncode'] = $res['actioncode'] ?? null;
				$retarray['actionurl'] = $res['actionurl'] ?? null;
				$retarray['action'] = $res['action'] ?? null;
				if (isset($res['actiondata'])) {
					$retarray['actiondata'] = $res['actiondata'];
				}
				if (isset($res['allactiondata'])) {
					$retarray['allactiondata'] = $res['allactiondata'];
				}
				if (!empty($res['postponeflow'])) {
					$retarray['postponeflow'] = (int) $res['postponeflow'];
				}
				if (!empty($res['businessmessage'])) {
					$retarray['businessmessage'] = (string) $res['businessmessage'];
				}
			}
			return $retarray;
		}

		return array('res' => 1, 'result' => $res, 'protocol_name' => $protocolName);
	}

	/**
	 * Failure to get the document of a Qonto invoice (no attachment yet, download failed). Nothing was stored
	 * for the flow, so it carries 'postponeflow' like an unreadable document (same as the other providers when the
	 * access point serves no document). What runSyncFlows() does with it: by default each run stops on the flow
	 * until Qonto serves the document; with EINVOICING_ENABLE_POSTPONE_FLOWS the run skips it, and a later run
	 * imports it only if its window still lists the flow (see the 'postponeflow' branch of runSyncFlows()).
	 *
	 * @param  string $message Technical message
	 * @param  string $uuid    Qonto supplier invoice UUID
	 * @return array           Failure array of syncFlow()
	 */
	private function documentUnavailableFailure($message, $uuid)
	{
		global $langs;

		return array(
			'res' => -1,
			'postponeflow' => 1,
			'message' => 'ERROR_FLOW_GETDOC ' . $message . ' (flowId: ' . $uuid . ')',
			'actioncode' => 'QONTO_DOCUMENT_UNAVAILABLE',
			'actionurl' => '',
			'action' => $langs->trans('QontoPDPDocumentUnavailableAction'),
			'businessmessage' => $langs->trans('QontoPDPDocumentUnavailable', $uuid),
			'actiondata' => array()
		);
	}

	/**
	 * Failure of a document nothing here can read. Nothing was stored for the flow, so it carries 'postponeflow':
	 * runSyncFlows() treats it like documentUnavailableFailure() (each run stops on the flow by default; with
	 * EINVOICING_ENABLE_POSTPONE_FLOWS it is skipped, and imported later only if a window still lists it).
	 *
	 * @param  string $message Technical message
	 * @param  string $uuid    Qonto supplier invoice UUID
	 * @return array           Failure array of syncFlow(), with 'formatissue' => true
	 */
	private function unsupportedFormatFailure($message, $uuid)
	{
		global $langs;

		return array(
			'res' => -1,
			'postponeflow' => 1,
			'formatissue' => true,
			'message' => 'ERROR_FLOW_NOT_SUPPORTED_PROTOCOL ' . $message . ' (flowId: ' . $uuid . ')',
			'actioncode' => 'CONVERSION_FORMAT_NOT_SUPPORTED',
			'actionurl' => '',
			'action' => $langs->trans('QontoPDPFormatNotSupportedAction'),
			'businessmessage' => $langs->trans('QontoPDPFormatNotSupported', $uuid),
			'actiondata' => array()
		);
	}
}
