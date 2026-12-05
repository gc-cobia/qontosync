<?php
/*
 * QontoSync dolibarr module
 * @file       class/qontotransaction.class.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

declare(strict_types=1);

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

/**
 * Reads and formats a Qonto transaction array: the single place that knows the Qonto layout.
 *
 * - Amounts are unsigned; the direction is in `side` ('credit' or 'debit').
 * - Dates are UTC ISO 8601 strings; `settled_at` is null until the transaction is completed.
 * - Operation details sit in a nested object named after `operation_type`
 *   (e.g. `transfer.counterparty_bank_identifier`).
 *
 * Works on an API response as well as on the minimal payload signed for the
 * reconciliation page. Missing or malformed fields read as 0, '' or null.
 *
 * Also formats the values for Dolibarr: payment mode from the setup mapping,
 * texts cut to the size of the database columns, dates and amounts formatted
 * for display.
 *
 * @link https://docs.qonto.com/api-reference/business-api/transactions-statements/transactions/retrieve-a-transaction
 */
final class QontoTransaction
{
    /** @var int Size of the Dolibarr payment number columns (llx_bank.num_chq, num_payment...) */
    private const NUMBER_LENGTH = 50;

    /** @var int Size of the Dolibarr label columns (llx_payment_various.label) */
    private const LABEL_LENGTH = 255;

    // ---- Values read from Qonto ------------------------------------------

    /**
     * Get the Qonto ID of the transaction (`id`), a UUID.
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return string                    Transaction ID, '' if missing
     */
    public static function id(array $trx): string
    {
        return self::str($trx['id'] ?? null);
    }

    /**
     * Get the direction of the transaction (`side`): 'credit' (incoming) or 'debit' (outgoing).
     *
     * Prefer isDebit() to test it.
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return string                    'credit', 'debit', or '' if missing
     */
    public static function side(array $trx): string
    {
        return self::str($trx['side'] ?? null);
    }

    /**
     * Get the kind of operation (`operation_type`), e.g. 'transfer', 'income', 'card', 'cheque'.
     *
     * The details of the operation sit in a sub-object named after it.
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return string                    Operation type, '' if missing
     */
    public static function operationType(array $trx): string
    {
        return self::str($trx['operation_type'] ?? null);
    }

    /**
     * Tell whether the transaction is outgoing.
     *
     * Qonto gives the direction in `side`: 'debit' (money leaves the account)
     * or 'credit' (money comes in).
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return bool                      True for a debit; false for a credit or a missing `side`
     */
    public static function isDebit(array $trx): bool
    {
        return self::side($trx) === 'debit';
    }

    /**
     * Get the amount without sign, as Qonto sends it.
     *
     * For a 12.50 debit, returns 12.5. Use it where Dolibarr stores the
     * direction separately (e.g. the `sens` of a various payment).
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return float                     Amount in the account currency, always >= 0
     */
    public static function amount(array $trx): float
    {
        return self::unsignedAmount($trx, 'amount');
    }

    /**
     * Get the amount in cents, without sign (`amount_cents`).
     *
     * For a 12.50 debit, returns 1250. Exact, unlike a float amount: use it to
     * add up or compare amounts. When `amount_cents` is missing (e.g. in the
     * minimal payload signed for the reconciliation page), it is computed from
     * `amount`, rounded to the cent.
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return int                       Amount in cents of the account currency, always >= 0
     */
    public static function amountCents(array $trx): int
    {
        $cents = $trx['amount_cents'] ?? null;
        if (is_numeric($cents)) {
            return abs((int) $cents);
        }

        $value = $trx['amount'] ?? null;
        return is_numeric($value) ? (int) round(abs((float) $value) * 100) : 0;
    }

    /**
     * Get the amount with the sign of the movement.
     *
     * For a 12.50 debit, returns -12.5; for a credit, 12.5. This is the amount
     * of the Dolibarr bank line.
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return float                     Amount in the account currency, negative for a debit
     */
    public static function signedAmount(array $trx): float
    {
        $amount = self::unsignedAmount($trx, 'amount');
        return self::isDebit($trx) ? -$amount : $amount;
    }

    /**
     * Get the amount in cents, with the sign of the movement.
     *
     * For a 12.50 debit, returns -1250; for a credit, 1250. Exact counterpart
     * of signedAmount(), to add up or compare amounts. Same source as amountCents().
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return int                       Amount in cents of the account currency, negative for a debit
     */
    public static function signedAmountCents(array $trx): int
    {
        $cents = self::amountCents($trx);
        return self::isDebit($trx) ? -$cents : $cents;
    }

