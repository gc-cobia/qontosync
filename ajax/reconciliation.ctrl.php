<?php
/*
 * QontoSync dolibarr module 
 * @file       ajax/reconciliation.ctrl.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

if (!trait_exists('QontoAccountTrait')) dol_include_once('/qontosync/class/bankaccount/qontoaccount.trait.php');
if (!class_exists('QontoToken')) dol_include_once('/qontosync/class/reconciliation/qontotoken.class.php', 'QontoToken');
if (!class_exists('QontoTransaction')) dol_include_once('/qontosync/class/reconciliation/qontotransaction.class.php', 'QontoTransaction');
if (!function_exists('qontosyncLogValue')) dol_include_once('/qontosync/lib/qontosync.lib.php');
 
/**
 * Controller for bank reconciliation AJAX actions.
 */
class ReconciliationController
{
    use QontoAccountTrait;
    
    /** @var DoliDB */
    private $db;
    /** @var array */
    private $data;
    /** @var array|null */
    private $accountError = null;
    
    /**
     * ReconciliationController constructor.
     * 
     * @param DoliDB $db Database handler
     */
    public function __construct(DoliDB $db, array $data = [])
    {
        $this->db = $db;
        $this->data = $data;

        $bank_rowid = (int) ($this->data['bank_rowid'] ?? 0);

        if ($bank_rowid <= 0) {
            $this->accountError = ['http_code' => 400, 'error' => 'NO_BANK_SELECTED'];
        } elseif (!$this->initAccount($bank_rowid)) {
            $this->accountError = ['http_code' => 400, 'error' => 'BANK_ACCOUNT_NOT_FOUND'];
        } elseif (!$this->isAccountAllowed()) {
            $this->accountError = ['http_code' => 403, 'error' => 'PERMISSION_DENIED'];
        } elseif (!$this->isAccountLinkedToQonto()) {
            $this->accountError = ['http_code' => 403, 'error' => 'BANK_ACCOUNT_NOT_LINKED'];
        }
    }

    /**
     * Generate a stateless HMAC-SHA256 signed token containing the minimal Qonto
     * transaction payload, bound to the current Dolibarr entity and bank account.
     *
     * @param  array  $rawTrx Raw Qonto transaction array
     * @return string         Signed token (<base64url>.<hmac>), or empty string if invalid
     */
    private function signTransaction(array $rawTrx): string
    {
        $qontoId = QontoTransaction::id($rawTrx);
        if ($qontoId === '' || empty($this->account) || $this->account->id <= 0) {
            return '';
        }

        return QontoToken::signPayload(
            'trx_v2',
            (string) ((int) $this->account->id),
            $qontoId,
            QontoTransaction::minimalPayload($rawTrx)
        );
    }

    /**
     * Verify a transaction HMAC token in constant time before decoding its payload.
     * Logs a warning when the token is not authentic (the router logs which action failed).
     *
     * @param  string     $qontoId Qonto transaction ID
     * @param  string     $token   Client-supplied signed transaction token
     * @return array|null          ['payload' => array, 'expired' => bool] if authentic, null otherwise
     */
    private function verifyTransactionToken(string $qontoId, string $token): ?array
    {
        if (empty($this->account) || $this->account->id <= 0) {
            return null;
        }

        $verified = QontoToken::verifyPayload(
            'trx_v2',
            (string) ((int) $this->account->id),
            $qontoId,
            $token
        );

        if ($verified === null) {
            dol_syslog(__METHOD__ . ": Invalid HMAC signature for Qonto transaction " . qontosyncLogValue($qontoId, 36) . " on bank account " . $this->account->id, LOG_WARNING);
        }

        return $verified;
    }

    /**
     * Resolve transaction data from a verified payload, falling back to Qonto API
     * only if the embedded payload TTL has expired.
     *
     * @param  array         $verifiedResult Result returned by verifyTransactionToken()
     * @param  QontoApi|null $api            Lazy-initialized QontoApi reference
     * @return array|null                    Transaction array ready for controller/updater, or null on error
     */
    private function resolveVerifiedTransaction(array $verifiedResult, ?QontoApi &$api = null): ?array
    {
        $payload = (isset($verifiedResult['payload']) && is_array($verifiedResult['payload'])) ? $verifiedResult['payload'] : null;
        if (empty($payload)) {
            return null;
        }

        if (empty($verifiedResult['expired'])) {
            return $payload;
        }

        if ($api === null) {
            if (!class_exists('QontoApi')) dol_include_once('/qontosync/class/qontoapi.class.php', 'QontoApi');
            $api = new QontoApi();
        }

        $fresh = $api->getTransaction(QontoTransaction::id($payload));
        return (is_array($fresh) && !empty($fresh)) ? $fresh : null;
    }
    
    /**
     * Read back the transactions of the displayed page from the signed tokens it sends,
     * so that it can be refreshed without calling Qonto.
     *
     * @param  array $rows Rows of the page: list of ['id' => Qonto ID, 'sig' => signed token]
     * @return array|null  ['transactions' => array, 'sigs' => array (token by Qonto ID), 'expired' => bool],
     *                     or null if a token is not authentic
     */
    private function readPageTransactions(array $rows): ?array
    {
        $page = ['transactions' => [], 'sigs' => [], 'expired' => false];

        foreach ($rows as $row) {
            $qontoId = is_string($row['id'] ?? null) ? trim((string) sanitizeVal($row['id'], 'alphanohtml')) : '';
            $sig = is_string($row['sig'] ?? null) ? $row['sig'] : '';

            $verified = $this->verifyTransactionToken($qontoId, $sig);
            if ($verified === null) {
                return null;
            }

            $page['transactions'][] = $verified['payload'];
            $page['sigs'][$qontoId] = $sig;
            $page['expired'] = $page['expired'] || $verified['expired'];
        }

        return $page;
    }

