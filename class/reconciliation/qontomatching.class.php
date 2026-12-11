<?php
/*
 * QontoSync dolibarr module 
 * @file       class/reconciliation/qontomatching.class.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

if (!trait_exists('QontoAccountTrait')) dol_include_once('/qontosync/class/bankaccount/qontoaccount.trait.php');
if (!class_exists('QontoTransaction')) dol_include_once('/qontosync/class/reconciliation/qontotransaction.class.php', 'QontoTransaction');
if (!function_exists('qontosyncStatementRef')) dol_include_once('/qontosync/lib/qontosync.lib.php');

class QontoMatching
{
	use QontoAccountTrait;

    /** @var DoliDB */
    private $db;
    /** @var array */
	private $links_cache = []; // PHP cache to store already linked Qonto IDs
	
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
	 * Load existing links into the PHP cache for a given bank account.
	 *
	 * @param bool $force_reload
	 * @return int 1 on success, -1 on error
	 */
	public function loadLinksCache(bool $force_reload = false)
	{
		if (!$this->isAccountAllowed()) {
			return -1;
		}

		if ($force_reload || !isset($this->links_cache[$this->account->id])) {
			if (!class_exists('QontoRepository')) dol_include_once('/qontosync/class/qontorepository.class.php', 'QontoRepository');
            $qontoRepo = new QontoRepository($this->db, $this->account);
			$links = $qontoRepo->getLinkedQontoIds();
			if ($links === false) {
				return -1;
			}
			$this->links_cache[$this->account->id] = $links;
		}

		return 1;
	}

	/**
	 * Verify if a transaction is already linked.
	 *
	 * @param string $qonto_id Qonto transaction ID
	 * @param bool $cache Set to false to force a real-time database query
	 * @return int linked_rowid if linked, 0 if not linked, -1 if linked to several bank lines, -2 on error
	 */
	public function isLinked(string $qonto_id, bool $cache = true)
	{
		if (empty($qonto_id)) {
			dol_syslog(__METHOD__ . ": Error on input parameters", LOG_ERR);
			return -2;
		}

		if (!$this->isAccountAllowed()) {
			return -2;
		}
		
		// CACHE Mode: Used for batch processing and listing to avoid N+1 query overhead
		if ($cache) {
			if ($this->loadLinksCache() < 0) {
				return -2;
			}
			return isset($this->links_cache[$this->account->id][$qonto_id]) ? $this->links_cache[$this->account->id][$qonto_id] : 0;
		
		// REALTIME Mode: Used during insert/update to strictly avoid race conditions
		} else {
			if (!class_exists('QontoRepository')) dol_include_once('/qontosync/class/qontorepository.class.php', 'QontoRepository');
            $qontoRepo = new QontoRepository($this->db, $this->account);
			$result = $qontoRepo->getLinkedQontoIds($qonto_id);
			if ($result === false) {
				return -2;
			}
			return isset($result[$qonto_id]) ? $result[$qonto_id] : 0;
		}
	}

	/**
	 * Match Qonto transactions with their Dolibarr counterparts (link status, bank lines, unpaid documents)
	 *
	 * @param array $transactions Qonto transactions array
	 * @return array|false Array transactions with trx status and linked_rowid or trx_status = "ErrorTooManyTrx" or trx_status = "unlinked" with trx array,
	 *                     false if the existing links cannot be read
	 */
	public function matchTransactions(array $transactions): array|false
	{
		global $conf;

		if (empty($transactions) || !is_array($transactions)) {
			dol_syslog(__METHOD__ . ": Error on input parameters", LOG_ERR);
			return [];
		}

		if (!$this->isAccountAllowed()) {
			return [];
		}
		
		if (!class_exists('QontoRepository')) dol_include_once('/qontosync/class/qontorepository.class.php', 'QontoRepository');
		$qontoRepo = new QontoRepository($this->db, $this->account);
		
		/**
		* Items will be loaded only if at least one transaction is unlinked
		*/
		$unlinked_bank_lines = [];
		$unpaid_c_invoices = [];
		$unpaid_s_invoices = [];
		$unpaid_vat	= [];
		$unpaid_social = [];
		$unpaid_salary = [];
		$unpaid_expense = [];
		$items_loaded = false;
		
		$entries = [];
		
		// Load tolerance setting from configuration (default to 7 days if not set)
		$tolerance_days = getDolGlobalInt('QONTOSYNC_TOLERANCE_DAYS', 7);
		
		// 1. Pre-load the links cache for the whole account
		if ($this->loadLinksCache() < 0) {
			return false;
		}

		foreach($transactions as $t) {
			$qonto_id = QontoTransaction::id($t);
			if ($qonto_id === '') {
				continue;
			}
			
			$t['linked_rowid'] = 0;
			$t['trx'] = [];
			
			// Signed amounts (negative for a debit), compared with the Dolibarr amounts
			$qonto_amount = QontoTransaction::signedAmount($t);
			$qonto_local_amount = QontoTransaction::signedLocalAmount($t);
			$qonto_local_currency = QontoTransaction::localCurrency($t);

			// Verify if transaction is already linked using the cached data
			$link_status = $this->isLinked($qonto_id);
			
			if ($link_status === -1) {
				$t["trx_status"] = "errorTooManyTrx";
			} elseif ($link_status > 0) {
				$t["linked_rowid"] = (int) $link_status;
				$t["trx_status"] = "linked";
			} else {
				$t["trx_status"] = "unlinked";
				
				// Lazy load unpaid items ONCE if not already loaded only if unlinked transaction exist
				if (!$items_loaded) {
                    $unlinked_bank_lines = $qontoRepo->getUnlinkedBankLines();
                    $unpaid_docs = $qontoRepo->getUnpaidDocuments('all');
                  
                    $unpaid_c_invoices = $unpaid_docs['c_invoices'];
                    $unpaid_s_invoices = $unpaid_docs['s_invoices'];
                    $unpaid_vat        = $unpaid_docs['vat'];
                    $unpaid_social     = $unpaid_docs['social'];
                    $unpaid_salary     = $unpaid_docs['salary'];  
                    $unpaid_expense    = $unpaid_docs['expense']; 
                  
                    $items_loaded = true;
                }
								
				// Compare transactions with unlinked bank lines (only when the settlement date is known)
				$settled_at = QontoTransaction::settledAt($t);
				if ($settled_at !== null) {
					// Normalize Qonto date to midnight to calculate full days difference
					$qonto_time = strtotime(date('Y-m-d', $settled_at));

					foreach ($unlinked_bank_lines as $b_line) {
						// Normalize Dolibarr bank line date to midnight
						$bank_time = strtotime(date('Y-m-d', $this->db->jdate($b_line->datev)));

						// Calculate the absolute difference in days (86400 seconds = 1 day)
						$diff_days = abs($qonto_time - $bank_time) / 86400;

						// Check if the amount matches AND if it falls within the tolerance range parameter
						if ($diff_days <= $tolerance_days && price2num((float) $b_line->amount, 'MT') == price2num($qonto_amount, 'MT')) {
							$t["trx"][] = clone $b_line;
						}
					}
				}
							
				// Compare transactions amount with unpaid customers invoices amount
				$t["c_invoices"] = [];
				foreach ($unpaid_c_invoices as $c_inv) {
					$match_base = (price2num((float) $c_inv->amount, 'MT') == price2num($qonto_amount, 'MT'));

					$match_mc = false;
					if (isModEnabled('multicurrency')) {
						$match_mc = (
							!empty($c_inv->mc_code) 
							&& $c_inv->mc_code != $conf->currency 
							&& dol_strtoupper($c_inv->mc_code) === $qonto_local_currency 
							&& (price2num((float) $c_inv->mc_amount, 'MT')) == price2num($qonto_local_amount, 'MT')
						);
					}

					if ($match_base || $match_mc) {
						$t["c_invoices"][] = clone $c_inv;
					}
				}
				
				// Compare transactions amount with unpaid suppliers invoices amount
				$t["s_invoices"] = [];
				foreach ($unpaid_s_invoices as $s_inv) {
					$match_base = (-(price2num((float) $s_inv->amount, 'MT')) == price2num($qonto_amount, 'MT'));
					
					$match_mc = false;
					if (isModEnabled('multicurrency')) {
						$match_mc = (
							!empty($s_inv->mc_code) 
							&& $s_inv->mc_code != $conf->currency 
							&& dol_strtoupper($s_inv->mc_code) === $qonto_local_currency 
							&& -(price2num((float) $s_inv->mc_amount, 'MT')) == price2num($qonto_local_amount, 'MT')
						);
					}

					if ($match_base || $match_mc) {
						$t["s_invoices"][] = clone $s_inv;
					}
				}

				// Compare transactions amount with unpaid VAT
				$t["vat"] = [];
				foreach ($unpaid_vat as $vat) {
					if (-(price2num((float) $vat->amount, 'MT')) == price2num($qonto_amount, 'MT')) {
						$t["vat"][] = clone $vat;
					}
				}

				// Compare transactions amount with unpaid Social Charges (Negative)
                $t["social"] = [];
                foreach ($unpaid_social as $soc) {
                    if (-(price2num((float) $soc->amount, 'MT')) == price2num($qonto_amount, 'MT')) {
                        $t["social"][] = clone $soc;
                    }
                }
                // Compare transactions amount with unpaid Salaries (Negative)
                $t["salary"] = [];
                foreach ($unpaid_salary as $sal) {
                    if (-(price2num((float) $sal->amount, 'MT')) == price2num($qonto_amount, 'MT')) {
                        $t["salary"][] = clone $sal;
                    }
                }
                // Compare transactions amount with unpaid Expense Reports (Negative)
                $t["expense"] = [];
                foreach ($unpaid_expense as $exp) {
                    if (-(price2num((float) $exp->amount, 'MT')) == price2num($qonto_amount, 'MT')) {
                        $t["expense"][] = clone $exp;
                    }
                }
			}

			// Add entries to the list
			$entries[] = $t;
		}

		// Return the list of entries
		return $entries;
	}

	/**
	 * Prepare statements data by matching Qonto data with Dolibarr balances & VFS
	 *
	 * @param int $year
	 * @param array $transactions Raw Qonto transactions
	 * @param array $qonto_statements_raw Raw Qonto statements
	 * @return array
	 */
	public function matchStatements($year, $transactions, $qonto_statements_raw): array
	{
		global $conf;

		if (!$this->isAccountAllowed()) {
			return [];
		}

		$months_data = [];

		if (!class_exists('QontoRepository')) dol_include_once('/qontosync/class/qontorepository.class.php', 'QontoRepository');
		$qontoRepo = new QontoRepository($this->db, $this->account);

		// 1. Retrieving pure Dolibarr balances via the Repository
		$dolibarr_balances = $qontoRepo->getMonthlyBalances($year);

		// 2. Breakdown of Qonto transactions by month
		$transactions_by_month = array_fill(1, 12, array());
		if (is_array($transactions)) {
			foreach ($transactions as $t) {
				$settled_at = QontoTransaction::settledAt($t);
				if ($settled_at !== null) {
					$transactions_by_month[(int) date('n', $settled_at)][] = $t;
				}
			}
		}

		// 3. Qonto balance calculation
		$qonto_month_opening = [];
		$qonto_month_closing = [];
		for ($m = 1; $m <= 12; $m++) {
			if (!empty($transactions_by_month[$m])) {
				$month_trxs = $transactions_by_month[$m];
				
				$newest_trx = $month_trxs[0];
				$qonto_month_closing[$m] = QontoTransaction::settledBalance($newest_trx);
				
				$oldest_trx = $month_trxs[count($month_trxs) - 1];
				$oldest_balance = QontoTransaction::settledBalance($oldest_trx);
				$oldest_amount = QontoTransaction::signedAmount($oldest_trx);
				$qonto_month_opening[$m] = $oldest_balance - $oldest_amount;
			}
		}
		
		// Reports of empty months (Qonto)
		$last_known_balance = null;
		for ($m = 1; $m <= 12; $m++) {
			if (isset($qonto_month_closing[$m])) {
				$last_known_balance = $qonto_month_closing[$m];
			} elseif ($last_known_balance !== null) {
				$qonto_month_opening[$m] = $last_known_balance;
				$qonto_month_closing[$m] = $last_known_balance;
			}
		}
		$next_known_balance = null;
		for ($m = 12; $m >= 1; $m--) {
			if (isset($qonto_month_opening[$m])) {
				$next_known_balance = $qonto_month_opening[$m];
			} elseif ($next_known_balance !== null) {
				$qonto_month_opening[$m] = $next_known_balance;
				$qonto_month_closing[$m] = $next_known_balance;
			}
		}

		// 4. Qonto API statement indexing
		$indexed_statements = array();
		if (is_array($qonto_statements_raw)) {
			foreach ($qonto_statements_raw as $stmt) {
				if (!empty($stmt['period'])) {
					$indexed_statements[$stmt['period']] = $stmt;
				}
			}
		}

		// 5. Final assembly
		for ($m = 1; $m <= 12; $m++) {
			$period_key = sprintf("%02d-%04d", $m, $year);
			$month_label = dol_print_date(strtotime(sprintf("%04d-%02d-01", $year, $m)), "%B");
			$filter_start_month = sprintf("%04d-%02d-01", $year, $m);

			$has_statement_qonto = isset($indexed_statements[$period_key]);
			
			// Vérification GED
			$time_month = strtotime($filter_start_month);
			$ref_releve = qontosyncStatementRef($time_month);
			
			$expected_filename = qontosyncStatementFileName($year, $m);
			
			// Path compliant with the Dolibarr standard
			$file_path = $conf->bank->dir_output . '/' . $this->account->id . '/statement/' . $ref_releve . '/' . $expected_filename;

			$in_dolibarr = file_exists($file_path);

			$file_param = urlencode($this->account->id) . '/statement/' . urlencode($ref_releve) . '/' . urlencode($expected_filename);
			$dolibarr_url = DOL_URL_ROOT . '/document.php?modulepart=bank&file=' . $file_param;

			$months_data[$m] = array(
				'label'            => $month_label,
				'dolibarr_opening' => isset($dolibarr_balances[$m]['opening']) ? $dolibarr_balances[$m]['opening'] : 0,
				'dolibarr_closing' => isset($dolibarr_balances[$m]['closing']) ? $dolibarr_balances[$m]['closing'] : 0,
				'qonto_opening'    => isset($qonto_month_opening[$m]) ? $qonto_month_opening[$m] : 0,
				'qonto_closing'    => isset($qonto_month_closing[$m]) ? $qonto_month_closing[$m] : 0,
				'in_qonto'         => $has_statement_qonto,
				'in_dolibarr'      => $in_dolibarr,
				'dolibarr_url'     => $dolibarr_url,
				'ref_releve'       => $ref_releve,
				'statement_url'    => $has_statement_qonto ? $indexed_statements[$period_key]['file']['file_url'] : ''
			);
		}

		return $months_data;
	}
}