    /**
     * Get the amount in the currency of the operation, with the sign of the movement.
     *
     * The "local" amount is in the currency the payment was made in
     * (`local_currency`): for a 100 USD card payment on a EUR account,
     * signedAmount() gives the EUR amount and this one -100. When the operation
     * is in the account currency, both are equal. Used for multicurrency.
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return float                     Amount in the currency of the operation, negative for a debit
     */
    public static function signedLocalAmount(array $trx): float
    {
        $amount = self::unsignedAmount($trx, 'local_amount');
        return self::isDebit($trx) ? -$amount : $amount;
    }

    /**
     * Get the date the transaction was settled (`settled_at`).
     *
     * Settled means finally committed to the account. This is the value date
     * of the Dolibarr bank line, and it picks the bank statement.
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return int|null                  Timestamp; null if the transaction is not completed yet
     *                                   (Qonto sends no date) or if the date is invalid
     */
    public static function settledAt(array $trx): ?int
    {
        return self::timestamp($trx['settled_at'] ?? null);
    }

    /**
     * Get the date the transaction was emitted (`emitted_at`).
     *
     * Emitted means first authorized, often a few days before it is
     * settled. This is the operation date of the Dolibarr bank line.
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return int|null                  Timestamp, or settledAt() if `emitted_at` is missing or invalid
     */
    public static function emittedAt(array $trx): ?int
    {
        return self::timestamp($trx['emitted_at'] ?? null) ?? self::settledAt($trx);
    }

    /**
     * Get the bank of the other party (who paid us, or whom we paid).
     *
     * Read from the details of the operation, e.g. `transfer.counterparty_bank_identifier`.
     * Stored as the bank of the Dolibarr bank line.
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return string                    Bank identifier (usually a BIC); '' if Qonto gives none (card, fees...)
     */
    public static function counterpartyBank(array $trx): string
    {
        $opType = self::operationType($trx);
        return $opType !== '' ? self::nested($trx, $opType, 'counterparty_bank_identifier') : '';
    }

    /**
     * Get the number of the check (`check.check_number`), for a check deposit.
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return string                    Check number, '' if none
     */
    public static function checkNumber(array $trx): string
    {
        return self::nested($trx, 'check', 'check_number');
    }

    /**
     * Get the reference of the SEPA mandate (`direct_debit_collection.unique_mandate_reference`),
     * for a direct debit collected from a customer.
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return string                    Mandate reference, '' if none
     */
    public static function mandateReference(array $trx): string
    {
        return self::nested($trx, 'direct_debit_collection', 'unique_mandate_reference');
    }

    /**
     * Get the label of the transaction, as shown in Qonto (`label`).
     *
     * Usually the name of the counterparty, e.g. 'CABINET LEROY AVOCATS'.
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return string                    Label, '' if missing
     */
    public static function label(array $trx): string
    {
        return self::str($trx['label'] ?? null);
    }

    /**
     * Get the reference of the transaction (`reference`).
     *
     * Free text sent with a transfer, e.g. the number of the invoice it pays.
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return string                    Reference, '' if missing (Qonto sends null when there is none)
     */
    public static function reference(array $trx): string
    {
        return self::str($trx['reference'] ?? null);
    }

    /**
     * Get the currency of the bank account (`currency`), e.g. 'EUR'.
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return string                    ISO 4217 code; the main currency of Dolibarr if missing
     */
    public static function currency(array $trx): string
    {
        global $conf;

        $currency = self::str($trx['currency'] ?? null);
        return $currency !== '' ? $currency : (string) $conf->currency;
    }

    /**
     * Get the currency the operation was made in (`local_currency`), e.g. 'USD' for a payment abroad.
     *
     * Same as the account currency for an operation in that currency. Used for multicurrency.
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return string                    ISO 4217 code in upper case, '' if missing
     */
    public static function localCurrency(array $trx): string
    {
        return dol_strtoupper(self::str($trx['local_currency'] ?? null));
    }

    /**
     * Get the balance of the account right after the transaction was settled.
     *
     * Read from `settled_balance_cents` when present (exact), otherwise from
     * `settled_balance`. Unlike amounts, a balance keeps its sign.
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return float                     Balance in the account currency, 0 if missing or not numeric
     */
    public static function settledBalance(array $trx): float
    {
        $cents = $trx['settled_balance_cents'] ?? null;
        if (is_numeric($cents)) {
            return (int) $cents / 100;
        }

        $value = $trx['settled_balance'] ?? null;
        return is_numeric($value) ? (float) $value : 0.0;
    }

