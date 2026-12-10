<?php
/*
 * QontoSync dolibarr module
 * @file       class/reconciliation/qontomulticurrency.class.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

if (!defined('DOL_DOCUMENT_ROOT')) {
	http_response_code(403);
	exit('Access Forbidden');
}

if (!class_exists('QontoTransaction')) dol_include_once('/qontosync/class/reconciliation/qontotransaction.class.php', 'QontoTransaction');

/**
 * Multicurrency handling of the invoices paid by a Qonto transaction
 *
 * The payment is always created in the main currency by QontoUpdater, with the amount of the bank line,
 * so that it matches the bank statement. When the invoices are in the currency the operation was made in
 * (`local_currency` of the transaction), this class imputes the amount in that currency on each invoice
 * line of the payment, then closes the invoices paid in full in their currency.
 *
 * Use by QontoUpdater, inside its SQL transaction:
 * 1. prepare() before the payment is created: self::MIXED is to refuse, self::ALL means the payment must
 *    be created without closing the invoices (Dolibarr closes them on the remain to pay in the main currency);
 * 2. imputeAndClose() right after the payment is created, when prepare() returned self::ALL.
 * On error the caller rolls back.
 *
 * The static methods are pure computations, used by these two.
 */
final class QontoMulticurrency
{
	/** @var DoliDB */
	private $db;

	/** @var array<int, Facture|FactureFournisseur> Invoices to pay by invoice ID, set by prepare() */
	private $invoices = [];
	/** @var array<int, float|string> Imputed amount in the main currency by invoice ID, set by prepare() */
	private $amounts = [];
	/** @var array<int, float> Amount in the invoice currency by invoice ID, set by prepare() when the invoices are in the local currency */
	private $currency_amounts = [];
	/** @var array Qonto transaction, set by prepare() */
	private $qonto_trx = [];

	/** No invoice is in the local currency of the transaction (or it has no local amount): plain payment */
	public const NONE = 0;
	/** Every invoice is in the local currency of the transaction */
	public const ALL = 1;
	/** Some invoices are in the local currency of the transaction and others are not: to refuse */
	public const MIXED = -1;

	/** Close code of an invoice paid in full in its currency with a difference left in the main currency */
	public const CLOSE_CODE_EXCHANGE_RATE = 'ExchangeRate';
	/** Close note of an invoice closed with CLOSE_CODE_EXCHANGE_RATE */
	public const CLOSE_NOTE_EXCHANGE_RATE = 'Exchange diff (MC full) - QontoSync';

	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	/**
	 * Check the currency of the invoices to pay and, when they are all in the local currency of the transaction,
	 * compute the amount in that currency imputed on each of them (currencyAmount())
	 *
	 * @param array<int, Facture|FactureFournisseur> $invoices Fetched invoices to pay by invoice ID
	 * @param array<int, float|string>   $amounts   Imputed amount in the main currency by invoice ID (+ for an invoice, - for a credit note), in payment order
	 * @param array                      $qonto_trx Qonto transaction
	 * @return int self::NONE (Multicurrency module disabled, or plain payment), self::ALL or self::MIXED
	 */
	public function prepare(array $invoices, array $amounts, array $qonto_trx): int
	{
		global $conf;

		$this->invoices = $invoices;
		$this->amounts = $amounts;
		$this->currency_amounts = [];
		$this->qonto_trx = $qonto_trx;

		if (!isModEnabled('multicurrency')) {
			return self::NONE;
		}

		$invoice_currencies = [];
		foreach ($invoices as $doc_id => $invoice) {
			$invoice_currencies[$doc_id] = (string) $invoice->multicurrency_code;
		}

		$check = self::check($invoice_currencies, (string) $conf->currency, $qonto_trx);
		if ($check !== self::ALL) {
			return $check;
		}

		// Amount in currency of each invoice, and what it is still missing to reach its remain to pay in currency
		$amounts_cents = 0;
		$lines_cents = 0;
		$missing_cents = [];
		foreach ($amounts as $doc_id => $amount) {
			$this->currency_amounts[$doc_id] = self::currencyAmount($amount, $qonto_trx);
			$amounts_cents += self::cents($amount);
			$lines_cents += self::cents($this->currency_amounts[$doc_id]);
			$missing_cents[$doc_id] = self::cents($invoices[$doc_id]->getRemainToPay(1)) - self::cents($this->currency_amounts[$doc_id]);
		}

		// Each amount is rounded to the cent, so together they can miss the local amount of the transaction by a cent or so:
		// the difference goes to the first invoice it is missing from, otherwise to the first invoice
		$local_cents = QontoTransaction::localAmountCents($qonto_trx);
		$diff_cents = ($amounts_cents < 0 ? -$local_cents : $local_cents) - $lines_cents;
		if ($diff_cents !== 0) {
			$target_id = array_key_first($amounts);
			foreach ($missing_cents as $doc_id => $missing) {
				if (($diff_cents > 0 && $missing > 0) || ($diff_cents < 0 && $missing < 0)) {
					$target_id = $doc_id;
					break;
				}
			}
			$this->currency_amounts[$target_id] = (self::cents($this->currency_amounts[$target_id]) + $diff_cents) / 100.0;
		}

		return self::ALL;
	}

