<?php
/*
 * QontoSync dolibarr module 
 * @file       class/qontoupdater.class.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

if (!trait_exists('QontoAccountTrait')) dol_include_once('/qontosync/class/qontoaccount.trait.php');

/**
 * SECURITY WARNING - SQL INJECTIONS
 * As this module relies on standard Dolibarr $db abstraction (no prepared statements),
 * ANY dynamic variable injected in SQL strings MUST strictly follow these rules:
 * - Numerical IDs MUST be casted to integer: (int)$id
 * - Strings MUST be escaped: $this->db->escape($string)
 * - Arrays/Lists MUST be validated before implode()
 */

class QontoUpdater
{
	use QontoAccountTrait;

    /** @var DoliDB */
    private $db;
	/** @var QontoApi|null */
	private $api;
	/** @var string */
	public $error = '';
	/** @var array */
	public $errors = array();

	/**
	 * Document types accepted by update()
	 *
	 * - module:       Dolibarr module required (isModEnabled())
	 * - table:        table locked with SELECT ... FOR UPDATE
	 * - element:      element passed to getEntity() (null: the lock is scoped on the bank account instead)
	 * - sign:         sign turning the signed Qonto amount into the imputed amount (-1 for outgoing documents)
	 * - single:       true if one Qonto transaction can only be linked to one document of this type
	 * - payment_str:  bank line type passed to addPaymentToBank()
	 * - label_prefix: prefix of the bank line label
	 * - link_field:   payment property holding the document ID, for payment classes that ignore the keys of ->amounts
	 */
	private const DOC_TYPES = array(
		'bank'    => array('module' => 'banque',        'table' => 'bank',           'element' => null,            'sign' => 1,  'single' => true),
		'cinv'    => array('module' => 'facture',       'table' => 'facture',        'element' => 'facture',       'sign' => 1,  'single' => false, 'payment_str' => 'payment',               'label_prefix' => '',                  'link_field' => null),
		'sinv'    => array('module' => 'fournisseur',   'table' => 'facture_fourn',  'element' => 'facture_fourn', 'sign' => -1, 'single' => false, 'payment_str' => 'payment_supplier',      'label_prefix' => '',                  'link_field' => null),
		'vat'     => array('module' => 'tax',           'table' => 'tva',            'element' => 'tva',           'sign' => -1, 'single' => true,  'payment_str' => 'payment_vat',           'label_prefix' => '(VATPayment) ',     'link_field' => 'chid'),
		'social'  => array('module' => 'tax',           'table' => 'chargesociales', 'element' => 'tax',           'sign' => -1, 'single' => true,  'payment_str' => 'payment_sc',            'label_prefix' => '(SocialPayment) ',  'link_field' => 'chid'),
		'salary'  => array('module' => 'salaries',      'table' => 'salary',         'element' => 'salary',        'sign' => -1, 'single' => true,  'payment_str' => 'payment_salary',        'label_prefix' => '(SalaryPayment) ',  'link_field' => null),
		'expense' => array('module' => 'expensereport', 'table' => 'expensereport',  'element' => 'expensereport', 'sign' => -1, 'single' => true,  'payment_str' => 'payment_expensereport', 'label_prefix' => '(ExpensePayment) ', 'link_field' => 'fk_expensereport'),
	);

	/**
	 * Sign turning a signed Qonto amount (negative for debits) into the amount imputed on a document of the given type
	 *
	 * @param string $type Document type (key of DOC_TYPES)
	 * @return int 1 or -1, 0 if the type is unknown
	 */
	public static function docSign(string $type): int
	{
		return self::DOC_TYPES[$type]['sign'] ?? 0;
	}

    /**
     * Constructor
     *
     * @param DoliDB             $db          Database handler
     * @param Account|int|null   $accountOrId Account object or ID
     * @param QontoApi|null      $api         QontoApi handler
     */
    public function __construct(DoliDB $db, $accountOrId = null, ?QontoApi $api = null) {
		$this->db	= $db;
		$this->api	= $api;
		if ($accountOrId !== null) $this->initAccount($accountOrId);
    }

	/**
	 * Build the bank statement reference of a Qonto transaction (QONTOSYNC_STATEMENT_FORMAT, max 50 chars)
	 *
	 * @param int $settled_at Settlement timestamp of the transaction
	 * @return string Statement reference
	 */
	private function statementRef(int $settled_at): string
	{
		$format = getDolGlobalString('QONTOSYNC_STATEMENT_FORMAT') ?: '{Y}-{m}';
		$raw_ref = preg_replace_callback('/\{([^}]+)\}/', static fn(array $m): string => date($m[1], $settled_at), $format);

		return dol_substr(dol_sanitizeFileName((string) $raw_ref), 0, 50);
	}

	/**
	 * Read from a Qonto transaction what the Dolibarr payment and bank line need
	 *
	 * @param array         $qonto_trx     Qonto transaction
	 * @param QontoMatching $qontoMatching Matching helper (payment mode mapping)
	 * @return array{settled_at: int, emitted_at: int, statement: string, mode: int|string, num: string, emitter_bank: string}|null
	 *         Null if settled_at is missing or invalid. emitted_at falls back to settled_at.
	 */
	private function paymentInfo(array $qonto_trx, QontoMatching $qontoMatching): ?array
	{
		$settled_at = empty($qonto_trx['settled_at']) ? false : strtotime((string) $qonto_trx['settled_at']);
		if ($settled_at === false) {
			dol_syslog(__METHOD__ . ": Missing or invalid settled_at on Qonto transaction " . ($qonto_trx['id'] ?? ''), LOG_ERR);
			return null;
		}

		$emitted_at = empty($qonto_trx['emitted_at']) ? false : strtotime((string) $qonto_trx['emitted_at']);

		$op_type = (string) ($qonto_trx['operation_type'] ?? '');

		// Transfer/check number: check number, direct debit mandate reference, otherwise the transaction reference
		if ($op_type === 'cheque' || $op_type === 'check') {
			$num = $qonto_trx['check']['check_number'] ?? '';
		} elseif ($op_type === 'direct_debit_collection') {
			$num = $qonto_trx['direct_debit_collection']['unique_mandate_reference'] ?? '';
		} else {
			$num = $qonto_trx['reference'] ?? '';
		}

		return array(
			'settled_at'   => $settled_at,
			'emitted_at'   => $emitted_at === false ? $settled_at : $emitted_at,
			'statement'    => $this->statementRef($settled_at),
			'mode'         => $qontoMatching->getPaymentModeId($op_type, (string) ($qonto_trx['side'] ?? '')),
			// Payment and bank line number columns are varchar(50)
			'num'          => dol_substr((string) $num, 0, 50),
			// Counterparty bank, stored under the operation type key (e.g. 'transfer', 'income')
			'emitter_bank' => $op_type !== '' ? (string) ($qonto_trx[$op_type]['counterparty_bank_identifier'] ?? '') : '',
		);
	}