    // ---- Values ready for Dolibarr records ---------------------------------

    /**
     * Get the number identifying the payment, for the check/transfer number of Dolibarr.
     *
     * - check: the check number;
     * - direct debit collection: the mandate reference;
     * - anything else: the transaction reference.
     *
     * Used for the payments of documents (invoices, VAT...); a various payment
     * uses variousPaymentNumber().
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return string                    Payment number cut to 50 characters, '' if none
     */
    public static function paymentNumber(array $trx): string
    {
        $opType = self::operationType($trx);
        if ($opType === 'cheque' || $opType === 'check') {
            $number = self::checkNumber($trx);
        } elseif ($opType === 'direct_debit_collection') {
            $number = self::mandateReference($trx);
        } else {
            $number = self::reference($trx);
        }

        return dol_substr($number, 0, self::NUMBER_LENGTH);
    }

    /**
     * Get the Dolibarr payment mode of the transaction (transfer, card, direct debit, check).
     *
     * Maps the Qonto `operation_type` to the payment mode chosen for it in the
     * reconciliation setup (QONTOSYNC_PM_TRANSFER, _CARD, _DD, _CHECK). Qonto fees
     * count as a direct debit, or as a transfer when they are refunded (credit).
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return int|string                ID of the payment mode (llx_c_paiement.id); '' if the operation
     *                                   type has no mapping or its mode is not set up; -1 if it is missing
     */
    public static function paymentModeId(array $trx): int|string
    {
        $opType = self::operationType($trx);
        if ($opType === '') {
            dol_syslog(__METHOD__ . ": No operation type on Qonto transaction " . self::id($trx), LOG_ERR);
            return -1;
        }

        $setting = match ($opType) {
            'income', 'transfer', 'swift_income', 'recall', 'account_remuneration' => 'QONTOSYNC_PM_TRANSFER',
            'card', 'card_acquirer_payout' => 'QONTOSYNC_PM_CARD',
            'direct_debit', 'direct_debit_collection', 'financing_installment' => 'QONTOSYNC_PM_DD',
            'cheque', 'check' => 'QONTOSYNC_PM_CHECK',
            'qonto_fee' => self::side($trx) === 'credit' ? 'QONTOSYNC_PM_TRANSFER' : 'QONTOSYNC_PM_DD',
            default => '',
        };

        return $setting !== '' ? (getDolGlobalInt($setting) ?: '') : '';
    }

    /**
     * Get the number of a various payment created from the transaction.
     *
     * The transaction reference, or the Qonto transaction ID when there is none.
     * Unlike paymentNumber(), checks and direct debit collections also use the reference.
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return string                    Number cut to 50 characters
     */
    public static function variousPaymentNumber(array $trx): string
    {
        $reference = self::reference($trx);
        return dol_substr($reference !== '' ? $reference : self::id($trx), 0, self::NUMBER_LENGTH);
    }

    /**
     * Get the label of a various payment created from the transaction.
     *
     * "<label> - <reference>", or the label alone when there is no reference,
     * e.g. 'CABINET LEROY AVOCATS - FA2025-0033'.
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return string                    Label cut to 255 characters
     */
    public static function variousPaymentLabel(array $trx): string
    {
        $reference = self::reference($trx);
        return dol_substr(self::label($trx) . ($reference !== '' ? ' - ' . $reference : ''), 0, self::LABEL_LENGTH);
    }

    /**
     * Get the label of the bank line created for the payment of documents.
     *
     * "<Qonto label> - <document label>", e.g. 'MUELLER GMBH - FA2501-0005':
     * who paid, and what. Either part alone when the other one is empty.
     *
     * @param  array<string, mixed> $trx           Qonto transaction
     * @param  string               $documentLabel Label of the paid documents (e.g. 'FA2501-0005, FA2501-0006')
     * @return string                              Label cut to 255 characters
     */
    public static function bankLineLabel(array $trx, string $documentLabel): string
    {
        $parts = array_filter([self::label($trx), $documentLabel], static fn (string $part): bool => $part !== '');
        return dol_substr(implode(' - ', $parts), 0, self::LABEL_LENGTH);
    }

    // ---- Values formatted for display --------------------------------------

    /**
     * Get the settlement date formatted for display, e.g. '18/06/2025'.
     *
     * Uses the date format of the user's language (dol_print_date(), 'day').
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return string                    Formatted date, '' if the transaction is not settled
     */
    public static function formattedSettledDate(array $trx): string
    {
        $settledAt = self::settledAt($trx);
        return $settledAt !== null ? dol_print_date($settledAt, 'day') : '';
    }