    /**
     * Get transactions for a specific month and year
     *
     * When the page sends its rows back (refresh after an action), their signed payloads
     * are used instead of calling Qonto, unless one of them has expired.
     * 
     * @return array Array containing http_code and transactions or error code
     */
    public function getTransactions(): array
    {
        global $user, $conf, $langs;

        if (!$user->hasRight('qontosync', 'reconciliation', 'read')) {
            return ['http_code' => 403, 'error' => 'PERMISSION_DENIED'];
        }

        if ($this->accountError !== null) {
            return $this->accountError;
        }

        $month  = (int) ($this->data['month'] ?? 0);
        $year   = (int) ($this->data['year'] ?? 0);

        if ($month <= 0 || $month > 12 || $year <= 0 || $year > (int) date('Y')) {
            return ['http_code' => 400, 'error' => 'INVALID_PARAMETERS'];
        }

        $dateStart = sprintf("%04d-%02d-01", $year, $month);
        $dateEnd = date("Y-m-t", strtotime($dateStart));

        $transactions = null;
        $sigs = [];

        if (!empty($this->data['rows']) && is_array($this->data['rows'])) {
            $page = $this->readPageTransactions($this->data['rows']);
            if ($page === null) {
                return ['http_code' => 403, 'error' => 'PERMISSION_DENIED'];
            }
            if (!$page['expired']) {
                $transactions = $page['transactions'];
                // The tokens are kept as received: signing them again would postpone their expiry forever
                $sigs = $page['sigs'];
            }
        }

        if ($transactions === null) {
            if (!class_exists('QontoApi')) dol_include_once('/qontosync/class/qontoapi.class.php', 'QontoApi');
            $api = new QontoApi();

            $transactions = $api->getTransactions([
                'bank_account_id'   => $this->qontoAccountId(),
                'settled_at_from'   => $dateStart . "T00:00:00.000Z",
                'settled_at_to'     => $dateEnd . "T23:59:59.999Z"
            ]);
        }

        if ($transactions === false) {
            return ['http_code' => 500, 'error' => 'ERROR_FETCHING_TRANSACTIONS'];
        }

        if (empty($transactions)) {
            return ['http_code' => 404, 'error' => 'NO_TRANSACTIONS_FOUND'];
        }

        // Match Qonto transactions with Dolibarr bank lines and unpaid documents
        if (!class_exists('QontoMatching')) dol_include_once('/qontosync/class/reconciliation/qontomatching.class.php', 'QontoMatching');
        $qontoMatching = new QontoMatching($this->db, $this->account);

        $transactions = $qontoMatching->matchTransactions($transactions);
        if ($transactions === false) {
            return ['http_code' => 500, 'error' => 'INTERNAL_SERVER_ERROR'];
        }

        $formatted_transactions = [];

        foreach ($transactions as $t) {

            $trx_item = [
                'transaction'       => [
                    'id'                => QontoTransaction::id($t),
                    'sig'               => $sigs[QontoTransaction::id($t)] ?? $this->signTransaction($t),
                    'label'             => QontoTransaction::label($t),
                    'reference'         => QontoTransaction::reference($t),
                    'date_formatted'    => QontoTransaction::formattedSettledDate($t),
                    'amount'            => QontoTransaction::formattedAmount($t),
                    'currency'          => QontoTransaction::currency($t),
                    'local_amount'      => QontoTransaction::formattedLocalAmount($t),
                    'local_currency'    => QontoTransaction::localCurrency($t),
                    'side'              => QontoTransaction::side($t)
                ],
                'trx_status'        => !empty($t['trx_status']) ? $t['trx_status'] : 'unlinked',
                'linked'            => [
                    'rowid'     => !empty($t['linked_rowid']) ? (int) $t['linked_rowid'] : 0,
                    'url'       => !empty($t['linked_rowid']) ? (DOL_URL_ROOT . '/compta/bank/line.php?rowid=' . (int) $t['linked_rowid']) : ''
                ],
                'suggested'         => [
                    'bank'      => [],
                    'cinv'      => [],
                    'sinv'      => [],
                    'vat'       => [],
                    'social'    => [],
                    'salary'    => [],
                    'expense'   => []
                ]
            ];

            if ($trx_item['trx_status'] === 'unlinked') {
                // Build matching options
                // 1. Bank entries
                if (!empty($t['trx']) && is_array($t['trx'])) {
                    foreach ($t['trx'] as $de) {
                        $trans_label = $de->label;
                        if (preg_match('/^\(([^)]+)\)(.*)$/i', $trans_label, $reg)) {
                            $trans_label = '(' . $langs->transnoentities($reg[1]) . ')' . $reg[2];
                        } else {
                            $trans_label = $langs->transnoentities($trans_label);
                        }
                        $trx_item['suggested']['bank'][] = [
                            'type' => 'bank',
                            'doc_id' => (int) $de->rowid,
                            'label' => dol_print_date($this->db->jdate($de->datev), 'day') . ' - ' . $trans_label . ' (' . price($de->amount) . ')'
                        ];
                    }
                }

                // 2. Customer invoices
                if (!empty($t['c_invoices']) && is_array($t['c_invoices'])) {
                    foreach ($t['c_invoices'] as $cinv) {
                        $amt_display = price($cinv->amount) . ' ' . $conf->currency;
                        if (!empty($cinv->mc_code) && $cinv->mc_code != $conf->currency) {
                            $amt_display = price($cinv->mc_amount) . ' ' . $cinv->mc_code . ' (' . $amt_display . ')';
                        }
                        $trx_item['suggested']['cinv'][] = [
                            'type' => 'cinv',
                            'doc_id' => (int) $cinv->rowid,
                            'label' => dol_print_date($cinv->datev, 'day') . ' - ' . $cinv->label . ' (' . $amt_display . ') - ' . $cinv->thirdparty
                        ];
                    }
                }

                // 3. Supplier invoices
                if (!empty($t['s_invoices']) && is_array($t['s_invoices'])) {
                    foreach ($t['s_invoices'] as $sinv) {
                        $amt_display = price($sinv->amount) . ' ' . $conf->currency;
                        if (!empty($sinv->mc_code) && $sinv->mc_code != $conf->currency) {
                            $amt_display = price($sinv->mc_amount) . ' ' . $sinv->mc_code . ' (' . $amt_display . ')';
                        }
                        $ref_sup = !empty($sinv->ref_supplier) ? ' (' . $sinv->ref_supplier . ')' : '';
                        $trx_item['suggested']['sinv'][] = [
                            'type' => 'sinv',
                            'doc_id' => (int) $sinv->rowid,
                            'label' => dol_print_date($sinv->datev, 'day') . ' - ' . $sinv->label . ' (' . $amt_display . ') - ' . $sinv->thirdparty . $ref_sup
                        ];
                    }
                }

                // 4. VAT
                if (!empty($t['vat']) && is_array($t['vat'])) {
                    foreach ($t['vat'] as $vat) {
                        $trx_item['suggested']['vat'][] = [
                            'type' => 'vat',
                            'doc_id' => (int) $vat->rowid,
                            'label' => dol_print_date($vat->datev, 'day') . ' - ' . $vat->label . ' (' . price($vat->amount) . ')'
                        ];
                    }
                }

                // 5. Social contributions
                if (!empty($t['social']) && is_array($t['social'])) {
                    foreach ($t['social'] as $soc) {
                        $trx_item['suggested']['social'][] = [
                            'type' => 'social',
                            'doc_id' => (int) $soc->rowid,
                            'label' => dol_print_date($soc->datev, 'day') . ' - ' . $soc->label . ' (' . price($soc->amount) . ')'
                        ];
                    }
                }

                // 6. Salaries
                if (!empty($t['salary']) && is_array($t['salary'])) {
                    foreach ($t['salary'] as $sal) {
                        $trx_item['suggested']['salary'][] = [
                            'type' => 'salary',
                            'doc_id' => (int) $sal->rowid,
                            'label' => $sal->label . ' (' . price($sal->amount) . ')'
                        ];
                    }
                }

                // 7. Expense reports
                if (!empty($t['expense']) && is_array($t['expense'])) {
                    foreach ($t['expense'] as $exp) {
                        $trx_item['suggested']['expense'][] = [
                            'type' => 'expense',
                            'doc_id' => (int) $exp->rowid,
                            'label' => dol_print_date($exp->datev, 'day') . ' - ' . $exp->label . ' (' . price($exp->amount) . ')'
                        ];
                    }
                }
            }

            $formatted_transactions[] = $trx_item;
        }

        return [
            'http_code'     => 200,
            'bank_rowid'    => (int) $this->account->id,
            'hide_linked'   => (bool) getDolUserInt('QONTOSYNC_HIDE_LINKED', 0, $user),
            'transactions'  => (array) $formatted_transactions
        ];
    }