	/**
	 * Resolve a Qonto transaction: fast track if already fetched, otherwise fetch it from the API by its ID
	 *
	 * @param array|string $qonto_data Qonto transaction data (array) OR Qonto transaction ID (string)
	 * @return array|null Qonto transaction, null if the ID is empty or the transaction cannot be fetched
	 */
	private function resolveTransaction($qonto_data): ?array
	{
		if (is_array($qonto_data)) {
			return $qonto_data;
		}

		$qonto_id = trim($qonto_data);
		if ($qonto_id === '') {
			return null;
		}

		if ($this->api === null) {
			if (!class_exists('QontoApi')) dol_include_once('/qontosync/class/qontoapi.class.php', 'QontoApi');
			$this->api = new QontoApi();
		}

		$qonto_trx = $this->api->getTransaction($qonto_id);
		if (empty($qonto_trx)) {
			dol_syslog(__METHOD__ . ": Cannot fetch Qonto transaction details for ID: " . $qonto_id, LOG_ERR);
			return null;
		}

		return $qonto_trx;
	}

	/**
	 * Multi-Company Security (IDOR): check that a fetched document belongs to an entity visible from the current one
	 *
	 * @param CommonObject $doc     Fetched document
	 * @param string       $element Element name passed to getEntity()
	 * @return bool False if the entity is not allowed or cannot be determined
	 */
	private function isDocEntityAllowed(CommonObject $doc, string $element): bool
	{
		global $conf;

		$entity = $doc->entity ?? null;

		// Some fetch() methods (VAT, social charge, salary) do not load the entity
		if ($entity === null) {
			$resql = $this->db->query("SELECT entity FROM " . $this->db->prefix() . $doc->table_element . " WHERE rowid = " . (int) $doc->id);
			if ($resql && $obj = $this->db->fetch_object($resql)) {
				$entity = $obj->entity;
			}
		}

		if ($entity === null) {
			return false;
		}

		return $entity == $conf->entity || in_array((string) $entity, explode(',', getEntity($element)));
	}

	/**
	 * Read the Qonto ID extrafield row of a bank line (plain SELECT, no FOR UPDATE)
	 *
	 * @param int $bank_line_id Bank line ID
	 * @return object|false|null Row, null if there is no extrafield row, false on SQL error
	 */
	private function readBankLineExtrafield(int $bank_line_id): object|false|null
	{
		$resql = $this->db->query("SELECT qonto_id FROM " . $this->db->prefix() . "bank_extrafields WHERE fk_object = " . (int) $bank_line_id);
		if (!$resql) {
			dol_syslog(__METHOD__ . ": Error reading extrafield of bank line " . $bank_line_id . ": " . $this->db->lasterror(), LOG_ERR);
			return false;
		}
		$row = $this->db->fetch_object($resql);
		$this->db->free($resql);

		return $row ?: null;
	}

	/**
	 * Fetch a bank line and check that it belongs to the current bank account (isAccountAllowed() must be called first)
	 *
	 * @param int $bank_line_id Bank line ID
	 * @return AccountLine|null Bank line, null if it cannot be fetched or belongs to another account
	 */
	private function fetchOwnBankLine(int $bank_line_id): ?AccountLine
	{
		if (!class_exists('AccountLine')) require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
		$line = new AccountLine($this->db);

		if ($line->fetch($bank_line_id) <= 0) {
			dol_syslog(__METHOD__ . ": Bank line " . $bank_line_id . " doesn't exist", LOG_ERR);
			return null;
		}

		if ((int) $line->fk_account !== (int) $this->account->id) {
			dol_syslog(__METHOD__ . ": Bank line " . $bank_line_id . " belongs to bank account " . $line->fk_account . ", not to authorized bank account " . $this->account->id, LOG_ERR);
			return null;
		}

		return $line;
	}

	/**
	 * Link a Qonto transaction ID to a Dolibarr bank entry
	 *
	 * @param int $bank_line_id
	 * @param string $qonto_id
	 * @param string $ref_releve
	 * @return int 1 on success, -1 on error
	 */
	private function linkTransaction($bank_line_id, $qonto_id, $ref_releve)
	{
		global $user;

		if (empty($bank_line_id) || empty($qonto_id) || empty($ref_releve)) {
			dol_syslog(__METHOD__ . ": Error on input parameters", LOG_ERR);
			return -1;
		}
		
		$bank = $this->fetchOwnBankLine((int) $bank_line_id);
		if ($bank === null) {
			return -1;
		}
		
		if (!class_exists('ExtraFields')) require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';	
		$extrafields = new ExtraFields($this->db);
		
		$extrafields->fetch_name_optionals_label($bank->table_element);
		$bank->fetch_optionals();
		
		// Check whether the extrafield row already exists
		$row = $this->readBankLineExtrafield((int) $bank_line_id);
		if ($row === false) {
			return -1;
		}
		if (trim((string) ($row->qonto_id ?? '')) !== '') {
			dol_syslog(__METHOD__ . ": Bank line " . $bank_line_id . " is already linked.", LOG_WARNING);
			return -1;
		}

		// Assign the Qonto ID to the target extrafield
		$bank->array_options['options_qonto_id'] = $qonto_id;
	
		// Update existing row or insert new row (never chain insertExtraFields() after an error < 0)
		$res = $row ? $bank->updateExtraField('qonto_id') : $bank->insertExtraFields();
		if ($res < 0) {
			dol_syslog(__METHOD__ . ": Error saving the bank line extrafield (" . $this->db->lasterrno() . "): ".$bank->error, LOG_ERR);
			return -1;
		}
		
		// Update the bank line with the statement reference
		$bank->num_releve = $ref_releve;
		$res = $bank->update_conciliation($user, null, 1);
		if ($res < 0) {
			dol_syslog(__METHOD__ . ": Error updating the bank line statement: ".$bank->error, LOG_ERR);
			return -1;
		}
	
		return 1;
	}
	
