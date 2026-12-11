<?php
/*
 * QontoSync dolibarr module 
 * @file       class/qontorepository.class.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

if (!trait_exists('QontoAccountTrait')) dol_include_once('/qontosync/class/bankaccount/qontoaccount.trait.php');

/**
 * SECURITY WARNING - SQL INJECTIONS
 * As this module relies on standard Dolibarr $db abstraction (no prepared statements),
 * ANY dynamic variable injected in SQL strings MUST strictly follow these rules:
 * - Numerical IDs MUST be casted to integer: (int)$id
 * - Strings MUST be escaped: $this->db->escape($string)
 * - Arrays/Lists MUST be validated before implode()
 */

class QontoRepository
{
   	use QontoAccountTrait;

    /** @var DoliDB */
    private $db;

	/**
	 * Document types read by getUnpaidDocuments() and getLinkedDetails()
	 *
	 * - module:        Dolibarr module required (isModEnabled()), see getUnpaidDocuments()
	 * - table:         document table
	 * - element:       element passed to getEntity()
	 * - class:         document class and its file (relative to DOL_DOCUMENT_ROOT), used to build the link
	 * - label_field:   column holding the label of the document
	 * - escape_label:  true if getNomUrl() prints the label without escaping it
	 * - amount_field:  column holding the total amount of the document
	 * - date_field:    column holding the date of the document, compared to QONTOSYNC_MAX_MONTHS
	 * - default_label: translation key of the label of a document whose label is empty (optional), in both methods
	 * - label_method:  method building the label of the unpaid documents from their row (optional)
	 * - unpaid_filter: SQL condition on the document (alias d) selecting the documents not paid yet
	 * - invoice:       true for invoices: remain to pay read with getRemainToPay(), multicurrency, third party and invoice type
	 * - sum_method:    method of the document class returning the total of its payments (documents other than invoices)
	 * - fields:        other columns of the document read by getUnpaidDocuments() and not returned
	 * - extra_fields:  other columns of the document returned as is by getUnpaidDocuments() and getLinkedDetails()
	 * - join:          table joined to the document (alias j) by the document column fk, with its columns read (column => alias)
	 * - payment_str:   type of the bank line URL (bank_url.type) pointing to a payment of this document type
	 * - payment_link_table:      table holding the amount paid on each document, with its payment and document foreign keys
	 *                            (payment_link_fk_payment, payment_link_fk_doc; rowid when it is the payment table itself)
	 */
	private const DOC_TYPES = array(
		'cinv' => array(
			'module' => 'facture', 'table' => 'facture', 'element' => 'facture',
			'class' => 'Facture', 'class_file' => '/compta/facture/class/facture.class.php',
			'label_field' => 'ref', 'escape_label' => false, 'amount_field' => 'total_ttc', 'date_field' => 'datef',
			'unpaid_filter' => 'd.fk_statut = 1 AND d.paye = 0', 'invoice' => true,
			'fields' => array('type'), 'extra_fields' => array(),
			'join' => array('table' => 'societe', 'fk' => 'fk_soc', 'fields' => array('nom' => 'thirdparty_name')),
			'payment_str' => 'payment',
			'payment_link_table' => 'paiement_facture', 'payment_link_fk_payment' => 'fk_paiement', 'payment_link_fk_doc' => 'fk_facture',
		),
		'sinv' => array(
			'module' => 'fournisseur', 'table' => 'facture_fourn', 'element' => 'facture_fourn',
			'class' => 'FactureFournisseur', 'class_file' => '/fourn/class/fournisseur.facture.class.php',
			'label_field' => 'ref', 'escape_label' => false, 'amount_field' => 'total_ttc', 'date_field' => 'datef',
			'unpaid_filter' => 'd.fk_statut = 1 AND d.paye = 0', 'invoice' => true,
			'fields' => array('type'), 'extra_fields' => array('ref_supplier'),
			'join' => array('table' => 'societe', 'fk' => 'fk_soc', 'fields' => array('nom' => 'thirdparty_name')),
			'payment_str' => 'payment_supplier',
			'payment_link_table' => 'paiementfourn_facturefourn', 'payment_link_fk_payment' => 'fk_paiementfourn', 'payment_link_fk_doc' => 'fk_facturefourn',
		),
		'vat' => array(
			'module' => 'tax', 'table' => 'tva', 'element' => 'tva',
			'class' => 'Tva', 'class_file' => '/compta/tva/class/tva.class.php',
			'label_field' => 'label', 'escape_label' => true, 'amount_field' => 'amount', 'date_field' => 'datev',
			'default_label' => 'VAT',
			'unpaid_filter' => 'd.paye = 0', 'invoice' => false, 'sum_method' => 'getSommePaiement',
			'fields' => array(), 'extra_fields' => array(),
			'payment_str' => 'payment_vat',
			'payment_link_table' => 'payment_vat', 'payment_link_fk_payment' => 'rowid', 'payment_link_fk_doc' => 'fk_tva',
		),
		'social' => array(
			'module' => 'tax', 'table' => 'chargesociales', 'element' => 'tax',
			'class' => 'ChargeSociales', 'class_file' => '/compta/sociales/class/chargesociales.class.php',
			'label_field' => 'libelle', 'escape_label' => true, 'amount_field' => 'amount', 'date_field' => 'date_ech',
			'default_label' => 'SocialContribution',
			'unpaid_filter' => 'd.paye = 0', 'invoice' => false, 'sum_method' => 'getSommePaiement',
			'fields' => array(), 'extra_fields' => array(),
			'payment_str' => 'payment_sc',
			'payment_link_table' => 'paiementcharge', 'payment_link_fk_payment' => 'rowid', 'payment_link_fk_doc' => 'fk_charge',
		),
		'salary' => array(
			'module' => 'salaries', 'table' => 'salary', 'element' => 'salary',
			'class' => 'Salary', 'class_file' => '/salaries/class/salary.class.php',
			'label_field' => 'label', 'escape_label' => true, 'amount_field' => 'amount', 'date_field' => 'dateep',
			'default_label' => 'Salary', 'label_method' => 'salaryLabel',
			'unpaid_filter' => 'd.paye = 0', 'invoice' => false, 'sum_method' => 'getSommePaiement',
			'fields' => array('datesp'), 'extra_fields' => array(),
			'join' => array('table' => 'user', 'fk' => 'fk_user', 'fields' => array('lastname' => 'lastname', 'firstname' => 'firstname')),
			'payment_str' => 'payment_salary',
			'payment_link_table' => 'payment_salary', 'payment_link_fk_payment' => 'rowid', 'payment_link_fk_doc' => 'fk_salary',
		),
		'expense' => array(
			'module' => 'expensereport', 'table' => 'expensereport', 'element' => 'expensereport',
			'class' => 'ExpenseReport', 'class_file' => '/expensereport/class/expensereport.class.php',
			'label_field' => 'ref', 'escape_label' => false, 'amount_field' => 'total_ttc', 'date_field' => 'date_debut',
			'unpaid_filter' => 'd.fk_statut = 5', 'invoice' => false, 'sum_method' => 'getSumPayments',
			'fields' => array(), 'extra_fields' => array(),
			'payment_str' => 'payment_expensereport',
			'payment_link_table' => 'payment_expensereport', 'payment_link_fk_payment' => 'rowid', 'payment_link_fk_doc' => 'fk_expensereport',
		),
	);