    /**
     * Link transactions in batch mode.
     * 
     * @return array Associative array with http_code and result counts
     */
    public function batchLink(): array
    {
        global $user;

        if (!$user->hasRight('qontosync', 'reconciliation', 'link')) {
            return ['http_code' => 403, 'error' => 'PERMISSION_DENIED'];
        }

        if ($this->accountError !== null) {
            return $this->accountError;
        }

        $matches = $this->data['matches'] ?? [];

        if (empty($matches) || !is_array($matches)) {
            return ['http_code' => 400, 'error' => 'NO_TRANSACTION_TO_LINK'];
        }

        // Verify all HMAC transaction tokens before processing any database updates
        $verified_map = [];
        foreach ($matches as $qonto_id => $match) {
            if (empty($match) || !is_array($match)) {
                continue;
            }
            $clean_qonto_id = trim((string) sanitizeVal((string) $qonto_id, 'alphanohtml'));
            $sig = (isset($match['sig']) && is_string($match['sig'])) ? $match['sig'] : '';
            $verified = $this->verifyTransactionToken($clean_qonto_id, $sig);
            if ($verified === null) {
                return ['http_code' => 403, 'error' => 'PERMISSION_DENIED'];
            }
            $verified_map[$clean_qonto_id] = $verified;
        }

        $api = null;

        if (!class_exists('QontoUpdater')) dol_include_once('/qontosync/class/reconciliation/qontoupdater.class.php', 'QontoUpdater');
        $qontoUpdater = new QontoUpdater($this->db, $this->account);
        
        $success_count = 0;
        $error_count = 0;

        foreach ($matches as $qonto_id => $match) {
            if (empty($match) || !is_array($match)) {
                $error_count++;
                continue;
            }

            $qonto_id = trim((string) sanitizeVal((string) $qonto_id, 'alphanohtml'));
            $type = sanitizeVal((string) ($match['type'] ?? ''), 'alpha');
            $doc_id = (int) ($match['doc_id'] ?? 0);

            $selected_trx = isset($verified_map[$qonto_id]) ? $this->resolveVerifiedTransaction($verified_map[$qonto_id], $api) : null;
            if ($selected_trx === null) {
                $error_count++;
                continue;
            }

            // Emulation of imputation based on the document type and transaction amount (debit/credit) 1:1
            $amount = QontoTransaction::signedAmount($selected_trx); // Signed amount: negative for a debit
            $amount *= QontoUpdater::docSign($type); // Adapt sign to the document type

            if (empty($amount)) {
                $error_count++;
                continue;
            }
            
            $amounts_array = [$doc_id => $amount];

            // The page may be out of date: refused if the entry is no longer for the amount of the transaction
            $res = $qontoUpdater->update($type, $amounts_array, $selected_trx, true);
            if ($res <= 0) {
                $error_count++;
                continue;
            }

            $success_count++;
        }

        return [
            'http_code'     => 200,
            'bank_rowid'    => (int) $this->account->id,
            'success_count' => (int) $success_count,
            'error_count'   => (int) $error_count
        ];
    }