	/**
	 * Impute the amounts in the invoice currency on a payment created in the main currency, then close the invoices
	 * paid in full in their currency (see closeCode())
	 *
	 * Must be called inside the SQL transaction of the caller, right after the payment is created without closing
	 * the invoices, when prepare() returned self::ALL. It does not roll back itself: on error the caller rolls back.
	 *
	 * @param array{payment_table: string, payment_link_table: string, payment_link_fk_payment: string, payment_link_fk_doc: string, sign: int} $doc_cfg
	 *                           Document type of QontoUpdater: payment table, table linking it to the invoices with its foreign keys, sign of the document type
	 * @param int  $payment_id   ID of the payment just created
	 * @param User $user         User closing the invoices
	 * @return int 1 on success (also when there is nothing to impute), -1 on error
	 */
	public function imputeAndClose(array $doc_cfg, int $payment_id, User $user): int
	{
		if (empty($this->currency_amounts)) {
			return 1;
		}

		if ($payment_id <= 0) {
			dol_syslog(__METHOD__ . ": Invalid payment ID " . $payment_id, LOG_ERR);
			return -1;
		}

		// Amount in the invoice currency, currency and rate on each invoice line of the payment
		foreach ($this->currency_amounts as $doc_id => $currency_amount) {
			$imputed = abs((float) $this->amounts[$doc_id]);
			$rate = $imputed != 0 ? abs($currency_amount) / $imputed : 1;

			$sql = "UPDATE " . $this->db->prefix() . $doc_cfg['payment_link_table'];
			$sql .= " SET multicurrency_amount = " . (float) $currency_amount . ",";
			$sql .= " multicurrency_code = '" . $this->db->escape((string) $this->invoices[$doc_id]->multicurrency_code) . "',";
			$sql .= " multicurrency_tx = " . (float) $rate;
			$sql .= " WHERE " . $doc_cfg['payment_link_fk_payment'] . " = " . (int) $payment_id;
			$sql .= " AND " . $doc_cfg['payment_link_fk_doc'] . " = " . (int) $doc_id;
			if (!$this->db->query($sql)) {
				dol_syslog(__METHOD__ . ": Error while imputing the currency amount of invoice " . (int) $doc_id . ".", LOG_ERR);
				return -1;
			}
		}

		// Local amount of the transaction on the payment
		$sql = "UPDATE " . $this->db->prefix() . $doc_cfg['payment_table'];
		$sql .= " SET multicurrency_amount = " . (float) ($doc_cfg['sign'] * QontoTransaction::signedLocalAmount($this->qonto_trx));
		$sql .= " WHERE rowid = " . (int) $payment_id;
		if (!$this->db->query($sql)) {
			dol_syslog(__METHOD__ . ": Error while imputing the currency amount of payment " . (int) $payment_id . ".", LOG_ERR);
			return -1;
		}

		// Close the invoices paid in full in their currency (getRemainToPay() reads the payments from the database)
		foreach (array_keys($this->currency_amounts) as $doc_id) {
			$invoice = $this->invoices[$doc_id];
			$close_code = self::closeCode($invoice->getRemainToPay(1), $invoice->getRemainToPay(0));
			if ($close_code === null) {
				continue;
			}

			$close_note = $close_code === '' ? '' : self::CLOSE_NOTE_EXCHANGE_RATE;
			if ($invoice->setPaid($user, $close_code, $close_note) < 0) {
				dol_syslog(__METHOD__ . ": Error closing invoice " . (int) $doc_id . ".", LOG_ERR);
				return -1;
			}
		}

		return 1;
	}