    /**
     * Constructor
     *
     * @param DoliDB|null $db Database handler
     */
	public function __construct(DoliDB $db, $accountOrId = null)
	{
		$this->db = $db;
		if ($accountOrId !== null) $this->initAccount($accountOrId);
	}

	/**
	 * Retrieve unpaid documents (Customers/Suppliers invoices/credit notes, VAT, social contributions, salaries, expense reports)
	 * dated within the last QONTOSYNC_MAX_MONTHS months.
	 * Array will not return the total amount but the remain amount to pay
	 *
	 * @param string $type Document type ('all' or a key of DOC_TYPES: 'cinv', 'sinv', 'vat', 'social', 'salary', 'expense')
	 * @return array Multidimensional array with unpaid documents, by type (keys of DOC_TYPES)
	 */
	public function getUnpaidDocuments($type = 'all'): array
	{
		$documents = array_fill_keys(array_keys(self::DOC_TYPES), []);

		// Dynamic boundary recovery
		$max_months = getDolGlobalInt('QONTOSYNC_MAX_MONTHS', 24);
		if ($max_months <= 0) {
		    $max_months = 24; // Safety value (fallback)
		}

		// Calculating the deadline (-X months from today)
		$date_limit = $this->db->idate(strtotime("-" . $max_months . " months"));

		foreach (self::DOC_TYPES as $doc_type => $cfg) {
			if (($type === 'all' || $type === $doc_type) && isModEnabled($cfg['module'])) {
				$documents[$doc_type] = $this->fetchUnpaidDocuments($cfg, $date_limit);
			}
		}

		return $documents;
	}