    /**
     * Get the signed amount formatted for display, e.g. '-2 693,27'.
     *
     * Uses the number format of the user's language (price()), without currency.
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return string                    Formatted amount, negative for a debit
     */
    public static function formattedAmount(array $trx): string
    {
        return price(self::signedAmount($trx));
    }

    // ---- Payload signed for the reconciliation page -------------------------

    /**
     * Keep only the fields of the transaction that the reconciliation actions need.
     *
     * The reconciliation page receives this payload signed (QontoToken, 'trx_v2'),
     * and sends it back to link the transaction: the server then uses it without
     * calling Qonto again. Amounts are unsigned, like in the Qonto API.
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @return array<string, mixed>      Minimal transaction, readable by the other functions of this class
     */
    public static function minimalPayload(array $trx): array
    {
        $opType = self::operationType($trx);

        $minimal = [
            'id'             => self::id($trx),
            'amount'         => self::amount($trx),
            'side'           => self::side($trx),
            'currency'       => self::str($trx['currency'] ?? null),
            'local_amount'   => self::unsignedAmount($trx, 'local_amount'),
            'local_currency' => self::str($trx['local_currency'] ?? null),
            'settled_at'     => self::str($trx['settled_at'] ?? null),
            'emitted_at'     => self::str($trx['emitted_at'] ?? null),
            'operation_type' => $opType,
            'label'          => self::label($trx),
            'reference'      => self::reference($trx),
        ];

        // Sub-objects: only the fields read by counterpartyBank() and paymentNumber()
        $bank = self::counterpartyBank($trx);
        if ($bank !== '') {
            $minimal[$opType] = ['counterparty_bank_identifier' => $bank];
        }
        $checkNumber = self::checkNumber($trx);
        if ($checkNumber !== '') {
            $minimal['check'] = array_merge($minimal['check'] ?? [], ['check_number' => $checkNumber]);
        }
        $mandate = self::mandateReference($trx);
        if ($mandate !== '') {
            $minimal['direct_debit_collection'] = array_merge(
                $minimal['direct_debit_collection'] ?? [],
                ['unique_mandate_reference' => $mandate]
            );
        }

        return $minimal;
    }

    // ---- Internal helpers --------------------------------------------------

    /**
     * Read an amount field without its sign.
     *
     * Qonto sends each amount twice: in euros (`amount`: 12.5) and in cents
     * (`amount_cents`: 1250). The cents are exact integers, so they win when present.
     *
     * @param  array<string, mixed> $trx Qonto transaction
     * @param  string               $key 'amount' or 'local_amount'
     * @return float                     Unsigned amount, 0 if missing or not numeric
     */
    private static function unsignedAmount(array $trx, string $key): float
    {
        $cents = $trx[$key . '_cents'] ?? null;
        if (is_numeric($cents)) {
            return abs((int) $cents) / 100;
        }

        $value = $trx[$key] ?? null;
        return is_numeric($value) ? abs((float) $value) : 0.0;
    }

    /**
     * Convert a Qonto date into a Unix timestamp.
     *
     * @param  mixed    $value Qonto date, e.g. '2025-03-04T09:12:44.000Z' (UTC), or null
     * @return int|null        Timestamp, null if empty or invalid
     */
    private static function timestamp(mixed $value): ?int
    {
        $str = self::str($value);
        if ($str === '') {
            return null;
        }

        $time = strtotime($str);
        return $time === false ? null : $time;
    }

    /**
     * Read a field inside a sub-object of the transaction.
     *
     * Qonto puts the details of an operation in a sub-object, e.g.
     * `['check' => ['check_number' => '1234567']]`: nested($trx, 'check', 'check_number')
     * returns '1234567', and '' if the sub-object or the field is missing.
     *
     * @param  array<string, mixed> $trx   Qonto transaction
     * @param  string               $group Sub-object (e.g. 'check', 'transfer')
     * @param  string               $field Field of the nested object
     * @return string                      Field value, '' if missing
     */
    private static function nested(array $trx, string $group, string $field): string
    {
        return is_array($trx[$group] ?? null) ? self::str($trx[$group][$field] ?? null) : '';
    }

    /**
     * Convert a value of the Qonto payload into a string, safely.
     *
     * A plain (string) cast would emit a PHP warning on an array and fail on
     * an object; here a field that is null or not a single value just reads as ''.
     *
     * @param  mixed  $value Value from the Qonto payload
     * @return string        The value as a string, '' for null, arrays and objects
     */
    private static function str(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