	/**
	 * Whether an invoice is in a foreign currency that is the local currency of a Qonto transaction
	 *
	 * @param string $invoice_currency Currency of the invoice (multicurrency_code)
	 * @param string $main_currency    Main currency of the company ($conf->currency)
	 * @param array  $qonto_trx        Qonto transaction
	 * @return bool                    False if the invoice is in the main currency or the transaction has no local currency
	 */
	public static function isInLocalCurrency(string $invoice_currency, string $main_currency, array $qonto_trx): bool
	{
		$local_currency = QontoTransaction::localCurrency($qonto_trx);

		return $invoice_currency !== $main_currency
			&& $local_currency !== ''
			&& dol_strtoupper($invoice_currency) === $local_currency;
	}

	/**
	 * Check whether the invoices paid by a Qonto transaction are in its local currency
	 *
	 * @param array<int, string> $invoice_currencies Currency of each invoice (multicurrency_code), by invoice ID
	 * @param string             $main_currency      Main currency of the company ($conf->currency)
	 * @param array              $qonto_trx          Qonto transaction
	 * @return int self::NONE, self::ALL or self::MIXED
	 */
	public static function check(array $invoice_currencies, string $main_currency, array $qonto_trx): int
	{
		if (empty($invoice_currencies) || QontoTransaction::localAmountCents($qonto_trx) === 0) {
			return self::NONE;
		}

		$in_local_currency = 0;
		foreach ($invoice_currencies as $invoice_currency) {
			if (self::isInLocalCurrency((string) $invoice_currency, $main_currency, $qonto_trx)) {
				$in_local_currency++;
			}
		}

		if ($in_local_currency === 0) {
			return self::NONE;
		}

		return $in_local_currency === count($invoice_currencies) ? self::ALL : self::MIXED;
	}

	/**
	 * Amount in the local currency of a Qonto transaction imputed on an invoice, from its amount imputed in the main currency
	 *
	 * Imputed amount / amount of the transaction (main currency) * local amount of the transaction, rounded to the cent.
	 *
	 * @param float|string $amount    Amount imputed on the invoice in the main currency (+ for an invoice, - for a credit note)
	 * @param array        $qonto_trx Qonto transaction
	 * @return float Amount in the local currency, with the sign of the imputed amount, 0 if the transaction has no amount
	 */
	public static function currencyAmount(float|string $amount, array $qonto_trx): float
	{
		$total_cents = QontoTransaction::amountCents($qonto_trx);
		if ($total_cents === 0) {
			return 0.0;
		}

		return round(self::cents($amount) * QontoTransaction::localAmountCents($qonto_trx) / $total_cents) / 100;
	}

	/**
	 * How to close an invoice in currency once the payment is imputed, from what is left to pay on it
	 *
	 * - Something left in the invoice currency (more than one cent): the invoice stays open.
	 * - Nothing left in the invoice currency nor in the main currency (to the cent): the invoice is paid.
	 * - Nothing left in the invoice currency but a difference in the main currency: the invoice is closed
	 *   with CLOSE_CODE_EXCHANGE_RATE.
	 *
	 * @param float|string $remain_currency Remain to pay in the invoice currency (getRemainToPay(1))
	 * @param float|string $remain_main     Remain to pay in the main currency (getRemainToPay(0))
	 * @return string|null null to leave the invoice open, otherwise the close code to give to setPaid() ('' for a paid invoice)
	 */
	public static function closeCode(float|string $remain_currency, float|string $remain_main): ?string
	{
		if (abs(self::cents($remain_currency)) > 1) {
			return null;
		}

		return abs(self::cents($remain_main)) <= 1 ? '' : self::CLOSE_CODE_EXCHANGE_RATE;
	}

	/**
	 * Amount in integer cents, rounded to the cent
	 *
	 * @param float|int|string $amount Amount
	 * @return int
	 */
	private static function cents(float|int|string $amount): int
	{
		return (int) round(round((float) $amount, 2) * 100);
	}
}