	/**
	 * Retrieve the unpaid documents of one type dated on or after a date
	 *
	 * @param array  $cfg        Document type (value of DOC_TYPES)
	 * @param string $date_limit Oldest date of the documents, as returned by $db->idate()
	 * @return array             Unpaid documents (objects), see getUnpaidDocuments()
	 */
	private function fetchUnpaidDocuments(array $cfg, string $date_limit): array
	{
		global $conf, $langs;

		$multicurrency = $cfg['invoice'] && isModEnabled('multicurrency');

		$sql = "SELECT d.rowid, d." . $cfg['label_field'] . " as label, d." . $cfg['amount_field'] . " as amount, d." . $cfg['date_field'] . " as doc_date";
		foreach (array_merge($cfg['fields'], $cfg['extra_fields']) as $field) {
			$sql .= ", d." . $field;
		}
		if ($multicurrency) {
			$sql .= ", d.multicurrency_code, d.multicurrency_total_ttc";
		}
		if (isset($cfg['join'])) {
			foreach ($cfg['join']['fields'] as $field => $alias) {
				$sql .= ", j." . $field . " as " . $alias;
			}
		}
		$sql .= " FROM " . $this->db->prefix() . $cfg['table'] . " as d";
		if (isset($cfg['join'])) {
			$sql .= " LEFT JOIN " . $this->db->prefix() . $cfg['join']['table'] . " as j ON d." . $cfg['join']['fk'] . " = j.rowid";
		}
		$sql .= " WHERE d.entity IN (" . getEntity($cfg['element']) . ") AND " . $cfg['unpaid_filter'];
		$sql .= " AND d." . $cfg['date_field'] . " >= '" . $date_limit . "'";

		$resql = $this->db->query($sql);
		if (!$resql) {
			return [];
		}

		$class = $cfg['class'];
		if (!class_exists($class)) require_once DOL_DOCUMENT_ROOT . $cfg['class_file'];
		$doc = new $class($this->db);

		$documents = [];
		while ($obj = $this->db->fetch_object($resql)) {
			$doc->id = (int) $obj->rowid;

			if ($cfg['invoice']) {
				$doc->total_ttc = $obj->amount;
				$doc->type = $obj->type;
				$remain = $doc->getRemainToPay();
			} else {
				$remain = self::remainToPay((float) $obj->amount, $doc->{$cfg['sum_method']}());
			}
			if ($remain == 0) {
				continue;
			}

			$label = (string) $obj->label;
			if (empty($label) && isset($cfg['default_label'])) {
				$label = $langs->transnoentities($cfg['default_label']);
			}
			if (isset($cfg['label_method'])) {
				$label = $this->{$cfg['label_method']}($label, $obj);
			}
			$doc->ref = $cfg['escape_label'] ? dol_escape_htmltag($label) : $label; // Text of the link, not escaped by getNomUrl()

			$document = array(
				'rowid'    => $obj->rowid,
				'label'    => $label,
				'link'     => $doc->getNomUrl(notooltip: 1),
				'amount'   => $remain,
				'datev'    => $this->db->jdate($obj->doc_date),
				'inv_type' => 0
			);

			if ($cfg['invoice']) {
				// If multicurrency is enabled
				$mc_code = $multicurrency ? $obj->multicurrency_code : '';
				if ($mc_code && $mc_code != $conf->currency) {
					$doc->multicurrency_total_ttc = $obj->multicurrency_total_ttc;
					$mc_remain = (float) $doc->getRemainToPay(1);
				} else {
					$mc_remain = $remain;
				}

				$document['mc_amount'] = $mc_remain;
				$document['mc_code'] = $mc_code;
				$document['thirdparty'] = $obj->thirdparty_name;
				$document['inv_type'] = (int) $obj->type;
			}
			foreach ($cfg['extra_fields'] as $field) {
				$document[$field] = $obj->$field;
			}

			$documents[] = (object) $document;
		}
		$this->db->free($resql);

		return $documents;
	}