    /**
     * Unlink a transaction from a bank line.
     * 
     * @param array $data Array containing bank_rowid and bank_line_id
     * @return array Associative array with http_code for result
     */
    public function unlinkTransaction(): array
    {
        global $user;

        if (!$user->hasRight('qontosync', 'reconciliation', 'unlink')) {
            return ['http_code' => 403, 'error' => 'PERMISSION_DENIED'];
        }

        if ($this->accountError !== null) {
            return $this->accountError;
        }

        $bank_line_id = (int) ($this->data['bank_line_id'] ?? 0);

        if ($bank_line_id <= 0) {
            return ['http_code' => 400, 'error' => 'INVALID_PARAMETERS'];
        }

        if (!class_exists('QontoUpdater')) dol_include_once('/qontosync/class/reconciliation/qontoupdater.class.php', 'QontoUpdater');
        $updater = new QontoUpdater($this->db, $this->account);

        $res = $updater->unlinkTransaction($bank_line_id);
        if ($res <= 0) {
            return ['http_code' => 500, 'error' => 'ERROR_UNLINKING_TRANSACTION'];
        }

        return [
            'http_code' => 200,
            'bank_rowid' => $this->account->id
        ];
    }

    /**
     * Get advanced information about a transaction.
     * 
     * @param array $data Array containing bank_rowid and qonto_id
     * @return array Associative array with http_code and linked data array for result
     */
    public function getAdvancedInfo(): array
    {
        global $user, $conf, $langs;

        if (!$user->hasRight('qontosync', 'reconciliation', 'read')) {
            return ['http_code' => 403, 'error' => 'PERMISSION_DENIED'];
        }

        if ($this->accountError !== null) {
            return $this->accountError;
        }

        $qonto_id = trim((string) ($this->data['qonto_id'] ?? ''));
        $sig = is_string($this->data['sig'] ?? null) ? $this->data['sig'] : '';

        if (empty($qonto_id)) {
            return ['http_code' => 400, 'error' => 'INVALID_PARAMETERS'];
        }

        $verified = $this->verifyTransactionToken($qonto_id, $sig);
        if ($verified === null) {
            return ['http_code' => 403, 'error' => 'PERMISSION_DENIED'];
        }

        $api = null;
        $raw_trx = $this->resolveVerifiedTransaction($verified, $api);
        if (empty($raw_trx)) {
            return ['http_code' => 404, 'error' => 'TRANSACTION_NOT_FOUND'];
        }

        if (!class_exists('QontoRepository')) dol_include_once('/qontosync/class/qontorepository.class.php', 'QontoRepository');
        $qontoRepo = new QontoRepository($this->db, $this->account);

        if (!class_exists('QontoMatching')) dol_include_once('/qontosync/class/reconciliation/qontomatching.class.php', 'QontoMatching');
        $qontoMatching = new QontoMatching($this->db, $this->account);

        // Verify if the transaction is linked with a bank entry
        $linked = $qontoMatching->isLinked($qonto_id, false);
        if ($linked === -2) {
            return ['http_code' => 500, 'error' => 'INTERNAL_SERVER_ERROR'];
        }

        // Payment type label determination
        $mop = QontoTransaction::paymentModeId($raw_trx);
        $payment_label = '';
        if (!empty($mop)) {
            $payment_code = $langs->getLabelFromKey($this->db, $mop, 'c_paiement', 'id', 'code');
            $payment_label = $langs->transnoentities("PaymentTypeShort" . $payment_code);
            if ($payment_label == "PaymentTypeShort" . $payment_code) {
                $payment_label = $langs->getLabelFromKey($this->db, $mop, 'c_paiement', 'id', 'libelle');
            }
        }

        $linked_details = [];
        $suggested = [
            'cinv'      => [],
            'sinv'      => [],
            'vat'       => [],
            'social'    => [],
            'salary'    => [],
            'expense'   => []
        ];

        if ($linked > 0) {
            // If the transaction is already linked, retrieve the details (Payments -> Invoices)
            $raw_linked_details = $qontoRepo->getLinkedDetails($linked);
            foreach ($raw_linked_details as $detail) {
                $doc_type_label = '';
                if ($detail->doc_type == 'cinv') $doc_type_label = $langs->transnoentities("CustomersInvoices");
                elseif ($detail->doc_type == 'sinv') $doc_type_label = $langs->transnoentities("SupplierInvoices");
                elseif ($detail->doc_type == 'vat') $doc_type_label = $langs->transnoentities("VAT");
                elseif ($detail->doc_type == 'social') $doc_type_label = $langs->transnoentities("SocialContributions");
                elseif ($detail->doc_type == 'expense') $doc_type_label = $langs->transnoentities("ExpenseReports");
                elseif ($detail->doc_type == 'various') $doc_type_label = $langs->transnoentities("VariousPayment");
                elseif ($detail->doc_type == 'salary') $doc_type_label = $langs->transnoentities("SalaryPayment");

                $linked_details[] = [
                    'doc_type' => $detail->doc_type,
                    'doc_type_label' => $doc_type_label,
                    'payment_id' => $detail->payment_id,
                    'ref' => $detail->ref,
                    'ref_supplier' => !empty($detail->ref_supplier) ? $detail->ref_supplier : '',
                    'amount' => (float) $detail->amount,
                    'amount_formatted' => price($detail->amount)
                ];
            }

        } elseif ($linked === 0) {
            // Get unpaid documents
            $filtered_documents = $qontoRepo->getUnpaidDocuments('all');

            if (!class_exists('CommonInvoice')) require_once DOL_DOCUMENT_ROOT.'/core/class/commoninvoice.class.php';

            // Customer Invoices
            if (!empty($filtered_documents['c_invoices'])) {
                foreach ($filtered_documents['c_invoices'] as $d) {
                    $remain_for_js = (float) $d->amount;
                    $amt_display = price($d->amount) . ' ' . $conf->currency;

                    if (!empty($d->mc_code) && $d->mc_code != $conf->currency) {
                        if ($d->mc_code == QontoTransaction::currency($raw_trx)) {
                            $remain_for_js = (float) $d->mc_amount;
                        }
                        $amt_display = price($d->mc_amount) . ' ' . $d->mc_code . '<br><span class="opacitymedium small">' . price($d->amount) . ' ' . $conf->currency . '</span>';
                    }

                    $suggested['cinv'][] = [
                        'key' => 'cinv_' . $d->rowid,
                        'doctype' => 'cinv',
                        'doctype_label' => $langs->transnoentities("CustomersInvoices"),
                        'is_credit_note' => ((int) $d->inv_type === CommonInvoice::TYPE_CREDIT_NOTE),
                        'credit_note_label' => $langs->transnoentities("CreditNote"),
                        'rowid' => (int) $d->rowid,
                        'date_formatted' => dol_print_date($d->datev, 'day'),
                        'label' => $d->label,
                        'ref_supplier' => '',
                        'thirdparty' => $d->thirdparty,
                        'amount' => (float) $d->amount,
                        'remain_for_js' => $remain_for_js,
                        'amount_formatted' => $amt_display
                    ];
                }
            }

            // Supplier Invoices
            if (!empty($filtered_documents['s_invoices'])) {
                foreach ($filtered_documents['s_invoices'] as $d) {
                    $remain_for_js = (float) $d->amount;
                    $amt_display = price($d->amount) . ' ' . $conf->currency;

                    if (!empty($d->mc_code) && $d->mc_code != $conf->currency) {
                        if ($d->mc_code == QontoTransaction::currency($raw_trx)) {
                            $remain_for_js = (float) $d->mc_amount;
                        }
                        $amt_display = price($d->mc_amount) . ' ' . $d->mc_code . '<br><span class="opacitymedium small">' . price($d->amount) . ' ' . $conf->currency . '</span>';
                    }

                    $suggested['sinv'][] = [
                        'key' => 'sinv_' . $d->rowid,
                        'doctype' => 'sinv',
                        'doctype_label' => $langs->transnoentities("SupplierInvoices"),
                        'is_credit_note' => ((int) $d->inv_type === CommonInvoice::TYPE_CREDIT_NOTE),
                        'credit_note_label' => $langs->transnoentities("CreditNote"),
                        'rowid' => (int) $d->rowid,
                        'date_formatted' => dol_print_date($d->datev, 'day'),
                        'label' => $d->label,
                        'ref_supplier' => !empty($d->ref_supplier) ? $d->ref_supplier : '',
                        'thirdparty' => $d->thirdparty,
                        'amount' => (float) $d->amount,
                        'remain_for_js' => $remain_for_js,
                        'amount_formatted' => $amt_display
                    ];
                }
            }

            // VAT
            if (!empty($filtered_documents['vat'])) {
                foreach ($filtered_documents['vat'] as $d) {
                    $suggested['vat'][] = [
                        'key' => 'vat_' . $d->rowid,
                        'doctype' => 'vat',
                        'doctype_label' => $langs->transnoentities("VAT"),
                        'is_credit_note' => false,
                        'credit_note_label' => '',
                        'rowid' => (int) $d->rowid,
                        'date_formatted' => dol_print_date($d->datev, 'day'),
                        'label' => $d->label,
                        'ref_supplier' => '',
                        'thirdparty' => 'VAT',
                        'amount' => (float) $d->amount,
                        'remain_for_js' => (float) $d->amount,
                        'amount_formatted' => price($d->amount)
                    ];
                }
            }

            // Social Charges
            if (!empty($filtered_documents['social'])) {
                foreach ($filtered_documents['social'] as $d) {
                    $suggested['social'][] = [
                        'key' => 'social_' . $d->rowid,
                        'doctype' => 'social',
                        'doctype_label' => $langs->transnoentities("SocialContributions"),
                        'is_credit_note' => false,
                        'credit_note_label' => '',
                        'rowid' => (int) $d->rowid,
                        'date_formatted' => dol_print_date($d->datev, 'day'),
                        'label' => $d->label,
                        'ref_supplier' => '',
                        'thirdparty' => 'SOCIAL',
                        'amount' => (float) $d->amount,
                        'remain_for_js' => (float) $d->amount,
                        'amount_formatted' => price($d->amount)
                    ];
                }
            }

            // Salary Payments
            if (!empty($filtered_documents['salary'])) {
                foreach ($filtered_documents['salary'] as $d) {
                    $suggested['salary'][] = [
                        'key' => 'salary_' . $d->rowid,
                        'doctype' => 'salary',
                        'doctype_label' => $langs->transnoentities("SalaryPayment"),
                        'is_credit_note' => false,
                        'credit_note_label' => '',
                        'rowid' => (int) $d->rowid,
                        'date_formatted' => dol_print_date($d->datev, 'day'),
                        'label' => $d->label,
                        'ref_supplier' => '',
                        'thirdparty' => 'SALARY',
                        'amount' => (float) $d->amount,
                        'remain_for_js' => (float)$d->amount,
                        'amount_formatted' => price($d->amount)
                    ];
                }
            }

            // Expense Reports
            if (!empty($filtered_documents['expense'])) {
                foreach ($filtered_documents['expense'] as $d) {
                    $suggested['expense'][] = [
                        'key' => 'expense_' . $d->rowid,
                        'doctype' => 'expense',
                        'doctype_label' => $langs->transnoentities("ExpenseReports"),
                        'is_credit_note' => false,
                        'credit_note_label' => '',
                        'rowid' => (int) $d->rowid,
                        'date_formatted' => dol_print_date($d->datev, 'day'),
                        'label' => $d->label,
                        'ref_supplier' => '',
                        'thirdparty' => 'EXPENSE',
                        'amount' => (float) $d->amount,
                        'remain_for_js' => (float) $d->amount,
                        'amount_formatted' => price($d->amount)
                    ];
                }
            }

            // Sign turning the signed transaction amount into the total to impute on each document type, as checked
            // by QontoUpdater::imputationMatches(): the advanced modal (advanced/imputation.js) aims at the same total, e.g. -100 on
            // customer credit notes refunded by a debit of 100, but +100 on supplier invoices paid by the same debit
            if (!class_exists('QontoUpdater')) dol_include_once('/qontosync/class/reconciliation/qontoupdater.class.php', 'QontoUpdater');
            foreach ($suggested as $type => $docs) {
                foreach ($docs as $i => $doc) {
                    $suggested[$type][$i]['sign'] = QontoUpdater::docSign($doc['doctype']);
                }
            }
        } else {
            return ['http_code' => 405, 'error' => "TOO_MANY_LINKS"];
        }

        $transaction_data = [
            'transaction'       => [
                'id'                => QontoTransaction::id($raw_trx),
                'sig'               => $this->signTransaction($raw_trx),
                'label'             => QontoTransaction::label($raw_trx),
                'date_formatted'    => QontoTransaction::formattedSettledDate($raw_trx),
                'amount'            => QontoTransaction::formattedAmount($raw_trx),
                'amount_signed'     => QontoTransaction::signedAmount($raw_trx),
                'currency'          => QontoTransaction::currency($raw_trx),
                'local_amount'      => QontoTransaction::formattedLocalAmount($raw_trx),
                'local_currency'    => QontoTransaction::localCurrency($raw_trx),
                'side'              => QontoTransaction::side($raw_trx),
                'type_label'        => $payment_label,
                'reference'         => QontoTransaction::reference($raw_trx)
            ],
            'linked'            => [
                'rowid'     => $linked,
                'message'   => ($linked > 0) ? $langs->transnoentities("TransactionAlreadyLinked", "<strong>" . $langs->transnoentities("AlreadyLinked") . "</strong>", $linked) : ($linked < 0 ? $langs->transnoentities("ErrorMultipleLinks", "<strong>" . $langs->transnoentities("MultipleLinks") . "</strong>") : ''),
                'details'   => $linked_details
            ],
            'suggested'         => $suggested
        ];

        return [
            'http_code'         => 200,
            'transaction'       => $transaction_data
        ];
    }

