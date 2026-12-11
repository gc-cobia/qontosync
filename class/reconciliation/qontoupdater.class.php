<?php
/*
 * QontoSync dolibarr module 
 * @file       class/reconciliation/qontoupdater.class.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

if (!trait_exists('QontoAccountTrait')) dol_include_once('/qontosync/class/bankaccount/qontoaccount.trait.php');
if (!function_exists('qontosyncStatementRef')) dol_include_once('/qontosync/lib/qontosync.lib.php');
if (!class_exists('QontoTransaction')) dol_include_once('/qontosync/class/reconciliation/qontotransaction.class.php', 'QontoTransaction');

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
	 * - module:         Dolibarr module required (isModEnabled())
	 * - table:          table locked with SELECT ... FOR UPDATE
	 * - element:        element passed to getEntity() (null: the lock is scoped on the bank account instead)
	 * - sign:           sign turning the signed Qonto amount into the imputed amount (-1 for outgoing documents)
	 * - single:         true if one Qonto transaction can only be linked to one document of this type
	 * - class:          document class and its file (relative to DOL_DOCUMENT_ROOT), see fetchPayableDoc()
	 * - paid_field:     document property set to 1 once the document is paid
	 * - payable_status: name of the class constant of the only status in which the document can be paid (optional)
	 * - payment_class:  payment class and its file (relative to DOL_DOCUMENT_ROOT), see newPayment()
	 * - payment_table:  payment table, and for multi-document payments the table linking it to the documents
	 *                   (payment_link_table) with its payment and document foreign keys (payment_link_fk_payment, payment_link_fk_doc)
	 * - payment_str:    bank line type passed to addPaymentToBank()
	 * - bank_label:     bank line label, the translation key of the payment category between parentheses
	 * - link_field:     payment property holding the document ID, for payment classes that ignore the keys of ->amounts
	 */
	private const DOC_TYPES = array(
		'bank' => array(
			'module' => 'banque', 'table' => 'bank', 'element' => null, 'sign' => 1, 'single' => true,
		),
		'cinv' => array(
			'module' => 'facture', 'table' => 'facture', 'element' => 'facture', 'sign' => 1, 'single' => false,
			'class' => 'Facture', 'class_file' => '/compta/facture/class/facture.class.php', 'paid_field' => 'paye',
			'payable_status' => 'STATUS_VALIDATED',
			'payment_class' => 'Paiement', 'payment_file' => '/compta/paiement/class/paiement.class.php',
			'payment_table' => 'paiement', 'payment_link_table' => 'paiement_facture', 'payment_link_fk_payment' => 'fk_paiement', 'payment_link_fk_doc' => 'fk_facture',
			'payment_str' => 'payment', 'bank_label' => '(CustomerInvoicePayment)', 'link_field' => null,
		),
		'sinv' => array(
			'module' => 'fournisseur', 'table' => 'facture_fourn', 'element' => 'facture_fourn', 'sign' => -1, 'single' => false,
			'class' => 'FactureFournisseur', 'class_file' => '/fourn/class/fournisseur.facture.class.php', 'paid_field' => 'paye',
			'payable_status' => 'STATUS_VALIDATED',
			'payment_class' => 'PaiementFourn', 'payment_file' => '/fourn/class/paiementfourn.class.php',
			'payment_table' => 'paiementfourn', 'payment_link_table' => 'paiementfourn_facturefourn', 'payment_link_fk_payment' => 'fk_paiementfourn', 'payment_link_fk_doc' => 'fk_facturefourn',
			'payment_str' => 'payment_supplier', 'bank_label' => '(SupplierInvoicePayment)', 'link_field' => null,
		),
		'vat' => array(
			'module' => 'tax', 'table' => 'tva', 'element' => 'tva', 'sign' => -1, 'single' => true,
			'class' => 'Tva', 'class_file' => '/compta/tva/class/tva.class.php', 'paid_field' => 'paye',
			'payment_class' => 'PaymentVAT', 'payment_file' => '/compta/tva/class/paymentvat.class.php',
			'payment_str' => 'payment_vat', 'bank_label' => '(VATPayment)', 'link_field' => 'chid',
		),
		'social' => array(
			'module' => 'tax', 'table' => 'chargesociales', 'element' => 'tax', 'sign' => -1, 'single' => true,
			'class' => 'ChargeSociales', 'class_file' => '/compta/sociales/class/chargesociales.class.php', 'paid_field' => 'paye',
			'payment_class' => 'PaymentSocialContribution', 'payment_file' => '/compta/sociales/class/paymentsocialcontribution.class.php',
			'payment_str' => 'payment_sc', 'bank_label' => '(SocialContributionPayment)', 'link_field' => 'chid',
		),
		'salary' => array(
			'module' => 'salaries', 'table' => 'salary', 'element' => 'salary', 'sign' => -1, 'single' => true,
			'class' => 'Salary', 'class_file' => '/salaries/class/salary.class.php', 'paid_field' => 'paye',
			'payment_class' => 'PaymentSalary', 'payment_file' => '/salaries/class/paymentsalary.class.php',
			'payment_str' => 'payment_salary', 'bank_label' => '(SalaryPayment)', 'link_field' => null,
		),
		'expense' => array(
			'module' => 'expensereport', 'table' => 'expensereport', 'element' => 'expensereport', 'sign' => -1, 'single' => true,
			'class' => 'ExpenseReport', 'class_file' => '/expensereport/class/expensereport.class.php', 'paid_field' => 'paid',
			'payable_status' => 'STATUS_APPROVED',
			'payment_class' => 'PaymentExpenseReport', 'payment_file' => '/expensereport/class/paymentexpensereport.class.php',
			'payment_str' => 'payment_expensereport', 'bank_label' => '(ExpenseReportPayment)', 'link_field' => 'fk_expensereport',
		),
	);

	/**
	 * Sign turning a signed Qonto amount (negative for debits) into the amount imputed on a document of the given type
	 *
	 * @param string $type Document type (key of DOC_TYPES)
	 * @return int 1 or -1, 0 if the type is unknown or has no valid sign
	 */
	public static function docSign(string $type): int
	{
		$sign = self::DOC_TYPES[$type]['sign'] ?? 0;

		return abs($sign) === 1 ? $sign : 0;
	}

	/**
	 * Whether the amounts imputed on documents add up exactly to the Qonto transaction amount
	 *
	 * Compared in integer cents, so float rounding cannot make equal totals differ.
	 *
	 * @param string $type          Document type (key of DOC_TYPES)
	 * @param array  $amounts_array Array of document ID => imputed amount (+ for an invoice, - for a credit note)
	 * @param array  $qonto_trx     Qonto transaction
	 * @return bool                 False for an unknown type
	 */
	public static function imputationMatches(string $type, array $amounts_array, array $qonto_trx): bool
	{
		$sign = self::docSign($type);
		if ($sign === 0) {
			return false;
		}

		$total_cents = 0;
		foreach ($amounts_array as $amount) {
			$total_cents += (int) round(round((float) $amount, 2) * 100);
		}

		return $total_cents * $sign === QontoTransaction::signedAmountCents($qonto_trx);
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
	 * Resolve a Qonto transaction: fast track if already fetched, otherwise fetch it from the API by its ID
	 *
	 * @param array|string $qonto_data Qonto transaction data (array) OR Qonto transaction ID (string)
	 * @return array|null Qonto transaction, null if the ID is empty, the transaction cannot be fetched or has no ID
	 */
	private function resolveTransaction(array|string $qonto_data): ?array
	{
		if (is_array($qonto_data)) {
			$qonto_trx = $qonto_data;
		} else {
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
				dol_syslog(__METHOD__ . ": Cannot fetch Qonto transaction details for ID: " . qontosyncLogValue($qonto_id, 36), LOG_ERR);
				return null;
			}
		}

		// The callers link the transaction by its ID: a transaction without one cannot be recorded
		if (QontoTransaction::id($qonto_trx) === '') {
			dol_syslog(__METHOD__ . ": Qonto transaction without ID", LOG_ERR);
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

		$entity = (int) $entity;

		return $entity === (int) $conf->entity || in_array($entity, array_map('intval', explode(',', getEntity($element))), true);
	}

	/**
	 * New empty document object of a type, its class loaded from DOC_TYPES
	 *
	 * @param 'cinv'|'sinv'|'vat'|'social'|'salary'|'expense' $type Document type (key of DOC_TYPES, other than 'bank')
	 * @return CommonObject
	 * @phpstan-return ($type is 'cinv' ? Facture : ($type is 'sinv' ? FactureFournisseur : ($type is 'vat' ? Tva
	 *     : ($type is 'social' ? ChargeSociales : ($type is 'salary' ? Salary : ExpenseReport)))))
	 */
	private function newDoc(string $type): CommonObject
	{
		$cfg = self::DOC_TYPES[$type];
		$class = $cfg['class'];
		if (!class_exists($class)) require_once DOL_DOCUMENT_ROOT . $cfg['class_file'];

		return new $class($this->db);
	}

	/**
	 * New empty payment object of a document type, its class loaded from DOC_TYPES
	 *
	 * @param 'cinv'|'sinv'|'vat'|'social'|'salary'|'expense' $type Document type (key of DOC_TYPES, other than 'bank')
	 * @return CommonObject
	 * @phpstan-return ($type is 'cinv' ? Paiement : ($type is 'sinv' ? PaiementFourn : ($type is 'vat' ? PaymentVAT
	 *     : ($type is 'social' ? PaymentSocialContribution : ($type is 'salary' ? PaymentSalary : PaymentExpenseReport)))))
	 */
	private function newPayment(string $type): CommonObject
	{
		$cfg = self::DOC_TYPES[$type];
		$class = $cfg['payment_class'];
		if (!class_exists($class)) require_once DOL_DOCUMENT_ROOT . $cfg['payment_file'];

		return new $class($this->db);
	}

	/**
	 * Fetch a document to pay and check that it can be paid: not paid yet, in its payable status if any,
	 * in an allowed entity (Multi-Company security, IDOR)
	 *
	 * @param 'cinv'|'sinv'|'vat'|'social'|'salary'|'expense' $type   Document type (key of DOC_TYPES, other than 'bank')
	 * @param int                                             $doc_id Document ID
	 * @return CommonObject|null Fetched document, null if the type has no document class, or if it is missing or cannot be paid
	 * @phpstan-return ($type is 'cinv' ? Facture : ($type is 'sinv' ? FactureFournisseur : ($type is 'vat' ? Tva
	 *     : ($type is 'social' ? ChargeSociales : ($type is 'salary' ? Salary : ExpenseReport)))))|null
	 */
	private function fetchPayableDoc(string $type, int $doc_id): ?CommonObject
	{
		$cfg = self::DOC_TYPES[$type] ?? [];
		if (!isset($cfg['class'])) {
			dol_syslog(__METHOD__ . ": Error, the document type has no document class.", LOG_ERR);
			return null;
		}
		$class = $cfg['class'];

		$doc = $this->newDoc($type);
		if ($doc->fetch($doc_id) <= 0) {
			dol_syslog(__METHOD__ . ": Error, can not fetch " . $class . " " . $doc_id . ".", LOG_ERR);
			return null;
		}

		if (!$this->isDocEntityAllowed($doc, $cfg['element'])) {
			dol_syslog(__METHOD__ . ": Entity mismatch on " . $class . " " . $doc_id, LOG_WARNING);
			return null;
		}

		if ((int) $doc->{$cfg['paid_field']} !== 0) {
			dol_syslog(__METHOD__ . ": Error, " . $class . " " . $doc_id . " is already marked as paid.", LOG_ERR);
			return null;
		}

		if (isset($cfg['payable_status']) && (int) $doc->status !== constant($class . '::' . $cfg['payable_status'])) {
			dol_syslog(__METHOD__ . ": Error, " . $class . " " . $doc_id . " cannot be paid in status " . (int) $doc->status . ".", LOG_ERR);
			return null;
		}

		return $doc;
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
			dol_syslog(__METHOD__ . ": Error reading extrafield of bank line " . $bank_line_id . ".", LOG_ERR);
			return false;
		}
		$row = $this->db->fetch_object($resql);
		$this->db->free($resql);

		return $row ?: null;
	}

	/**
	 * Fetch a bank line and check that it belongs to the current bank account, which must be allowed (isAccountAllowed())
	 *
	 * @param int $bank_line_id Bank line ID
	 * @return AccountLine|null Bank line, null if the account is not allowed, or if the line cannot be fetched or belongs to another account
	 */
	private function fetchOwnBankLine(int $bank_line_id): ?AccountLine
	{
		if ($bank_line_id <= 0) {
			dol_syslog(__METHOD__ . ": Invalid bank line ID " . $bank_line_id, LOG_ERR);
			return null;
		}

		if (!$this->isAccountAllowed()) {
			return null;
		}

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
	 * Roll back the current SQL transaction and fail, logging the reason if given
	 *
	 * @param string $message Log message, '' if the error is already logged
	 * @param int    $level   Log level
	 * @return int -1
	 */
	private function rollbackFail(string $message = '', int $level = LOG_ERR): int
	{
		if ($message !== '') dol_syslog($message, $level);
		$this->db->rollback();

		return -1;
	}

	/**
	 * Link a Qonto transaction ID to a Dolibarr bank entry
	 *
	 * Must be called inside the SQL transaction of the caller (it does not begin, commit or roll back itself: on error
	 * the caller rolls back). It refuses to run, and returns -1, when no transaction is open. It takes no lock: the "already linked" check is a plain SELECT, which is safe because
	 * update() locks the target row (FOR UPDATE) before reaching it:
	 * - type 'bank': the existing bank line is the locked row, so two concurrent calls cannot link it twice;
	 * - other types: the bank line is created in the same transaction, after the payable document is locked, so
	 *   no other transaction can reach it before the commit.
	 * Any new caller must give the same guarantee (lock, or a line it has just created).
	 * The same Qonto ID on two different bank lines is refused by the database: the extrafield is declared unique in
	 * modQontosync::init() (addExtraField() with $unique = 1), so the save fails and the method returns -1.
	 *
	 * @param int $bank_line_id
	 * @param string $qonto_id
	 * @param string $ref_releve
	 * @return int 1 on success, -1 on error
	 */
	private function linkTransaction(int $bank_line_id, string $qonto_id, string $ref_releve)
	{
		global $user;

		if (empty($bank_line_id) || empty($qonto_id) || empty($ref_releve)) {
			dol_syslog(__METHOD__ . ": Error on input parameters", LOG_ERR);
			return -1;
		}
		
		// The writes below are only undone by the rollback of the caller
		if (empty($this->db->transaction_opened)) {
			dol_syslog(__METHOD__ . ": Must be called inside an SQL transaction", LOG_ERR);
			return -1;
		}

		if (!$this->isAccountAllowed()) {
			return -1;
		}

		$bank = $this->fetchOwnBankLine($bank_line_id);
		if ($bank === null) {
			return -1;
		}
		
		if (!class_exists('ExtraFields')) require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';	
		$extrafields = new ExtraFields($this->db);
		
		$extrafields->fetch_name_optionals_label($bank->table_element);
		$bank->fetch_optionals();
		
		// Check whether the extrafield row already exists
		$row = $this->readBankLineExtrafield($bank_line_id);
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
			dol_syslog(__METHOD__ . ": Error saving the bank line extrafield (" . $this->db->lasterrno() . ").", LOG_ERR);
			return -1;
		}
		
		// Update the bank line with the statement reference
		$bank->num_releve = $ref_releve;
		$res = $bank->update_conciliation($user, null, 1);
		if ($res < 0) {
			dol_syslog(__METHOD__ . ": Error updating the bank line statement.", LOG_ERR);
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
	public function unlinkTransaction(int $bank_line_id): int
	{
		if (empty($bank_line_id)) {
			dol_syslog(__METHOD__ . ": Error on input parameters", LOG_ERR);
			return -1;
		}
		
		if (!$this->isAccountAllowed() || $this->fetchOwnBankLine($bank_line_id) === null) {
			return -1;
		}

		// Only an entry linked to Qonto is unlinked: never reset the reconciliation of an entry reconciled by hand
		$row = $this->readBankLineExtrafield($bank_line_id);
		if ($row === false) {
			return -1;
		}
		if ($row === null || trim((string) ($row->qonto_id ?? '')) === '') {
			dol_syslog(__METHOD__ . ": Bank line " . $bank_line_id . " is not linked to Qonto.", LOG_WARNING);
			return -1;
		}

		$this->db->begin();

		// Try to update the specific extrafield
		// Direct SQL to force NULL and bypass Dolibarr's ORM empty string conversion which breaks UNIQUE constraint
		$sql = "UPDATE " . $this->db->prefix() . "bank_extrafields SET qonto_id = NULL WHERE fk_object = " . $bank_line_id;
		if (!$this->db->query($sql)) return $this->rollbackFail(__METHOD__ . ": Error updating the bank line extrafield.");
		
		// Direct SQL to reset reconciliation and force num_releve = NULL
		// Bypasses AccountLine::update_conciliation() which enforces BANK_STATEMENT_REGEX_RULE even when unconciliating ($conciliated = 0)
		$sql_bank = "UPDATE " . $this->db->prefix() . "bank SET rappro = 0, num_releve = NULL WHERE rowid = " . $bank_line_id . " AND fk_account = " . (int) $this->account->id;
		if (!$this->db->query($sql_bank)) return $this->rollbackFail(__METHOD__ . ": Error updating the bank line statement.");
	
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
	public function createVariousPayment(array|string $qonto_data, string $accountancy_code = ''): int
	{
		global $user;

		if (!$this->isAccountAllowed()) {
			return -1;
		}

		$qonto_trx = $this->resolveTransaction($qonto_data);
		if ($qonto_trx === null) {
			dol_syslog(__METHOD__ . ": Error on input parameters", LOG_ERR);
			return -1;
		}

		// Qonto ID as written in the log (a UUID of 36 characters in the Qonto docs)
		$log_qonto_id = qontosyncLogValue(QontoTransaction::id($qonto_trx), 36);

		// Check Accounting Module is enabled, accountancy code is required
		if (!isModEnabled('accounting')) {
			$accountancy_code = '';
		} elseif (empty($accountancy_code) || $accountancy_code === '-1') {
			dol_syslog(__METHOD__ . ": Accountancy code is empty", LOG_ERR);
			return -1;
		}
		
		if (!class_exists('QontoMatching')) dol_include_once('/qontosync/class/reconciliation/qontomatching.class.php', 'QontoMatching');
		$qontoMatching = new QontoMatching($this->db, $this->account);

		if ($qontoMatching->isLinked(QontoTransaction::id($qonto_trx), false) !== 0) {
			dol_syslog(__METHOD__ . ": Transaction ID (" . $log_qonto_id . ") already linked.", LOG_WARNING);
			return -1;
		}

		if (empty(QontoTransaction::amount($qonto_trx))) {
			dol_syslog(__METHOD__ . ": Error: Qonto amount is zero or empty.", LOG_ERR);
			return -1;
		}

		// Only a settled transaction can be recorded (Qonto sends no settlement date before)
		$settled_at = QontoTransaction::settledAt($qonto_trx);
		if ($settled_at === null) {
			dol_syslog(__METHOD__ . ": Missing or invalid settled_at on Qonto transaction " . $log_qonto_id, LOG_ERR);
			return -1;
		}

		// Prepare payment object
		if (!class_exists('PaymentVarious')) require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/paymentvarious.class.php';
		$payment = new PaymentVarious($this->db);

		$payment->datev			= $settled_at;
		$payment->datep			= QontoTransaction::emittedAt($qonto_trx);
		$payment->amount		= QontoTransaction::amount($qonto_trx);
		$payment->sens			= QontoTransaction::isDebit($qonto_trx) ? 0 : 1;
		$payment->fk_account	= $this->account->id;
		$payment->label			= QontoTransaction::variousPaymentLabel($qonto_trx);
		$payment->num_payment	= QontoTransaction::variousPaymentNumber($qonto_trx);
		$payment->type_payment	= QontoTransaction::paymentModeId($qonto_trx);
		$payment->accountancy_code = $accountancy_code;

		$this->db->begin();

		if ($payment->create($user) <= 0) return $this->rollbackFail(__METHOD__ . ": Error creating various payment.");

		if ($this->linkTransaction($payment->fk_bank, QontoTransaction::id($qonto_trx), qontosyncStatementRef($settled_at)) <= 0) {
			return $this->rollbackFail(__METHOD__ . ": Error linking various payment to Qonto ID: " . $log_qonto_id);
		}

		$this->db->commit();
		dol_syslog(__METHOD__ . ": Various payment created and linked to Qonto ID: " . $log_qonto_id . " (ID: " . $payment->id . ")", LOG_INFO);
		return (int) $payment->id;
	}

	/**
	 * Create an internal transfer between the account of the transaction and another bank account, and link the
	 * bank line of the account of the transaction to the Qonto transaction
	 *
	 * Writes the two bank lines like Dolibarr's own internal transfer (compta/bank/transfer.php): a debit line in the
	 * source account, a credit line in the target account, linked to each other as 'banktransfert'. A debit
	 * transaction goes from this account to the other one, a credit transaction comes from the other one. The bank
	 * line of the other account is not reconciled.
	 *
	 * @param array|string $qonto_data    Qonto transaction data (array) OR Qonto transaction ID (string)
	 * @param Account      $other_account The other bank account of the transfer (fetched)
	 * @param string       $label         Label of the two bank lines
	 * @param int          $payment_type  Payment mode ID (llx_c_paiement.id); ignored when one account is a cash account
	 * @param float        $other_amount  Amount on the other account, in its currency; only used when its currency
	 *                                    differs from the currency of this account (the amount of the transaction otherwise)
	 * @return int                        ID of the bank line of this account (> 0) on success, -1 on error
	 */
	public function createTransfer(array|string $qonto_data, Account $other_account, string $label, int $payment_type, float $other_amount = 0.0): int
	{
		global $user, $conf;

		if (!$this->isAccountAllowed()) {
			return -1;
		}

		$qonto_trx = $this->resolveTransaction($qonto_data);
		if ($qonto_trx === null) {
			dol_syslog(__METHOD__ . ": Error on input parameters", LOG_ERR);
			return -1;
		}

		// Qonto ID as written in the log (a UUID of 36 characters in the Qonto docs)
		$log_qonto_id = qontosyncLogValue(QontoTransaction::id($qonto_trx), 36);

		if ((int) $other_account->id <= 0 || (int) $other_account->id === (int) $this->account->id) {
			dol_syslog(__METHOD__ . ": The other bank account must exist and differ from bank account " . $this->account->id, LOG_ERR);
			return -1;
		}
		if (!in_array((string) (int) $other_account->entity, explode(',', getEntity('bank_account')), true)) {
			dol_syslog(__METHOD__ . ": Bank account " . (int) $other_account->id . " (entity " . (int) $other_account->entity . ") NOT allowed for current entity scope", LOG_ERR);
			return -1;
		}
		if ((int) $other_account->clos !== Account::STATUS_OPEN) {
			dol_syslog(__METHOD__ . ": Bank account " . (int) $other_account->id . " is closed", LOG_ERR);
			return -1;
		}

		$label = trim($label);
		if ($label === '' || $payment_type <= 0) {
			dol_syslog(__METHOD__ . ": Missing label or payment mode", LOG_ERR);
			return -1;
		}

		if (!class_exists('QontoMatching')) dol_include_once('/qontosync/class/reconciliation/qontomatching.class.php', 'QontoMatching');
		$qontoMatching = new QontoMatching($this->db, $this->account);

		if ($qontoMatching->isLinked(QontoTransaction::id($qonto_trx), false) !== 0) {
			dol_syslog(__METHOD__ . ": Transaction ID (" . $log_qonto_id . ") already linked.", LOG_WARNING);
			return -1;
		}

		$amount = QontoTransaction::amount($qonto_trx);
		if (empty($amount)) {
			dol_syslog(__METHOD__ . ": Error: Qonto amount is zero or empty.", LOG_ERR);
			return -1;
		}

		// Only a settled transaction can be recorded (Qonto sends no settlement date before)
		$settled_at = QontoTransaction::settledAt($qonto_trx);
		if ($settled_at === null) {
			dol_syslog(__METHOD__ . ": Missing or invalid settled_at on Qonto transaction " . $log_qonto_id, LOG_ERR);
			return -1;
		}
		$emitted_at = QontoTransaction::emittedAt($qonto_trx) ?? $settled_at;

		// Amount on the other account: the same when both accounts have the same currency, else the one given
		if ((string) $other_account->currency_code === (string) $this->account->currency_code) {
			$other_amount = $amount;
		} elseif (!($other_amount > 0)) {
			dol_syslog(__METHOD__ . ": Missing amount in the currency of bank account " . (int) $other_account->id, LOG_ERR);
			return -1;
		}

		$is_debit = QontoTransaction::isDebit($qonto_trx);
		$account_from = $is_debit ? $this->account : $other_account;
		$account_to = $is_debit ? $other_account : $this->account;
		$amount_from = $is_debit ? $amount : $other_amount;
		$amount_to = $is_debit ? $other_amount : $amount;

		// Amount in the main currency of the line of an account in another currency, as Dolibarr's own internal transfer
		$amount_main_currency_from = null;
		$amount_main_currency_to = null;
		if ($account_from->currency_code != $conf->currency && $account_to->currency_code == $conf->currency) {
			$amount_main_currency_from = (float) price2num(-1 * $amount_to);
		}
		if ($account_to->currency_code != $conf->currency && $account_from->currency_code == $conf->currency) {
			$amount_main_currency_to = (float) price2num($amount_from);
		}

		// A transfer with a cash account is a transfer of cash, as Dolibarr's own internal transfer
		$type = ((int) $account_from->type === Account::TYPE_CASH || (int) $account_to->type === Account::TYPE_CASH) ? 'LIQ' : $payment_type;

		$this->db->begin();

		$line_from = $account_from->addline($emitted_at, $type, $label, (float) price2num(-1 * $amount_from), '', 0, $user, '', '', '', $settled_at, '', $amount_main_currency_from);
		if (!($line_from > 0)) return $this->rollbackFail(__METHOD__ . ": Error creating the bank line of the source account.");

		$line_to = $account_to->addline($emitted_at, $type, $label, (float) price2num($amount_to), '', 0, $user, '', '', '', $settled_at, '', $amount_main_currency_to);
		if (!($line_to > 0)) return $this->rollbackFail(__METHOD__ . ": Error creating the bank line of the target account.");

		if ($account_from->add_url_line($line_from, $line_to, DOL_URL_ROOT.'/compta/bank/line.php?rowid=', '(banktransfert)', 'banktransfert') <= 0
			|| $account_to->add_url_line($line_to, $line_from, DOL_URL_ROOT.'/compta/bank/line.php?rowid=', '(banktransfert)', 'banktransfert') <= 0) {
			return $this->rollbackFail(__METHOD__ . ": Error linking the two bank lines of the transfer.");
		}

		$own_line = (int) ($is_debit ? $line_from : $line_to);
		if ($this->linkTransaction($own_line, QontoTransaction::id($qonto_trx), qontosyncStatementRef($settled_at)) <= 0) {
			return $this->rollbackFail(__METHOD__ . ": Error linking internal transfer to Qonto ID: " . $log_qonto_id);
		}

		$this->db->commit();
		dol_syslog(__METHOD__ . ": Internal transfer created and linked to Qonto ID: " . $log_qonto_id . " (bank lines " . (int) $line_from . " and " . (int) $line_to . ")", LOG_INFO);
		return $own_line;
	}

	/**
	 * Whether two amounts are the same, compared as QontoMatching::matchTransactions() does to suggest the entries
	 *
	 * @param float|string $amount1 Amount
	 * @param float|string $amount2 Amount
	 * @return bool
	 */
	private static function isSameAmount(float|string $amount1, float|string $amount2): bool
	{
		return price2num((float) $amount1, 'MT') == price2num((float) $amount2, 'MT');
	}

    /**
	 * Unified method: Update selected entries with the Qonto transaction (Single or Multiple)
	 *
	 * @param string $type            Document type (key of DOC_TYPES)
	 * @param array  $amounts_array   Array of document ID => imputed amount
	 * @param mixed  $qonto_data      Qonto transaction data (array) OR Qonto transaction ID (string)
	 * @param bool   $exact           True to refuse a bank line whose amount, or a document whose remain to pay, is not
	 *                                the imputed amount (false in the advanced search, where the amounts are free)
	 * @return int 1 on success, -1 on error
	 */
	public function update($type, $amounts_array, $qonto_data, bool $exact = false)
	{
		global $user;

		if (empty($type) || empty($amounts_array) || !is_array($amounts_array) || empty($qonto_data)) {
			dol_syslog(__METHOD__ . ": Error on input parameters", LOG_ERR);
			return -1;
		}

		$doc_cfg = self::DOC_TYPES[$type] ?? null;
		if ($doc_cfg === null) {
			dol_syslog(__METHOD__ . ": Unknown document type " . qontosyncLogValue((string) $type, 20), LOG_ERR);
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

		// Qonto ID as written in the log (a UUID of 36 characters in the Qonto docs)
		$log_qonto_id = qontosyncLogValue(QontoTransaction::id($qonto_trx), 36);

		// Signed Qonto amounts (negative for a debit)
		$qonto_amount = QontoTransaction::signedAmount($qonto_trx);
		if (empty($qonto_amount)) {
			dol_syslog(__METHOD__ . ": Error: Qonto amount is zero or empty.", LOG_ERR);
			return -1;
		}
		
		if (!self::imputationMatches($type, $amounts_array, $qonto_trx)) {
			dol_syslog(__METHOD__ . ": Error: Total imputed (" . array_sum($amounts_array) . ") does not match Qonto amount (" . $qonto_amount . ").", LOG_ERR);
			return -1;
		}

        if (!class_exists('QontoMatching')) dol_include_once('/qontosync/class/reconciliation/qontomatching.class.php', 'QontoMatching');
        $qontoMatching = new QontoMatching($this->db, $this->account);
		
		// Check if Qonto ID already exists (REALTIME check, explicitly bypass cache)
		if ($qontoMatching->isLinked(QontoTransaction::id($qonto_trx), false) !== 0) {
			dol_syslog(__METHOD__ . ": Transaction ID (" . $log_qonto_id . ") already linked.", LOG_WARNING);
			return -1;
		}

		// Only a settled transaction can be recorded (Qonto sends no settlement date before)
		$settled_at = QontoTransaction::settledAt($qonto_trx);
		if ($settled_at === null) {
			dol_syslog(__METHOD__ . ": Missing or invalid settled_at on Qonto transaction " . $log_qonto_id, LOG_ERR);
			return -1;
		}

		// Sort target IDs in ascending numeric order to prevent deadlocks on multi-document payments
		ksort($amounts_array, SORT_NUMERIC);

		$this->db->begin();

		// Lock target document row(s) as the very first SQL query after begin() (InnoDB REPEATABLE READ snapshot)
		$lock_ids = array_values(array_unique(array_map('intval', array_keys($amounts_array))));
		if (empty($lock_ids) || min($lock_ids) <= 0) return $this->rollbackFail();
		$lock_scope = $doc_cfg['element'] === null
			? 'fk_account = ' . (int) $this->account->id
			: 'entity IN (' . getEntity($doc_cfg['element']) . ')';
		$sql_lock = "SELECT rowid FROM " . $this->db->prefix() . $doc_cfg['table']
			. " WHERE rowid IN (" . implode(',', $lock_ids) . ")"
			. " AND " . $lock_scope
			. " ORDER BY rowid ASC FOR UPDATE";
		$resql_lock = $this->db->query($sql_lock);
		if (!$resql_lock || (int) $this->db->num_rows($resql_lock) !== count($lock_ids)) {
			dol_syslog(__METHOD__ . ": Lock error or missing document on " . $type . " (" . $this->db->lasterrno() . ").", LOG_WARNING);
			if ($resql_lock) $this->db->free($resql_lock);
			return $this->rollbackFail();
		}
		$this->db->free($resql_lock);

		// Third party name of the bank line, set from the first invoice
		$emitter_name = '';

		// Imputed amount by document ID
		$valid_amounts = [];

		// Set when the invoices are in the local currency of the transaction (see QontoMulticurrency)
		$multicurrency = null;

		// Single-document types: the document to pay and its imputed amount
		$doc_id = array_key_first($amounts_array);
		$amount = (float) $amounts_array[$doc_id];
		$doc = null;

		switch ($type) {
			case 'bank':
				// Updating details of the bank line with transaction dates
				$line = $this->fetchOwnBankLine((int) $doc_id);
				if ($line === null) return $this->rollbackFail();

				// Guard against overwriting an already linked bank line before modifying dates
				// Also prevents firing Dolibarr triggers (e.g. BANKLINE_MODIFY) unnecessarily before an eventual rollback()
				$row = $this->readBankLineExtrafield((int) $doc_id);
				if ($row === false) return $this->rollbackFail();
				if (trim((string) ($row->qonto_id ?? '')) !== '') {
					return $this->rollbackFail(__METHOD__ . ": Bank line " . (int) $doc_id . " is already linked to Qonto transaction.", LOG_WARNING);
				}

				if ($exact && !self::isSameAmount($line->amount, $amount)) {
					return $this->rollbackFail(__METHOD__ . ": Bank line " . (int) $doc_id . " no longer has the amount of the transaction.", LOG_WARNING);
				}

				$line->datev = $settled_at;
				$line->dateo = QontoTransaction::emittedAt($qonto_trx);
				if ($line->update($user) < 0) return $this->rollbackFail(__METHOD__ . ": Error updating bank line dates.");

				// Link directly to the existing bank line (no payment creation)
				if ($this->linkTransaction($doc_id, QontoTransaction::id($qonto_trx), qontosyncStatementRef($settled_at)) < 0) {
					return $this->rollbackFail(__METHOD__ . ": Error, can not link the transaction");
				}
				break;

			case 'cinv':
			case 'sinv':
				$invoices = [];
				$first_socid = 0;		// Initialize third party ID

				// Loop through amounts_array to validate and collect payment data
				foreach ($amounts_array as $doc_id => $amount) {
					$invoice = $this->fetchPayableDoc($type, (int) $doc_id);
					if ($invoice === null) return $this->rollbackFail();

					// Strict blocking if the third party is different for the following documents
					if ($first_socid == 0) {
						$first_socid = $invoice->socid;
						// Retrieve thirdparty info for the first document to populate the bank line
						$invoice->fetch_thirdparty();
						$emitter_name = is_object($invoice->thirdparty) ? $invoice->thirdparty->name : '';
					} elseif ($first_socid !== $invoice->socid) {
						return $this->rollbackFail(__METHOD__ . ": Documents from different third parties detected.");
					}

					$valid_amounts[$doc_id] = $amount;
					$invoices[$doc_id] = $invoice;
				}

				// Multicurrency: the invoices must all be in the local currency of the transaction, or none of them
				if (!class_exists('QontoMulticurrency')) dol_include_once('/qontosync/class/reconciliation/qontomulticurrency.class.php', 'QontoMulticurrency');
				$mc = new QontoMulticurrency($this->db);
				$mc_check = $mc->prepare($invoices, $valid_amounts, $qonto_trx);
				if ($mc_check === QontoMulticurrency::MIXED) {
					return $this->rollbackFail(__METHOD__ . ": Error, mixed currency documents detected in the same reconciliation batch.");
				}
				if ($mc_check === QontoMulticurrency::ALL) {
					$multicurrency = $mc;
				}

				if ($exact) {
					// In the currency of the invoice too, as when it is suggested
					$local_amount = $doc_cfg['sign'] * QontoTransaction::signedLocalAmount($qonto_trx);
					foreach ($invoices as $doc_id => $invoice) {
						if (!self::isSameAmount($invoice->getRemainToPay(), $valid_amounts[$doc_id])
							&& ($multicurrency === null || !self::isSameAmount($invoice->getRemainToPay(1), $local_amount))) {
							return $this->rollbackFail(__METHOD__ . ": The remain to pay of invoice " . (int) $doc_id . " is no longer the amount of the transaction.", LOG_WARNING);
						}
					}
				}
				break;

			case 'vat':
			case 'social':
			case 'salary':
			case 'expense':
				$doc = $this->fetchPayableDoc($type, (int) $doc_id);
				if ($doc === null) return $this->rollbackFail();

				if ($exact) {
					if (!class_exists('QontoRepository')) dol_include_once('/qontosync/class/qontorepository.class.php', 'QontoRepository');
					$remain = $doc instanceof ExpenseReport
						? QontoRepository::remainToPay((float) $doc->total_ttc, $doc->getSumPayments())
						: QontoRepository::remainToPay((float) $doc->amount, $doc->getSommePaiement());
					if (!self::isSameAmount($remain, $amount)) {
						return $this->rollbackFail(__METHOD__ . ": The remain to pay of document " . (int) $doc_id . " (" . $type . ") is no longer the amount of the transaction.", LOG_WARNING);
					}
				}

				// The sign is kept: money received (a VAT credit, a refund) is a negative payment
				$valid_amounts = [$doc_id => $amount];
				break;

			default:
				return $this->rollbackFail();
		}

		// Global payment
		if ($type !== 'bank') {
			$payment = $this->newPayment($type);

			// Properties common to all payments

			// 1. Bank account assignment (according to the classes)
			$payment->fk_account = $this->account->id;
			$payment->fk_bank = $this->account->id;

			// 2. Massive assignment of payment method to counter "OperNotDefined"
			$payment_mode = QontoTransaction::paymentModeId($qonto_trx);
			$payment->paiementid = $payment_mode;       // For Customer/Supplier Invoices
			$payment->paiementtype = $payment_mode;     // For VAT
			$payment->fk_typepayment = $payment_mode;   // For Salaries, Social Charges and Expense Reports

			$payment->datepaye = $settled_at;
			$payment->datep = $settled_at; // Specifically required by PaymentExpenseReport and PaymentSalary
			$payment->num_payment = QontoTransaction::paymentNumber($qonto_trx);
			$payment->amounts = $valid_amounts;

			// Bank line label: "(<translation key>)" alone, as Dolibarr labels its own payments (the documents are in the bank line links)
			$bank_label = $doc_cfg['bank_label'];
			if ($type === 'cinv' && QontoTransaction::isDebit($qonto_trx)) {
				$bank_label = '(CustomerInvoicePaymentBack)'; // Refund of a credit note
			}

			// Specificity for single-document payment classes that ignore array keys in create()
			reset($valid_amounts);
			$first_doc_id = key($valid_amounts);

			if ($doc_cfg['link_field'] !== null) {
				$payment->{$doc_cfg['link_field']} = $first_doc_id;
			}

			// Dolibarr payment creation (arg 1 = auto close document)
			// Not for invoices in currency: Dolibarr closes them on the remain to pay in the main currency, closed below instead
			if ($payment->create($user, $multicurrency === null ? 1 : 0) <= 0) return $this->rollbackFail(__METHOD__ . ": Error creating the payment.");

			// Multicurrency: impute the amounts in the invoice currency on the payment and close the invoices paid in their currency
			if ($multicurrency !== null && $multicurrency->imputeAndClose($doc_cfg, (int) $payment->id, $user) < 0) return $this->rollbackFail();

			// Push the newly created payment into the bank entries (AccountLine)
			$bank_line = $payment->addPaymentToBank(
				$user,
				$doc_cfg['payment_str'],
				$bank_label,
				$this->account->id,
				$emitter_name,
				QontoTransaction::counterpartyBank($qonto_trx)
			);

			// Workaround: addPaymentToBank() of single-document payment classes (VAT, social, salary, expense) returns 1 instead of the ID of the created bank line
			if ($doc_cfg['single'] && $bank_line == 1) {
				$payment->fetch($payment->id);
				$bank_line = $payment->fk_bank;
			}
			if ($bank_line <= 0) return $this->rollbackFail(__METHOD__ . ": Error pushing payment to the bank.");

			// Update the created bank line with the Qonto information and link it
			$line = $this->fetchOwnBankLine((int) $bank_line);
			if ($line === null) return $this->rollbackFail();

			// The label stays the one given to addPaymentToBank()
			$line->datev = $settled_at;
			$line->dateo = QontoTransaction::emittedAt($qonto_trx);
			if ($line->update($user) <= 0) return $this->rollbackFail(__METHOD__ . ": Error updating bank line.");

			if ($this->linkTransaction($bank_line, QontoTransaction::id($qonto_trx), qontosyncStatementRef($settled_at)) < 0) return $this->rollbackFail();

			// Expense report: Dolibarr doesn't close it automatically, so we do it once nothing is left to pay.
			if ($doc instanceof ExpenseReport) {
				$already_paid = $doc->getSumPayments();
				// The integer -1 is an error: a negative total (refunds) comes as a string
				if ($already_paid === -1) return $this->rollbackFail(__METHOD__ . ": Error reading the payments of the expense report.");

				$remain = (float) price2num($doc->total_ttc - $already_paid, 'MT');
				if ($remain <= 0 && $doc->setPaid($doc->id, $user) < 0) return $this->rollbackFail();
			}
		}

		$this->db->commit();
		dol_syslog(__METHOD__ . ": Transaction Qonto ID (" . $log_qonto_id . ") matched successfully.", LOG_INFO);
		return 1;
	}
}