	/**
	 * Label of an unpaid salary: "Label - Firstname Lastname (start - end)"
	 *
	 * @param string $label Label of the salary
	 * @param object $obj   Salary row read by fetchUnpaidDocuments() (datesp, doc_date, firstname, lastname)
	 * @return string       Label, not escaped
	 */
	private function salaryLabel(string $label, object $obj): string
	{
		$start = dol_print_date($this->db->jdate($obj->datesp), 'day');
		$end = dol_print_date($this->db->jdate($obj->doc_date), 'day');
		$name = trim($obj->firstname . ' ' . $obj->lastname);

		if (!empty($name)) {
			$label .= " - " . $name;
		}

		return $label . " (" . $start . " - " . $end . ")";
	}

	/**
	 * What is left to pay on a VAT declaration, a social contribution, a salary or an expense report
	 *
	 * @param float            $amount       Amount of the document (negative for a VAT credit)
	 * @param float|int|string $already_paid Total of its payments, as returned by getSommePaiement() or getSumPayments():
	 *                                       the integer -1 is an error (a total of -1 is a string or a float)
	 * @return float                         Remain to pay, with the sign of the document; 0 if it is fully paid or
	 *                                       overpaid, or if its payments could not be read
	 */
	public static function remainToPay(float $amount, $already_paid): float
	{
		if ($already_paid === -1) {
			return 0.0;
		}

		$remain = (float) price2num($amount - (float) $already_paid, 'MT');

		return $remain * $amount > 0 ? $remain : 0.0;
	}

	/**
     * Retrieve unlinked bank lines for a specific bank account
     *
     * @return array Array of unlinked bank lines objects
     */
    public function getUnlinkedBankLines(): array
    {
		if (!$this->isAccountAllowed()) {
			return [];
		}

        $unlinked_bank_lines = [];

        $sql_bank = "SELECT b.rowid, b.amount, b.label, b.datev ";
        $sql_bank .= "FROM " . $this->db->prefix() . "bank as b ";
        $sql_bank .= "LEFT JOIN " . $this->db->prefix() . "bank_extrafields as ef ON ef.fk_object = b.rowid ";
        $sql_bank .= "WHERE b.fk_account = " . (int) $this->account->id . " ";
        $sql_bank .= "AND (ef.qonto_id IS NULL OR ef.qonto_id = '')";
        
        $resql_bank = $this->db->query($sql_bank);
        if ($resql_bank) {
            while ($obj = $this->db->fetch_object($resql_bank)) {
                $unlinked_bank_lines[] = clone $obj;
            }
            $this->db->free($resql_bank);
        }

        return $unlinked_bank_lines;
    }

	/**
     * Fetch linked Qonto IDs from the database for a specific bank account.
     *
     * @param string|null $qonto_id
     * @return array|false Associative array [qonto_id => fk_object, -1 if linked to several bank lines], false on error
     */
    public function getLinkedQontoIds(?string $qonto_id = null): array|false
    {
        if (!$this->isAccountAllowed()) {
            return false;
        }

        $sql = "SELECT ef.qonto_id, ef.fk_object ";
        $sql .= "FROM " . $this->db->prefix() . "bank_extrafields as ef ";
        $sql .= "JOIN " . $this->db->prefix() . "bank as b ON ef.fk_object = b.rowid ";
        $sql .= "WHERE b.fk_account = " . (int) $this->account->id . " ";
        
        if ($qonto_id !== null) {
            $sql .= "AND ef.qonto_id = '" . $this->db->escape($qonto_id) . "'";
        } else {
            $sql .= "AND ef.qonto_id IS NOT NULL AND ef.qonto_id != ''";
        }

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog(__METHOD__ . ": Unable to read the linked Qonto transactions", LOG_ERR);
            return false;
        }

        $results = [];
        while ($obj = $this->db->fetch_object($resql)) {
            if (!isset($results[$obj->qonto_id])) {
                $results[$obj->qonto_id] = $obj->fk_object;
            } else {
                $results[$obj->qonto_id] = -1; 
            }
        }
        $this->db->free($resql);
        