    /**
     * Batch link transaction to invoices, credit notes, etc.
     * 
     * @param array $data Array containing bank_rowid, qonto_id, link_doc, and amounts
     * @return array Associative array with http_code for result or error
     */
    public function batchLinkAdvanced(): array
    {
        global $user;

        if (!$user->hasRight('qontosync', 'reconciliation', 'link')) {
            return ['http_code' => 403, 'error' => 'PERMISSION_DENIED'];
        }

        if ($this->accountError !== null) {
            return $this->accountError;
        }

        $qonto_id   = trim((string) ($this->data['qonto_id'] ?? ''));
        $sig        = is_string($this->data['sig'] ?? null) ? $this->data['sig'] : '';
        $link_docs  = $this->data['link_doc'] ?? [];

        if (empty($qonto_id) || empty($link_docs) || !is_array($link_docs)) {
            return ['http_code' => 400, 'error' => 'INVALID_PARAMETERS'];
        }

        $verified = $this->verifyTransactionToken($qonto_id, $sig);
        if ($verified === null) {
            return ['http_code' => 403, 'error' => 'PERMISSION_DENIED'];
        }

        $api = null;
        $selected_trx = $this->resolveVerifiedTransaction($verified, $api);

        if (empty($selected_trx)) {
            return ['http_code' => 400, 'error' => 'NO_TRANSACTION_FOUND'];
        }

        if (!class_exists('QontoUpdater')) dol_include_once('/qontosync/class/reconciliation/qontoupdater.class.php', 'QontoUpdater');
        $qontoUpdater = new QontoUpdater($this->db, $this->account, $api);

        $amounts_array = [];
        $doc_type = '';

        foreach ($link_docs as $doc) {
            if (count($parts = explode('_', strip_tags($doc), 2)) != 2) {
                continue;
            }
        
            $current_type = sanitizeVal($parts[0], 'alpha');
            $doc_id = (int) $parts[1];
        
            if (empty($doc_type)) {
                $doc_type = $current_type;
            } elseif ($doc_type !== $current_type) {
                return ['http_code' => 400, 'error' => 'ERROR_MIXED_DOCUMENT_TYPES'];
            }
        
            $imputed_amount = (float) price2num($this->data['amounts'][$current_type . '_' . $doc_id] ?? 0);
        
            // Retrieves the entered gross amount (Invoice = Positive, Credit Note = Negative)
            if ($imputed_amount != 0) {
                $amounts_array[$doc_id] = $imputed_amount;
            }
        }

        if (empty($amounts_array)) {
            return ['http_code' => 400, 'error' => 'ERROR_NO_AMOUNT_SPECIFIED'];
        }

        // The total must EXACTLY match the transaction amount to be compatible with QontoUpdater::update()
        if (!QontoUpdater::imputationMatches($doc_type, $amounts_array, $selected_trx)) {
            return ['http_code' => 400, 'error' => 'ERROR_IMPUTED_AMOUNT_MISMATCH'];
        }

        $res = $qontoUpdater->update($doc_type, $amounts_array, $selected_trx);
        if ($res <= 0) {
            return ['http_code' => 500, 'error' => 'FAILED_TO_LINK_TRANSACTION'];
        }

        return [
            'http_code' => 200,
            'bank_rowid' => (int) $this->account->id
        ];
    }