	/**
	 * Unlink a Qonto transaction ID from a Dolibarr bank entry
	 *
	 * @param int $bank_line_id
	 * @return int 1 on success, -1 on error
	 */
	public function unlinkTransaction($bank_line_id): int
	{
		if (empty($bank_line_id)) {
			dol_syslog(__METHOD__ . ": Error on input parameters", LOG_ERR);
			return -1;
		}
		
		// Multi-tenant Security (Anti-IDOR)
		if (!$this->isAccountAllowed() || $this->fetchOwnBankLine((int) $bank_line_id) === null) {
			return -1;
		}

		$this->db->begin();

		// Try to update the specific extrafield
		// Direct SQL to force NULL and bypass Dolibarr's ORM empty string conversion which breaks UNIQUE constraint
		$sql = "UPDATE " . $this->db->prefix() . "bank_extrafields SET qonto_id = NULL WHERE fk_object = " . (int) $bank_line_id;
		$resql = $this->db->query($sql);
		
		if (!$resql) {
			$this->db->rollback();
			dol_syslog(__METHOD__ . ": Error updating the bank line extrafield: " . $this->db->lasterror(), LOG_ERR);
			return -1;
		}
		
		// Direct SQL to reset reconciliation and force num_releve = NULL
		// Bypasses AccountLine::update_conciliation() which enforces BANK_STATEMENT_REGEX_RULE even when unconciliating ($conciliated = 0)
		$sql_bank = "UPDATE " . $this->db->prefix() . "bank SET rappro = 0, num_releve = NULL WHERE rowid = " . (int) $bank_line_id . " AND fk_account = " . (int) $this->account->id;
		$resql_bank = $this->db->query($sql_bank);
		
		if (!$resql_bank) {
			$this->db->rollback();
			dol_syslog(__METHOD__ . ": Error updating the bank line statement: " . $this->db->lasterror(), LOG_ERR);
			return -1;
		}
	
		$this->db->commit();
		dol_syslog(__METHOD__ . ": bank line " . $bank_line_id . " unlinked", LOG_INFO);
		return 1;
	}
	
	/**
	 * Create a Various Payment (Opération Diverse) and link it to a Qonto transaction
	 *
	 * @param array|string $qonto_data       Qonto transaction data (array) OR Qonto transaction ID (string)
	 * @param string       $accountancy_code Accountancy code when accounting module is enabled
	 * @return int                           Payment ID (> 0) on success, -1 on error
	 */
	public function createVariousPayment($qonto_data, string $accountancy_code = '')
	{
		global $user;

		if (is_array($qonto_data)) {
			$qonto_id = trim((string) ($qonto_data['id'] ?? ''));
		} elseif (is_string($qonto_data)) {
			$qonto_id = trim($qonto_data);
		} else {
			$qonto_id = '';
		}

		if (empty($qonto_id)) {
			dol_syslog(__METHOD__ . ": Error on input parameters", LOG_ERR);
			return -1;
		}

		if (!$this->isAccountAllowed()) {
			return -1;
		}

		// Check Accounting Module is enabled, accountancy code is required
		if (isModEnabled('accounting') && empty($accountancy_code)) {
			dol_syslog(__METHOD__ . ": Accountancy code is empty", LOG_ERR);
			return -1;
		}
		
		if (!class_exists('QontoMatching')) dol_include_once('/qontosync/class/qontomatching.class.php', 'QontoMatching');
		$qontoMatching = new QontoMatching($this->db, $this->account);

		if ($qontoMatching->isLinked($qonto_id, false) !== 0) {
			dol_syslog(__METHOD__ . ": Transaction ID (".$qonto_id.") already linked.", LOG_WARNING);
			return -1;
		}

		$qonto_trx = $this->resolveTransaction($qonto_data);
		if ($qonto_trx === null) {
			return -1;
		}

		$info = $this->paymentInfo($qonto_trx, $qontoMatching);
		if ($info === null) {
			return -1;
		}

		// Prepare payment object
		if (!class_exists('PaymentVarious')) require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/paymentvarious.class.php';
		$payment = new PaymentVarious($this->db);
		
		$payment->datev			= $info['settled_at'];
		$payment->datep			= $info['emitted_at'];
		$payment->amount		= abs($qonto_trx['amount']);
		$payment->sens			= (isset($qonto_trx['side']) && $qonto_trx['side'] === 'debit') ? 0 : 1;
		$payment->fk_account	= $this->account->id;
		$payment->label			= dol_substr(($qonto_trx['label'] . (!empty($qonto_trx['reference']) ? ' - ' . $qonto_trx['reference'] : '')), 0, 255);
		$payment->num_payment	= dol_substr((!empty($qonto_trx['reference']) ? $qonto_trx['reference'] : $qonto_id), 0, 50);
		$payment->type_payment	= $info['mode'];
		$payment->accountancy_code = $accountancy_code;

		$this->db->begin();

		$res = $payment->create($user);
		if ($res <= 0) {
			$this->db->rollback();
			dol_syslog(__METHOD__ . ": Error creating various payment: " . $payment->error, LOG_ERR);
			return -1;
		}

		// Fallback version < 24
		if (empty($payment->fk_bank)) {
			$payment->fetch($res);
		}

		$link_res = $this->linkTransaction($payment->fk_bank, $qonto_id, $info['statement']);
		if ($link_res <= 0) {
			$this->db->rollback();
			dol_syslog(__METHOD__ . ": Error linking various payment to Qonto ID: " . $qonto_id, LOG_ERR);
			return -1;
		}

		$this->db->commit();
		dol_syslog(__METHOD__ . ": Various payment created and linked to Qonto ID: " . $qonto_id . " (ID: " . $payment->id . ")", LOG_INFO);
		return (int) $payment->id;
	}

