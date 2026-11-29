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
 * Hooks of the QontoSync module. The only one declares Qonto as a PDP / Access Point provider
 * of the community module EInvoicing (hook context 'einvoicingproviders').
 */
class ActionsQontosync
{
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
}