    /**
     * Create various payment for a transaction.
     * 
     * @param array $data Array containing bank_rowid, qonto_id, accountancy_code, and optional attached_file
     * @return array Associative array with http_code for result or error
     */
    public function createVariousPayment(): array
    {
        global $user;

        if (!$user->hasRight('qontosync', 'reconciliation', 'create_various')) {
            return ['http_code' => 403, 'error' => 'PERMISSION_DENIED'];
        }

        if ($this->accountError !== null) {
            return $this->accountError;
        }

        $qonto_id = trim((string) ($this->data['qonto_id'] ?? ''));
        $sig = is_string($this->data['sig'] ?? null) ? $this->data['sig'] : '';
        $accountancy_code = ($this->data['accountancy_code'] ?? '');
        $attached_file = $this->data['attached_file'] ?? null;

        if (empty($qonto_id)) {
            return ['http_code' => 400, 'error' => 'INVALID_PARAMETERS'];
        }

        $verified = $this->verifyTransactionToken($qonto_id, $sig);
        if ($verified === null) {
            return ['http_code' => 403, 'error' => 'PERMISSION_DENIED'];
        }

        if (isModEnabled('accounting') && empty($accountancy_code)) {
            dol_syslog(__METHOD__ . ": Accountancy code is empty", LOG_ERR);
            return ['http_code' => 400, 'error' => 'FAILED_TO_CREATE_PAYMENT'];
        }

        // Validate attached file upfront if provided (Fail-Fast before creating payment)
        $has_attachment = (!empty($attached_file) && is_array($attached_file) && (!empty($attached_file['filename']) || !empty($attached_file['content'])));
        $qontoGed = null;

        if ($has_attachment) {
            if (!class_exists('QontoGed')) dol_include_once('/qontosync/class/qontoged.class.php', 'QontoGed');
            $qontoGed = new QontoGed($this->db, $this->account);

            if ($qontoGed->validateAttachment($attached_file) <= 0) {
                return ['http_code' => 400, 'error' => 'FAILED_TO_SAVE_ATTACHMENT'];
            }
        }

        $api = null;
        $selected_trx = $this->resolveVerifiedTransaction($verified, $api);
        if (empty($selected_trx)) {
            return ['http_code' => 400, 'error' => 'NO_TRANSACTION_FOUND'];
        }

        if (!class_exists('QontoUpdater')) dol_include_once('/qontosync/class/reconciliation/qontoupdater.class.php', 'QontoUpdater');
        $qontoUpdater = new QontoUpdater($this->db, $this->account, $api);

        $this->db->begin();

        // Step 1: Create the various payment (kept inside outer transaction for atomic rollback)
        $payment_id = $qontoUpdater->createVariousPayment($selected_trx, $accountancy_code);
        if ($payment_id <= 0) {
            $this->db->rollback();
            return ['http_code' => 400, 'error' => 'FAILED_TO_CREATE_PAYMENT'];
        }

        // Step 2: Handle GED file attachment if provided
        if ($has_attachment) {
            $saved = $qontoGed->saveVariousPaymentAttachment((int) $payment_id, $attached_file);
            if ($saved <= 0) {
                $this->db->rollback();
                return ['http_code' => 400, 'error' => 'FAILED_TO_SAVE_ATTACHMENT'];
            }
        }

        $this->db->commit();

        return [
            'http_code' => 200,
            'bank_rowid' => (int) $this->account->id
        ];
    }

