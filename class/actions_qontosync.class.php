<?php
/*
 * QontoSync dolibarr module
 * @file       class/actions_qontosync.class.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

/**
 * Class ActionsQontosync
 *
 * Hooks of the QontoSync module: declare Qonto as a PDP / Access Point provider of the community module EInvoicing
 * (hook context 'einvoicingproviders'), and show the linked Qonto bank account on the bank account card
 * (hook context 'bankcard').
 */
class ActionsQontosync
{
	/**
	 * Lowest version of EInvoicing the Qonto provider runs on (it relies on methods and classes of that version:
	 * EInvoicingSyncPending, makeStorableDebugPayload(), clearIncomingDiagnosticFiles(), addSupplierInvoiceImportEvent()...).
	 *
	 * @const string
	 */
	const EINVOICING_MIN_VERSION = '1.4.0';

	/** @var bool|null Result of the EInvoicing version check, computed once per request */
	private static $einvoicingCompatible = null;

	/** @var DoliDB Database handler */
	public $db;
	/** @var string Error message */
	public $error = '';
	/** @var string[] Error messages */
	public $errors = [];
	/** @var array<string,mixed> Values returned to the hook manager (merged into $hookmanager->resArray) */
	public $results = [];
	/** @var string String returned to the hook manager */
	public $resprints = '';

	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Declare the PDP providers brought by this module to the EInvoicing module.
	 *
	 * Runs on every instantiation of PDPProviderManager (cron included): no query, no API call here.
	 * Qonto is not declared on a version of EInvoicing older than EINVOICING_MIN_VERSION: the synchronization
	 * would stop on a fatal error (undefined method or class).
	 *
	 * @param  array       $parameters  Parameters, holds 'providersList' (the providers already declared)
	 * @param  object|null $object      Not used
	 * @param  string      $action      Current action
	 * @param  HookManager $hookmanager Hook manager
	 * @return int                      0 to let the other hooks run
	 */
	public function addPDPProviders($parameters, &$object, &$action, $hookmanager)
	{
		global $langs;

		$this->results = [];
		if (!self::isEInvoicingCompatible()) {
			return 0;
		}

		$langs->load('qontoeinvoicing@qontosync');

		$this->results = [
			'QONTO' => [
				'class'                  => 'QontoPDPProvider',
				'classpath'              => '/qontosync/class/einvoicing/',
				'position'               => 30,
				'provider_countries'     => ['FR'],
				'provider_name'          => 'Qonto',
				'description'            => $langs->transnoentitiesnoconv('QontoPDPDescription'),
				'is_enabled'             => 1,
				'prod_account_admin_url' => 'https://app.qonto.com',
				'test_account_admin_url' => null,
			],
		];

		return 0;
	}

	/**
	 * Bank account card (context 'bankcard'): button "Update from Qonto" for a bank account linked to Qonto, shown to
	 * the users allowed to set up bank accounts. Its actions are the ones of ajax/bankaccount.ctrl.php.
	 *
	 * @param  array       $parameters  Hook parameters
	 * @param  object|null $object      Bank account of the card (Account)
	 * @param  string      $action      Current action
	 * @param  HookManager $hookmanager Hook manager
	 * @return int                      0 to keep the buttons of the card
	 */
	public function addMoreActionsButtons($parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $user;

		$this->resprints = '';
		if (!($object instanceof Account) || (int) $object->id <= 0
			|| !$user->hasRight('banque', 'configurer') || (string) ($object->array_options['options_qonto_account_id'] ?? '') === '') {
			return 0;
		}

		if (!function_exists('qontosyncVersionedAssets')) dol_include_once('/qontosync/lib/qontosync.lib.php');
		$langs->load('qontosync@qontosync');
		// card.php prints nothing of ->resPrint for this hook: the button is printed directly, as Dolibarr's own hooks do
		include dol_buildpath('/qontosync/tpl/bankaccount_card.tpl.php');

		return 0;
	}

	/**
	 * Bank account card (context 'bankcard'): add the "QontoSync" row to the table of the card, in view mode, for a
	 * bank account linked to Qonto. The row is read-only: a badge, with the ID of the linked Qonto bank account as
	 * tooltip, read from the extrafield qonto_account_id (no API call). The link is chosen in the setup of the module.
	 *
	 * @param  array       $parameters  Hook parameters
	 * @param  object|null $object      Bank account of the card (Account)
	 * @param  string      $action      Current action
	 * @param  HookManager $hookmanager Hook manager
	 * @return int                      0 to let the extrafields be shown
	 */
	public function formObjectOptions($parameters, &$object, &$action, $hookmanager)
	{
		global $langs;

		$this->resprints = '';
		// The hook also runs in the create and edit forms of the card: the row is only shown in view mode
		if (in_array($action, array('create', 'add', 'edit', 'update'), true)
			|| !($object instanceof Account) || (int) $object->id <= 0) {
			return 0;
		}
		$current = (string) ($object->array_options['options_qonto_account_id'] ?? '');
		if ($current === '') {
			return 0;
		}

		$langs->load('qontosync@qontosync');
		$label = $langs->trans('QontoAccountName');
		$badge = dolGetBadge($label, dol_escape_htmltag($label), 'status4', '', '', array('attr' => array('class' => 'classfortooltip', 'title' => $current)));
		// Row titled with the name of the module, the badge says what the bank account is
		$this->resprints = '<tr><td>' . dol_escape_htmltag($langs->trans('QontoSync')) . '</td><td>' . $badge . '</td></tr>';

		return 0;
	}

	/**
	 * Tell whether the installed EInvoicing is recent enough for the Qonto provider.
	 *
	 * The version is read from the VERSION file of EInvoicing, as its own module descriptor does. A missing or
	 * unreadable file (a deployment may drop it) cannot be judged and is not blocking.
	 *
	 * @return bool True if the version is EINVOICING_MIN_VERSION or above, or unknown
	 */
	private static function isEInvoicingCompatible(): bool
	{
		if (self::$einvoicingCompatible !== null) {
			return self::$einvoicingCompatible;
		}

		self::$einvoicingCompatible = true;

		$versionFile = dol_buildpath('/einvoicing/VERSION', 0);
		$content = (is_string($versionFile) && is_readable($versionFile)) ? trim((string) file_get_contents($versionFile)) : '';
		if (!preg_match('/^[0-9]+(\.[0-9]+)*/', $content, $matches)) {
			dol_syslog(__METHOD__ . ': EInvoicing version unknown, Qonto provider declared without check', LOG_DEBUG);
			return self::$einvoicingCompatible;
		}

		if (version_compare($matches[0], self::EINVOICING_MIN_VERSION, '<')) {
			self::$einvoicingCompatible = false;
			dol_syslog(__METHOD__ . ': EInvoicing ' . $matches[0] . ' is older than ' . self::EINVOICING_MIN_VERSION . ', the Qonto provider is not declared. Upgrade EInvoicing.', LOG_WARNING);
		}

		return self::$einvoicingCompatible;
	}
}