    /**
	 * Unified method: Update selected entries with the Qonto transaction (Single or Multiple)
	 *
	 * @param string $type            Document type (key of DOC_TYPES)
	 * @param array  $amounts_array   Array of document ID => imputed amount
	 * @param mixed  $qonto_data      Qonto transaction data (array) OR Qonto transaction ID (string)
	 * @return int 1 on success, -1 on error
	 */
	public function update($type, $amounts_array, $qonto_data)
	{
		global $conf, $user;
		
		if (empty($type) || empty($amounts_array) || !is_array($amounts_array) || empty($qonto_data)) {
			dol_syslog(__METHOD__ . ": Error on input parameters", LOG_ERR);
			return -1;
		}

		$doc_cfg = self::DOC_TYPES[$type] ?? null;
		if ($doc_cfg === null) {
			dol_syslog(__METHOD__ . ": Unknown document type " . $type, LOG_ERR);
			return -1;
		}

		if (!$this->isAccountAllowed()) {
			return -1;
		}

		if (!isModEnabled($doc_cfg['module'])) {
			dol_syslog(__METHOD__ . ": Module " . $doc_cfg['module'] . " required by document type " . $type . " is disabled.", LOG_ERR);
			return -1;
		}

		// Security: Block multiple documents selection for 1-to-1 relation types
		if ($doc_cfg['single'] && count($amounts_array) > 1) {
			dol_syslog(__METHOD__ . ": Error, cannot link multiple documents for type " . $type, LOG_ERR);
			return -1;
		}

		$qonto_trx = $this->resolveTransaction($qonto_data);
		if ($qonto_trx === null) {
			return -1;
		}

		// Define local qonto currency amount
		$qonto_local_amount = 0.0;
		if (isModEnabled('multicurrency')) {
			$qonto_local_amount = isset($qonto_trx['local_amount']) ? (float) $qonto_trx['local_amount'] : 0.0;
		}

		// Calculate the real Qonto amount with its sign
		$qonto_amount = isset($qonto_trx['amount']) ? (float) $qonto_trx['amount'] : 0.0;
		if (empty($qonto_amount)) {
			dol_syslog(__METHOD__ . ": Error: Qonto amount is zero or empty.", LOG_ERR);
			return -1;
		}
		if (isset($qonto_trx['side']) && $qonto_trx['side'] == 'debit') {
			$qonto_amount = -$qonto_amount;
			$qonto_local_amount = -$qonto_local_amount;
		}
		
		// Amount verification
		$total_imputed = 0.0;
		foreach ($amounts_array as $doc_id => $amount) {
			// Keep the sign (+ for invoice, - for credit note)
			$total_imputed += (float) $amount;
		}
		
		// Adapt sign to the document type
		$total_imputed *= $doc_cfg['sign'];
			
		// Strict verification
		if (price2num($total_imputed, 'MT') != price2num($qonto_amount, 'MT')) {
			dol_syslog(__METHOD__ . ": Error: Total imputed (" . $total_imputed . ") != Qonto amount (" . $qonto_amount . ").", LOG_ERR);
			return -1;
		}

        if (!class_exists('QontoMatching')) dol_include_once('/qontosync/class/qontomatching.class.php', 'QontoMatching');
        $qontoMatching = new QontoMatching($this->db, $this->account);
		
		// Check if Qonto ID already exists (REALTIME check, explicitly bypass cache)
		if ($qontoMatching->isLinked($qonto_trx['id'], false) !== 0) {
			dol_syslog(__METHOD__ . ": Transaction ID (".$qonto_trx['id'].") already linked.", LOG_WARNING);
			return -1;
		}

		$info = $this->paymentInfo($qonto_trx, $qontoMatching);
		if ($info === null) {
			return -1;
		}

		// Sort target IDs in ascending numeric order to prevent deadlocks on multi-document payments
		ksort($amounts_array, SORT_NUMERIC);

		// Init SQL transaction
		$this->db->begin();

		// Lock target document row(s) as the very first SQL query after begin() (InnoDB REPEATABLE READ snapshot)
		$lock_ids = array_values(array_unique(array_map('intval', array_keys($amounts_array))));
		if (empty($lock_ids) || min($lock_ids) <= 0) {
			$this->db->rollback();
			return -1;
		}
		$lock_scope = $doc_cfg['element'] === null
			? 'fk_account = ' . (int) $this->account->id
			: 'entity IN (' . getEntity($doc_cfg['element']) . ')';
		$sql_lock = "SELECT rowid FROM " . $this->db->prefix() . $doc_cfg['table']
			. " WHERE rowid IN (" . implode(',', $lock_ids) . ")"
			. " AND " . $lock_scope
			. " ORDER BY rowid ASC FOR UPDATE";
		$resql_lock = $this->db->query($sql_lock);
		if (!$resql_lock || (int) $this->db->num_rows($resql_lock) !== count($lock_ids)) {
			dol_syslog(__METHOD__ . ": Lock error or missing document on " . $type . " (" . $this->db->lasterrno() . "): " . $this->db->lasterror(), LOG_WARNING);
			if ($resql_lock) $this->db->free($resql_lock);
			$this->db->rollback();
			return -1;
		}
		$this->db->free($resql_lock);
		
		// Init error counter
		$error = 0;

		// Third party name of the bank line, set from the first invoice
		$emitter_name = '';

        if (!class_exists('QontoRepository')) dol_include_once('/qontosync/class/qontorepository.class.php', 'QontoRepository');
        $qontoRepo = new QontoRepository($this->db, $this->account);

		$autoclose = 1;

		switch ($type) {
			case 'bank':
				// Get the unique ID of the sent bank line
				reset($amounts_array);
				$doc_id = key($amounts_array);

				// Updating details of the bank line with transaction dates
				$line = $this->fetchOwnBankLine((int) $doc_id);
				if ($line === null) {
					$error++;
					break;
				}

				// Guard against overwriting an already linked bank line before modifying dates
				// Also prevents firing Dolibarr triggers (e.g. BANKLINE_MODIFY) unnecessarily before an eventual rollback()
				$row = $this->readBankLineExtrafield((int) $doc_id);
				if ($row === false) {
					$error++;
					break;
				}
				if (trim((string) ($row->qonto_id ?? '')) !== '') {
					dol_syslog(__METHOD__ . ": Bank line " . $doc_id . " is already linked to Qonto transaction.", LOG_WARNING);
					$error++;
					break;
				}

				$line->datev = $info['settled_at'];
				$line->dateo = $info['emitted_at'];

				$update = $line->update($user);
				if ($update < 0) {
					dol_syslog(__METHOD__ . ": Error updating bank line dates: " . $line->error, LOG_ERR);
					$error++;
					break;
				}
				
				// Link directly to the existing bank line (no payment creation)
				$run = $this->linkTransaction($doc_id, $qonto_trx['id'], $info['statement']);
				if ($run < 0) {
					dol_syslog(__METHOD__ . ": Error, can not link the transaction", LOG_ERR);
					$error++;
				}
				break;

			case 'cinv':
				if (!class_exists('Facture')) require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
				$invoice = new Facture($this->db);

				if (!class_exists('Paiement')) require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
				$payment = new Paiement($this->db);

				$valid_amounts = [];
				
                $first_socid = 0;
                $payment_label_ref = '';

				// Multi-currency pre-check
				$valid_mc_amounts = [];
                $mc_remain_all_docs = 0;
                $mc_remain_by_doc = [];
				$eur_remaining = abs($qonto_amount);
				$mc_remaining = abs($qonto_local_amount);
				$doc_index = 0;
                $total_docs = 0;
                
                if (isModEnabled('multicurrency') && $qonto_local_amount != 0) {
                    foreach ($amounts_array as $doc_id => $amount) {
                        if ($invoice->fetch($doc_id) > 0) {
                            $tmp_total = (float) $invoice->multicurrency_total_ttc;
                            $tmp_paid = $qontoRepo->getMulticurrencyPaidAmount($doc_id, 'cinv');
                            $tmp_rem = price2num($tmp_total - $tmp_paid, 'MT');
                            
                            $mc_remain_by_doc[$doc_id] = $tmp_rem;
                            $mc_remain_all_docs += $tmp_rem;

							if (
								$invoice->multicurrency_code != $conf->currency && 
								!empty($qonto_trx['local_currency']) && 
								strtoupper($invoice->multicurrency_code) === strtoupper($qonto_trx['local_currency'])
							) {
                                $total_docs++;
                            }
                        }
                    }
					
					$fetched_docs = count($mc_remain_by_doc);
					if ($total_docs > 0 && $total_docs < $fetched_docs) {
						dol_syslog(__METHOD__ . ": Error, mixed currency documents detected in the same reconciliation batch.", LOG_ERR);
						$error++;
						break;
					}
                }
                
                // If transaction local amount = total remain to pay of docs (in foreign currency)
                $is_perfect_mc_match = (abs($mc_remain_all_docs - abs($qonto_local_amount)) <= 0.01);

				// Loop through amounts_array to validate and collect payment data	
				foreach ($amounts_array as $doc_id => $amount) {
					if ($invoice->fetch($doc_id) > 0) {

						// Check if the invoice is already marked as paid
						if ($invoice->paye == 1) {
							dol_syslog(__METHOD__ . ": Error, the customer invoice " . $doc_id . " is already marked as paid.", LOG_ERR);
							$error++;
							break;
						}

						// Multi-Company Security (IDOR)
						if (!$this->isDocEntityAllowed($invoice, $doc_cfg['element'])) {
							dol_syslog(__METHOD__ . ": Entity mismatch on customer invoice " . $doc_id, LOG_WARNING);
							$error++; break;
						}

					    // Retrieve thirdparty info for the first document to populate the bank line
						if ($first_socid == 0) {
							$first_socid = $invoice->socid;
							$invoice->fetch_thirdparty();
							$emitter_name = is_object($invoice->thirdparty) ? $invoice->thirdparty->name : '';

						// Strict blocking if the third party is different for the following documents
						} elseif ($first_socid != $invoice->socid) {
						    dol_syslog(__METHOD__ . ": Documents from different third parties detected.", LOG_ERR);
							$error++; break;
						}

                        // Handle Credit Notes by applying a negative sign to the payment amount
						$pay_amount = abs((float) $amount);
						if ($invoice->type == 2 || $invoice->total_ttc < 0) $pay_amount = -$pay_amount;

						$valid_amounts[$doc_id] = $pay_amount;

						// Handle multicurrency different change
						if (isModEnabled('multicurrency') && $qonto_local_amount != 0) {
							if (
								$invoice->multicurrency_code != $conf->currency && 
								!empty($qonto_trx['local_currency']) && 
								strtoupper($invoice->multicurrency_code) === strtoupper($qonto_trx['local_currency'])
							) {
								$autoclose = 0;
								$doc_index++;
								$is_last_doc = ($doc_index === $total_docs);
								$mc_remain = isset($mc_remain_by_doc[$doc_id]) ? $mc_remain_by_doc[$doc_id] : 0;
                                
								if ($is_perfect_mc_match) {
									$mc_imput = abs($mc_remain);
                                } else {
                                    // Case of pure partial payment: proportional distribution
									if ($eur_remaining > 0) {
                                        $qonto_imput_tx = abs($amount) / $eur_remaining;
                                        $mc_imput = $qonto_imput_tx * $mc_remaining;
                                    } else {
                                        $mc_imput = 0;
                                    }
                                }
                                
								$mc_imput = price2num($mc_imput, 'MT');

								if ($is_last_doc && abs(abs($amount) - $eur_remaining) <= 0.01) {
                                    $mc_imput = $mc_remaining;
                                }

                                // Safeguard: the amount of currency allocated cannot exceed the balance remaining in the overall transaction
                                if ($mc_imput > abs($mc_remaining)) {
                                    $mc_imput = abs($mc_remaining);
                                }
                                
                                // The currency used for the next loop iteration is determined
								$eur_remaining = price2num($eur_remaining - abs($amount), 'MT');
                                $mc_remaining = price2num($mc_remaining - $mc_imput, 'MT');

								// Prepare for payment
								$mc_pay_amount = $mc_imput;
								if ($invoice->type == 2 || $invoice->total_ttc < 0) $mc_pay_amount = -$mc_pay_amount;
								$valid_mc_amounts[$doc_id] = $mc_pay_amount;
							}
						}

						$payment_label_ref .= $invoice->ref . ', ';
					} else {
						$error++;
					}
				}
				break;
				
			case 'sinv':
				if (!class_exists('FactureFournisseur')) require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
				$invoice = new FactureFournisseur($this->db);

				if (!class_exists('PaiementFourn')) require_once DOL_DOCUMENT_ROOT.'/fourn/class/paiementfourn.class.php';
				$payment = new PaiementFourn($this->db);

				$valid_amounts = [];

				$first_socid = 0;
				$payment_label_ref = '';

				// Multi-currency pre-check
				$valid_mc_amounts = [];
                $mc_remain_all_docs = 0;
                $mc_remain_by_doc = [];
				$eur_remaining = abs($qonto_amount);
				$mc_remaining = abs($qonto_local_amount);
				$doc_index = 0;
                $total_docs = 0;
                
                if (isModEnabled('multicurrency') && $qonto_local_amount != 0) {
                    foreach ($amounts_array as $doc_id => $amount) {
                        if ($invoice->fetch($doc_id) > 0) {
                            $tmp_total = (float)$invoice->multicurrency_total_ttc;
                            $tmp_paid = $qontoRepo->getMulticurrencyPaidAmount($doc_id, 'sinv');
                            $tmp_rem = price2num($tmp_total - $tmp_paid, 'MT');
                            
                            $mc_remain_by_doc[$doc_id] = $tmp_rem;
                            $mc_remain_all_docs += $tmp_rem;

							if (
								$invoice->multicurrency_code != $conf->currency && 
								!empty($qonto_trx['local_currency']) && 
								strtoupper($invoice->multicurrency_code) === strtoupper($qonto_trx['local_currency'])
							) {
                                $total_docs++;
                            }
                        }
                    }
					
					$fetched_docs = count($mc_remain_by_doc);
					if ($total_docs > 0 && $total_docs < $fetched_docs) {
						dol_syslog(__METHOD__ . ": Error, mixed currency documents detected in the same reconciliation batch.", LOG_ERR);
						$error++;
						break;
					}
                }
                
                // If Qonto currency amount = remain to pay (in foreign currency) of all docs; fast imputation
                $is_perfect_mc_match = (abs($mc_remain_all_docs - abs($qonto_local_amount)) <= 0.01);

				// Loop through amounts_array to validate and collect payment data	
				foreach ($amounts_array as $doc_id => $amount) {
					if ($invoice->fetch($doc_id) > 0) {

						// Check if the invoice is already marked as paid
						if ($invoice->paye == 1) {
							dol_syslog(__METHOD__ . ": Error, the supplier invoice " . $doc_id . " is already marked as paid.", LOG_ERR);
							$error++;
							break;
						}

						// Multi-Company Security (IDOR)
						if (!$this->isDocEntityAllowed($invoice, $doc_cfg['element'])) {
							dol_syslog(__METHOD__ . ": Entity mismatch on supplier invoice " . $doc_id, LOG_WARNING);
							$error++; break;
						}

						// Retrieve thirdparty info for the first document to populate the bank line
						if ($first_socid == 0) {
							$first_socid = $invoice->socid;
							$invoice->fetch_thirdparty();
							$emitter_name = is_object($invoice->thirdparty) ? $invoice->thirdparty->name : '';

						// Strict blocking if the third party is different for the following documents
						} elseif ($first_socid != $invoice->socid) {
							dol_syslog(__METHOD__ . ": Documents from different third parties detected.", LOG_ERR);
							$error++; break;
						}

						$pay_amount = abs((float) $amount);
						if ($invoice->type == 2 || $invoice->total_ttc < 0) $pay_amount = -$pay_amount;

						$valid_amounts[$doc_id] = $pay_amount;

						// Handle multicurrency different change
						if (isModEnabled('multicurrency') && $qonto_local_amount != 0) {
							if (
								$invoice->multicurrency_code != $conf->currency && 
								!empty($qonto_trx['local_currency']) && 
								strtoupper($invoice->multicurrency_code) === strtoupper($qonto_trx['local_currency'])
							) {
								$autoclose = 0;
								$doc_index++;
								$is_last_doc = ($doc_index === $total_docs);
								$mc_remain = isset($mc_remain_by_doc[$doc_id]) ? $mc_remain_by_doc[$doc_id] : 0;
                                
								if ($is_perfect_mc_match) {
									$mc_imput = abs($mc_remain);
                                } else {
                                    // Case of pure partial payment: proportional distribution
									if ($eur_remaining > 0) {
                                        $qonto_imput_tx = abs($amount) / $eur_remaining;
                                        $mc_imput = $qonto_imput_tx * $mc_remaining;
                                    } else {
                                        $mc_imput = 0;
                                    }
                                }
                                
								$mc_imput = price2num($mc_imput, 'MT');

								if ($is_last_doc && abs(abs($amount) - $eur_remaining) <= 0.01) {
                                    $mc_imput = $mc_remaining;
                                }

                                // Safeguard: the amount of currency allocated cannot exceed the balance remaining in the overall transaction
                                if ($mc_imput > abs($mc_remaining)) {
                                    $mc_imput = abs($mc_remaining);
                                }
                                
                                // The currency used for the next loop iteration is determined
								$eur_remaining = price2num($eur_remaining - abs($amount), 'MT');
                                $mc_remaining = price2num($mc_remaining - $mc_imput, 'MT');

								// Prepare for payment
								$mc_pay_amount = $mc_imput;
								if ($invoice->type == 2 || $invoice->total_ttc < 0) $mc_pay_amount = -$mc_pay_amount;
								$valid_mc_amounts[$doc_id] = $mc_pay_amount;
							}
						}

						$payment_label_ref .= $invoice->ref . ', ';
					} else {
						$error++;
					}
				}
				break;
			
			case 'vat':
				if (!class_exists('Tva')) require_once DOL_DOCUMENT_ROOT.'/compta/tva/class/tva.class.php';
                $vat = new Tva($this->db);

				if (!class_exists('PaymentVat')) require_once DOL_DOCUMENT_ROOT.'/compta/tva/class/paymentvat.class.php';
				$payment = new PaymentVat($this->db);

                $valid_amounts = [];

				// Get the unique VAT element
                reset($amounts_array);
                $doc_id = key($amounts_array);
                $amount = current($amounts_array);

                if ($vat->fetch($doc_id) > 0) {

					// Check if the vat is already marked as paid
					if ($vat->paye == 1) {
						dol_syslog(__METHOD__ . ": Error, the VAT declaration " . $doc_id . " is already marked as paid.", LOG_ERR);
						$error++;
						break;
					}	

					// Multi-Company Security (IDOR)
					if (!$this->isDocEntityAllowed($vat, $doc_cfg['element'])) {
						dol_syslog(__METHOD__ . ": Entity mismatch on VAT " . $doc_id, LOG_WARNING);
						$error++; break;
					}

                    $pay_amount = abs((float) $amount);
                    if ($vat->amount < 0) $pay_amount = -$pay_amount;
                    
                    $valid_amounts[$doc_id] = $pay_amount;
                    $payment_label_ref = $vat->ref;
                } else {
                    $error++;
                }
				break;
			
			case 'social':
                if (!class_exists('ChargeSociales')) require_once DOL_DOCUMENT_ROOT.'/compta/sociales/class/chargesociales.class.php';
                $charge = new ChargeSociales($this->db);

                if (!class_exists('PaymentSocialContribution')) require_once DOL_DOCUMENT_ROOT.'/compta/sociales/class/paymentsocialcontribution.class.php';
                $payment = new PaymentSocialContribution($this->db);

                $valid_amounts = [];

                // Get the unique social element
                reset($amounts_array);
                $doc_id = key($amounts_array);
                $amount = current($amounts_array);

                if ($charge->fetch($doc_id) > 0) {

					// Check if the social is already marked as paid
					if ($charge->paye == 1) {
						dol_syslog(__METHOD__ . ": Error, the social charge " . $doc_id . " is already marked as paid.", LOG_ERR);
						$error++;
						break;
					}

					// Multi-Company Security (IDOR)
					if (!$this->isDocEntityAllowed($charge, $doc_cfg['element'])) {
						dol_syslog(__METHOD__ . ": Entity mismatch on Social Charge " . $doc_id, LOG_WARNING);
						$error++; break;
					}

                    $valid_amounts[$doc_id] = abs((float) $amount);
                    $payment_label_ref = $charge->ref;
                } else { 
                    $error++; 
                }
                break;

			case 'salary':
                if (!class_exists('Salary')) require_once DOL_DOCUMENT_ROOT.'/salaries/class/salary.class.php';
                $salary = new Salary($this->db);

                if (!class_exists('PaymentSalary')) require_once DOL_DOCUMENT_ROOT.'/salaries/class/paymentsalary.class.php';
                $payment = new PaymentSalary($this->db);

                $valid_amounts = [];

                // Get the unique salary element
                reset($amounts_array);
                $doc_id = key($amounts_array);
                $amount = current($amounts_array);

                if ($salary->fetch($doc_id) > 0) {

					// Check if the salary is already marked as paid
					if ($salary->paye == 1) {
						dol_syslog(__METHOD__ . ": Error, the salary " . $doc_id . " is already marked as paid.", LOG_ERR);
						$error++;
						break;
					}

					// Multi-Company Security (IDOR)
					if (!$this->isDocEntityAllowed($salary, $doc_cfg['element'])) {
						dol_syslog(__METHOD__ . ": Entity mismatch on Salary " . $doc_id, LOG_WARNING);
						$error++; break;
					}

                    $valid_amounts[$doc_id] = abs((float) $amount);
                    
                    // Create the reference text for the bank line
                    $start = dol_print_date($salary->datesp, 'day');
                    $end = dol_print_date($salary->dateep, 'day');
                    $period = $start . " - " . $end;
                    
                    $payment_label_ref = !empty($salary->label) ? $salary->label : "Sal. " . $period;
                } else { 
                    $error++; 
                }
                break;

            case 'expense':
                if (!class_exists('ExpenseReport')) require_once DOL_DOCUMENT_ROOT.'/expensereport/class/expensereport.class.php';
                $expense = new ExpenseReport($this->db);

                if (!class_exists('PaymentExpenseReport')) require_once DOL_DOCUMENT_ROOT.'/expensereport/class/paymentexpensereport.class.php';
                $payment = new PaymentExpenseReport($this->db);

                $valid_amounts = [];

                // Get the unique expense report element
                reset($amounts_array);
                $doc_id = key($amounts_array);
                $amount = current($amounts_array);

                if ($expense->fetch($doc_id) > 0) {

					// Check if the expense is already paid or not in APPROVED status (only STATUS_APPROVED can be paid)
					if ($expense->paid == 1 || (int) $expense->status !== ExpenseReport::STATUS_APPROVED) {
						dol_syslog(__METHOD__ . ": Error, the expense report " . $doc_id . " is already paid or not approved (paid=" . (int) $expense->paid . ", status=" . (int) $expense->status . ").", LOG_ERR);
						$error++;
						break;
					}

					// Multi-Company Security (IDOR)
					if (!$this->isDocEntityAllowed($expense, $doc_cfg['element'])) {
						dol_syslog(__METHOD__ . ": Entity mismatch on Expense Report " . $doc_id, LOG_WARNING);
						$error++; break;
					}

                    $valid_amounts[$doc_id] = abs((float) $amount);
                    $payment_label_ref = $expense->ref;
                } else { 
                    $error++; 
                }
                break;
			
			default:
				$error++;
				break;
		}
		
        // Global payment
        if ($error == 0 && $type !== 'bank' && is_object($payment)) {
            
            // Properties common to all payments
            
            // 1. Bank account assignment (according to the classes)
            $payment->fk_account = $this->account->id;
            $payment->fk_bank = $this->account->id;

            // 2. Massive assignment of payment method to counter "OperNotDefined"
            $payment->paiementid = $info['mode'];       // For Customer/Supplier Invoices
            $payment->paiementtype = $info['mode'];     // For VAT
            $payment->fk_typepayment = $info['mode'];   // For Salaries, Social Charges and Expense Reports
            
            $payment->datepaye = $info['settled_at'];
            $payment->datep = $info['settled_at']; // Specifically required by PaymentExpenseReport and PaymentSalary
            $payment->num_payment = $info['num'];
            $payment->amounts = $valid_amounts;

            $payment_label_ref = rtrim($payment_label_ref, ', ');

            // Specificity for single-document payment classes that ignore array keys in create()
            reset($valid_amounts);
            $first_doc_id = key($valid_amounts);
            
            if ($doc_cfg['link_field'] !== null) {
                $payment->{$doc_cfg['link_field']} = $first_doc_id;
            }

            // Dolibarr payment creation (arg 1 = auto close document)
            $run = $payment->create($user, $autoclose);
            if ($run > 0) {
                
                // Push the newly created payment into the bank entries (AccountLine)
                $bank_line = $payment->addPaymentToBank(
                    $user,
                    $doc_cfg['payment_str'],
                    $doc_cfg['label_prefix'] . $payment_label_ref,
                    $this->account->id,
                    $emitter_name,
                    $info['emitter_bank']
                );
                
                // Workaround: addPaymentToBank() of single-document payment classes (VAT, social, salary, expense) returns 1 instead of the ID of the created bank line
                if ($doc_cfg['single'] && $bank_line == 1) {
                    $payment->fetch($payment->id);
                    $bank_line = $payment->fk_bank;
                }
                
                // If the bank account is correctly created, we update it with the Qonto information and link it
                if($bank_line > 0) {
                    $line = $this->fetchOwnBankLine((int) $bank_line);
                    
                    if ($line !== null) {
                        $line->label = isset($qonto_trx['label']) ? $qonto_trx['label'] : $doc_cfg['label_prefix'] . $payment_label_ref;
                        $line->datev = $info['settled_at'];
                        $line->dateo = $info['emitted_at'];
                        
                        $update = $line->update($user);
                        if ($update > 0) {
                            $run = $this->linkTransaction($bank_line, $qonto_trx['id'], $info['statement']);
                            if ($run < 0) { $error++; }
                            
                            // Expense payment: Dolibarr doesn't close it automatically, so we do it manually.
                            if ($type === 'expense' && $error === 0) {
                                if (!class_exists('ExpenseReport')) require_once DOL_DOCUMENT_ROOT.'/expensereport/class/expensereport.class.php';
                                $expense_obj = new ExpenseReport($this->db);
                                $res_paid = $expense_obj->setPaid($first_doc_id, $user);
                                if ($res_paid < 0) { $error++; }
                            }

							// Multi-currency, close document if paid (Force closure for exchange rate differences)
							if (isModEnabled('multicurrency') && !empty($valid_mc_amounts)) {
                                
                                // Type (Customer or Supplier)
                                $table_pf = ($type === 'cinv') ? 'paiement_facture' : 'paiementfourn_facturefourn';
                                $field_p  = ($type === 'cinv') ? 'fk_paiement' : 'fk_paiementfourn';
                                $field_f  = ($type === 'cinv') ? 'fk_facture' : 'fk_facturefourn';
								                                
                                // Single loop for foreign currency payments
                                foreach ($valid_mc_amounts as $fk_doc => $mc_amount) {
                                    
                                    // Declare class to call
									 if ($type === 'cinv') {
                                        if (!class_exists('Facture')) require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
                                        $inv_to_close = new Facture($this->db);
                                    } else {
                                        if (!class_exists('FactureFournisseur')) require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
                                        $inv_to_close = new FactureFournisseur($this->db);
                                    }
                                    
                                    // 1. SQL Byoass on payments
                                    $mc_code_db = $this->db->escape($qonto_trx['local_currency']);
                                    $imputed_eur = isset($valid_amounts[$fk_doc]) ? abs($valid_amounts[$fk_doc]) : 0;
                                    $mc_tx_db = ($imputed_eur != 0) ? (abs($mc_amount) / $imputed_eur) : 1;
									if ($inv_to_close->fetch($fk_doc) > 0) {
                                        $mc_code_db = $this->db->escape($inv_to_close->multicurrency_code);
                                    }
                                    
                                    $sql_mc = "UPDATE " . $this->db->prefix() . $table_pf . " ";
                                    $sql_mc .= "SET multicurrency_amount = " . (float)price2num($mc_amount, 'MT') . ", ";
                                    $sql_mc .= "    multicurrency_code = '" . $mc_code_db . "', ";
                                    $sql_mc .= "    multicurrency_tx = " . $mc_tx_db . " ";
                                    $sql_mc .= "WHERE " . $field_p . " = " . (int)$payment->id . " AND " . $field_f . " = " . (int)$fk_doc;
                                    
                                    $res_mc = $this->db->query($sql_mc);
                                    if (!$res_mc) {
                                        dol_syslog(__METHOD__ . ": Error while correcting the currency", LOG_ERR);
                                        $error++;
                                    }
                                    
                                    // 2. Smart closing management based on actual remaining balances
                                    if ($inv_to_close->fetch($fk_doc) > 0) {
                                        $new_remain_eur = (float)$inv_to_close->getRemainToPay();
                                        
                                        $mc_total = (float)$inv_to_close->multicurrency_total_ttc;
                                        $mc_already_paid = $qontoRepo->getMulticurrencyPaidAmount($fk_doc, $type);
                                        $new_remain_mc = $mc_total - $mc_already_paid;

                                        // CASE A: Everything balances perfectly to zero (EUR and foreign currency) -> Standard closing
                                        if (abs($new_remain_eur) <= 0.01 && abs($new_remain_mc) <= 0.01) {
                                            $res_paid = $inv_to_close->setPaid($user);
                                            if ($res_paid < 0) { $error++; }
                                        } 
                                        // CASE B: Fully paid in foreign currency, but a difference in EUR remains -> Exchange rate difference
                                        elseif (abs($new_remain_mc) <= 0.01 && abs($new_remain_eur) > 0.01) {
                                            $res_paid = $inv_to_close->setPaid($user, 'ExchangeRate', 'Exchange diff (MC full) - QontoSync');
                                            if ($res_paid < 0) { $error++; }
                                        } 
                                    }

									$final_parent_mc_amount = ($type === 'sinv') ? -$qonto_local_amount : $qonto_local_amount;

									$table_parent = ($type === 'cinv') ? 'paiement' : 'paiementfourn';
									$sql_parent = "UPDATE " . $this->db->prefix() . $table_parent . " ";
									$sql_parent .= "SET multicurrency_amount = " . (float)price2num($final_parent_mc_amount, 'MT') . " ";
									$sql_parent .= "WHERE rowid = " . (int)$payment->id;

									$res_parent = $this->db->query($sql_parent);
                                    if (!$res_parent) {
                                        dol_syslog(__METHOD__ . ": Error while correcting the currency", LOG_ERR);
                                        $error++;
                                    }
                                }
                            }

                        } else {
                            dol_syslog(__METHOD__ . ": Error updating bank line: " . $line->error, LOG_ERR);
                            $error++;
                        }
                    } else {
                        $error++;
                    }
                } else {
                    dol_syslog(__METHOD__ . ": Error pushing payment to the bank: ".$payment->error, LOG_ERR);
                    $error++;
                }
            } else {
                dol_syslog(__METHOD__ . ": Error creating the payment: ".$payment->error, LOG_ERR);
                $error++;
            }
        }
	
        // Finalize the transaction
		if ($error === 0) {
			$this->db->commit();
			dol_syslog(__METHOD__ . ": Transaction Qonto ID (".$qonto_trx['id'].") matched successfully.", LOG_INFO);
			return 1;
		} else {
			$this->db->rollback();
			return -1;
		}
	}
}