    /**
     * Create an internal transfer between the bank account of a transaction and another bank account.
     *
     * Request data: bank_rowid, qonto_id, sig, other_account (bank account ID), label, payment_type (payment mode ID)
     * and other_amount (amount on the other account, only when its currency differs).
     *
     * @return array Associative array with http_code for result or error
     */
    public function createTransfer(): array
    {
        global $user;

        if (!$user->hasRight('qontosync', 'reconciliation', 'create_transfer')) {
            return ['http_code' => 403, 'error' => 'PERMISSION_DENIED'];
        }

        if ($this->accountError !== null) {
            return $this->accountError;
        }

        $qonto_id = trim((string) ($this->data['qonto_id'] ?? ''));
        $sig = is_string($this->data['sig'] ?? null) ? $this->data['sig'] : '';
        $other_account_id = (int) ($this->data['other_account'] ?? 0);
        $label = is_string($this->data['label'] ?? null) ? dol_substr(trim((string) sanitizeVal($this->data['label'], 'alphanohtml')), 0, 255) : '';
        $payment_type = (int) ($this->data['payment_type'] ?? 0);
        $other_amount = is_scalar($this->data['other_amount'] ?? null) ? (float) price2num((string) $this->data['other_amount'], 'MT', 2) : 0.0;

        if (empty($qonto_id)) {
            return ['http_code' => 400, 'error' => 'INVALID_PARAMETERS'];
        }

        $verified = $this->verifyTransactionToken($qonto_id, $sig);
        if ($verified === null) {
            return ['http_code' => 403, 'error' => 'PERMISSION_DENIED'];
        }

        if ($other_account_id <= 0) {
            return ['http_code' => 400, 'error' => 'TRANSFER_ACCOUNT_REQUIRED'];
        }
        if ($other_account_id === (int) $this->account->id) {
            return ['http_code' => 400, 'error' => 'TRANSFER_SAME_ACCOUNT'];
        }
        if ($payment_type <= 0) {
            return ['http_code' => 400, 'error' => 'TRANSFER_TYPE_REQUIRED'];
        }
        if ($label === '') {
            return ['http_code' => 400, 'error' => 'TRANSFER_LABEL_REQUIRED'];
        }

        if (!class_exists('Account')) require_once DOL_DOCUMENT_ROOT . '/compta/bank/class/account.class.php';
        $other_account = new Account($this->db);
        if ($other_account->fetch($other_account_id) <= 0) {
            return ['http_code' => 400, 'error' => 'BANK_ACCOUNT_NOT_FOUND'];
        }
        if (!in_array((string) (int) $other_account->entity, explode(',', getEntity('bank_account')), true)) {
            dol_syslog(__METHOD__ . ": Bank account " . $other_account_id . " (entity " . (int) $other_account->entity . ") NOT allowed for current entity scope", LOG_ERR);
            return ['http_code' => 403, 'error' => 'PERMISSION_DENIED'];
        }
        if ((string) $other_account->currency_code !== (string) $this->account->currency_code && !($other_amount > 0)) {
            return ['http_code' => 400, 'error' => 'TRANSFER_OTHER_AMOUNT_REQUIRED'];
        }

        $api = null;
        $selected_trx = $this->resolveVerifiedTransaction($verified, $api);
        if (empty($selected_trx)) {
            return ['http_code' => 400, 'error' => 'NO_TRANSACTION_FOUND'];
        }

        if (!class_exists('QontoUpdater')) dol_include_once('/qontosync/class/reconciliation/qontoupdater.class.php', 'QontoUpdater');
        $qontoUpdater = new QontoUpdater($this->db, $this->account, $api);

        if ($qontoUpdater->createTransfer($selected_trx, $other_account, $label, $payment_type, $other_amount) <= 0) {
            return ['http_code' => 400, 'error' => 'FAILED_TO_CREATE_TRANSFER'];
        }

        return [
            'http_code' => 200,
            'bank_rowid' => (int) $this->account->id
        ];
    }
}