        return $results;
    }
    
    /**
     * Retrieve details of documents linked to a bank entry
     *
     * @return array Array of linked documents details
     */
    public function getLinkedDetails(int $bank_line_id): array
    {
		if (!$this->isAccountAllowed()) {
			return [];
		}

        $details = [];
        
        // Searches for payments associated with this bank line
        $sql = "SELECT url_id, type FROM " . $this->db->prefix() . "bank_url WHERE fk_bank = " . (int) $bank_line_id;
        $res = $this->db->query($sql);
        
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                // Trace the payment back to the corresponding documents
                foreach (self::DOC_TYPES as $doc_type => $cfg) {
                    if ($obj->type == $cfg['payment_str']) {
                        $details = array_merge($details, $this->fetchPaidDocuments($doc_type, $cfg, (int) $obj->url_id));
                        break;
                    }
                }
            }
            $this->db->free($res);
        }
        
        // Looking for Miscellaneous Payments (Direct link via fk_bank)
        $sql_var = "SELECT rowid as payment_id, label as ref, amount, 'various' as doc_type 
                    FROM " . $this->db->prefix() . "payment_various 
                    WHERE fk_bank = " . (int) $bank_line_id;
        $res_var = $this->db->query($sql_var);
        
        if ($res_var) {
            if (!class_exists('PaymentVarious')) require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/paymentvarious.class.php';
            $various = new PaymentVarious($this->db);
            while ($doc = $this->db->fetch_object($res_var)) {
                $various->id = (int) $doc->payment_id;
                $various->ref = dol_escape_htmltag($doc->ref); // Text of the link, not escaped by getNomUrl()
                $doc->link = $various->getNomUrl(notooltip: 1);
                $details[] = clone $doc;
            }
            $this->db->free($res_var);
        }
        
        return $details;
    }

	/**
	 * Retrieve the documents paid by a payment
	 *
	 * @param string $type       Document type (key of DOC_TYPES)
	 * @param array  $cfg        Document type (value of DOC_TYPES)
	 * @param int    $payment_id Payment ID
	 * @return array             Documents (objects rowid, ref, amount paid, doc_type, payment_id, link and the extra_fields)
	 */
	private function fetchPaidDocuments(string $type, array $cfg, int $payment_id): array
	{
		global $langs;

		$sql = "SELECT d.rowid, d." . $cfg['label_field'] . " as ref, p.amount, p." . $cfg['payment_link_fk_payment'] . " as payment_id";
		foreach ($cfg['extra_fields'] as $field) {
			$sql .= ", d." . $field;
		}
		$sql .= " FROM " . $this->db->prefix() . $cfg['payment_link_table'] . " as p";
		$sql .= " JOIN " . $this->db->prefix() . $cfg['table'] . " as d ON p." . $cfg['payment_link_fk_doc'] . " = d.rowid";
		$sql .= " WHERE p." . $cfg['payment_link_fk_payment'] . " = " . $payment_id;

		$resql = $this->db->query($sql);
		if (!$resql) {
			return [];
		}

		$class = $cfg['class'];
		if (!class_exists($class)) require_once DOL_DOCUMENT_ROOT . $cfg['class_file'];
		$document = new $class($this->db);

		$documents = [];
		while ($doc = $this->db->fetch_object($resql)) {
			$doc->doc_type = $type;
			if (empty($doc->ref) && isset($cfg['default_label'])) {
				$doc->ref = $langs->transnoentities($cfg['default_label']);
			}
			$document->id = (int) $doc->rowid;
			$document->ref = $cfg['escape_label'] ? dol_escape_htmltag($doc->ref) : $doc->ref; // Text of the link, not escaped by getNomUrl()
			$doc->link = $document->getNomUrl(notooltip: 1);
			$documents[] = clone $doc;
		}
		$this->db->free($resql);

		return $documents;
	}

    /**
	 * Retrieve Dolibarr opening and closing balances for each month of a given year
	 *
	 * @param int $year Year to analyze
	 * @return array Array of months (1 to 12) with opening and closing balances
	 */
    public function getMonthlyBalances(int $year): array
    {
        if (empty($year)) {
            dol_syslog(__METHOD__ . ": Error on input parameters", LOG_ERR);
            return array();
        }

		if (!$this->isAccountAllowed()) {
			return [];
		}

        $balances = [];

        for ($m = 1; $m <= 12; $m++) {
            // Defining the month's boundaries
            $filter_start_month = sprintf("%04d-%02d-01", $year, $m);
            $filter_end_month = strtotime(date("Y-m-t 23:59:59", strtotime($filter_start_month)));

             // 1. OPENING balance for the month (Balance as of the day before the 1st of the month)
            $veille_start = strtotime(date("Y-m-d 23:59:59", strtotime("-1 day", strtotime($filter_start_month))));
            $opening = $this->account->solde(1, $veille_start, 'datev');

            // 2. Month-end CLOSING balance (Balance as of the last day of the month)
            $closing = $this->account->solde(1, $filter_end_month, 'datev');

            $balances[$m] = array(
                'opening' => (float) $opening,
                'closing' => (float) $closing
            );
        }

        return $balances;
    }

    /**
     * Retrieve the bank accounts of the allowed entities with the ID of the Qonto bank account they are linked to.
     *
     * @return array<int,object>|false Objects (rowid, ref, label, iban, bic, status, currency_code, qonto_account_id) keyed
     *                                 by bank account ID, ordered by label; false on SQL error (the extrafield
     *                                 qonto_account_id is missing until the module is enabled again)
     * @phpstan-impure Reads the database: two calls can give different results
     */
    public function getBankAccountsWithQontoLink()
    {
        $sql = "SELECT ba.rowid, ba.ref, ba.label, ba.iban_prefix as iban, ba.bic, ba.clos as status, ba.currency_code, ef.qonto_account_id";
        $sql .= " FROM " . $this->db->prefix() . "bank_account as ba";
        $sql .= " LEFT JOIN " . $this->db->prefix() . "bank_account_extrafields as ef ON ef.fk_object = ba.rowid";
        $sql .= " WHERE ba.entity IN (" . getEntity('bank_account') . ")";
        $sql .= " ORDER BY ba.label";

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog(__METHOD__ . ": Unable to read the bank accounts", LOG_ERR);
            return false;
        }

        $accounts = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $obj->qonto_account_id = (string) $obj->qonto_account_id;
            $accounts[(int) $obj->rowid] = $obj;
        }
        $this->db->free($resql);

        return $accounts;
    }

    /**
     * Retrieve the IDs of the bank accounts of the allowed entities that are linked to a Qonto bank account.
     *
     * @return int[]|false Bank account IDs, false on SQL error
     */
    public function getLinkedBankAccountIds()
    {
        $sql = "SELECT ba.rowid";
        $sql .= " FROM " . $this->db->prefix() . "bank_account as ba";
        $sql .= " INNER JOIN " . $this->db->prefix() . "bank_account_extrafields as ef ON ef.fk_object = ba.rowid";
        $sql .= " WHERE ba.entity IN (" . getEntity('bank_account') . ")";
        $sql .= " AND ef.qonto_account_id IS NOT NULL AND ef.qonto_account_id <> ''";

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog(__METHOD__ . ": Unable to read the linked bank accounts", LOG_ERR);
            return false;
        }

        $ids = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $ids[] = (int) $obj->rowid;
        }
        $this->db->free($resql);

        return $ids;
    }

    /**
     * Clear the link between a Dolibarr bank account and its Qonto bank account (extrafield qonto_account_id set to NULL).
     * The caller must have checked that the bank account belongs to an allowed entity.
     *
     * @param  int  $accountId Dolibarr bank account ID
     * @return bool            True on success (also when the bank account had no link), false on SQL error
     */
    public function clearQontoAccountLink(int $accountId): bool
    {
        $sql = "UPDATE " . $this->db->prefix() . "bank_account_extrafields";
        $sql .= " SET qonto_account_id = NULL";
        $sql .= " WHERE fk_object = " . (int) $accountId;

        if (!$this->db->query($sql)) {
            dol_syslog(__METHOD__ . ": Unable to clear the Qonto link of bank account " . (int) $accountId, LOG_ERR);
            return false;
        }

        return true;
    }
}
