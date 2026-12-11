<?php
/*
 * QontoSync dolibarr module
 * @file       class/bankaccount/qontobankaccountlinker.class.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

if (!function_exists('qontosyncLogValue')) dol_include_once('/qontosync/lib/qontosync.lib.php');
if (!trait_exists('QontoAccountTrait')) dol_include_once('/qontosync/class/bankaccount/qontoaccount.trait.php');
if (!class_exists('Account')) require_once DOL_DOCUMENT_ROOT . '/compta/bank/class/account.class.php';

/**
 * Links Dolibarr bank accounts to the bank accounts of the Qonto organization.
 *
 * The link is the ID of the Qonto bank account, stored in the extrafield qonto_account_id of the Dolibarr bank account.
 * A Qonto bank account is linked to one Dolibarr bank account at most.
 */
class QontoBankAccountLinker
{
    use QontoAccountTrait;

    /** @var string Name of the extrafield holding the ID of the Qonto bank account */
    const EXTRAFIELD = 'qonto_account_id';

    /** @var DoliDB */
    private $db;

    /** @var string Translation key of the last error */
    public $error = '';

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
     * Normalize an IBAN for comparison: spaces removed, upper case.
     *
     * @param  string $iban IBAN as stored or returned by the API
     * @return string       Normalized IBAN
     */
    public static function normalizeIban(string $iban): string
    {
        return dol_strtoupper(str_replace(' ', '', $iban));
    }

    /**
     * Remove the link between a Dolibarr bank account and its Qonto bank account.
     *
     * @param  int  $accountId Dolibarr bank account ID
     * @return bool            True if unlinked, false otherwise ($this->error is set)
     */
    public function unlink(int $accountId): bool
    {
        $this->error = '';

        return $this->writeLink($accountId, null);
    }

    /**
     * Link the Qonto bank accounts that are not linked yet to the unlinked Dolibarr bank account having the same IBAN.
     *
     * A Qonto bank account is linked only when exactly one unlinked Dolibarr bank account has its IBAN. A masked IBAN
     * (organization verification pending) matches no Dolibarr bank account.
     *
     * @param  array<int,array<string,mixed>> $qontoAccounts Bank accounts of QontoApi::getBankAccounts()
     * @param  array<int,object>              $bankAccounts  Bank accounts of QontoRepository::getBankAccountsWithQontoLink()
     * @return int                                           Number of bank accounts linked
     */
    public function autoLink(array $qontoAccounts, array $bankAccounts): int
    {
        $linkedQontoIds = array();
        $unlinkedByIban = array();
        foreach ($bankAccounts as $rowid => $bankAccount) {
            if ($bankAccount->qonto_account_id !== '') {
                $linkedQontoIds[dol_strtolower($bankAccount->qonto_account_id)] = true;
                continue;
            }
            $iban = self::normalizeIban((string) $bankAccount->iban);
            if ($iban !== '') {
                $unlinkedByIban[$iban][] = (int) $rowid;
            }
        }

        $count = 0;
        foreach ($qontoAccounts as $qontoAccount) {
            $qontoAccountId = (string) ($qontoAccount['id'] ?? '');
            $iban = self::normalizeIban((string) ($qontoAccount['iban'] ?? ''));
            if ($qontoAccountId === '' || $iban === '' || isset($linkedQontoIds[dol_strtolower($qontoAccountId)])) {
                continue;
            }
            if (count($unlinkedByIban[$iban] ?? array()) !== 1) {
                continue;
            }
            if ($this->writeLink($unlinkedByIban[$iban][0], $qontoAccountId)) {
                unset($unlinkedByIban[$iban]);
                $count++;
            }
        }

        return $count;
    }

    /**
     * Qonto bank accounts that no Dolibarr bank account is linked to.
     *
     * @param  array<int,array<string,mixed>> $qontoAccounts Bank accounts of QontoApi::getBankAccounts()
     * @param  array<int,object>              $bankAccounts  Bank accounts of QontoRepository::getBankAccountsWithQontoLink()
     * @return array<int,array<string,mixed>>                Qonto bank accounts with an ID and no linked bank account
     */
    public static function getUnlinkedQontoAccounts(array $qontoAccounts, array $bankAccounts): array
    {
        $linked = array();
        foreach ($bankAccounts as $bankAccount) {
            if ($bankAccount->qonto_account_id !== '') {
                $linked[dol_strtolower($bankAccount->qonto_account_id)] = true;
            }
        }

        $unlinked = array();
        foreach ($qontoAccounts as $qontoAccount) {
            $id = (string) ($qontoAccount['id'] ?? '');
            if ($id !== '' && !isset($linked[dol_strtolower($id)])) {
                $unlinked[] = $qontoAccount;
            }
        }

        return $unlinked;
    }

    /**
     * Reference suggested for the Dolibarr bank account created from a Qonto bank account: its name in upper case,
     * without accents, other characters than letters and digits replaced by '-', cut to 12 characters (size of
     * llx_bank_account.ref). 'QONTO' when nothing is left. Ends with '-2', '-3'... when the reference is already used.
     *
     * @param  string   $name     Name of the Qonto bank account
     * @param  string[] $usedRefs References already used
     * @return string             Suggested reference
     */
    public static function suggestRef(string $name, array $usedRefs): string
    {
        $ref = dol_strtoupper(dol_string_unaccent($name));
        $ref = trim((string) preg_replace('/[^A-Z0-9]+/', '-', $ref), '-');
        $ref = rtrim(dol_substr($ref, 0, 12), '-');
        $ref = $ref !== '' ? $ref : 'QONTO';

        $base = $ref;
        for ($n = 2; self::isRefUsed($ref, $usedRefs); $n++) {
            $suffix = '-' . $n;
            $ref = rtrim(dol_substr($base, 0, 12 - dol_strlen($suffix)), '-') . $suffix;
        }

        return $ref;
    }

    /**
     * Tell whether a bank account reference is already used, upper and lower case alike.
     *
     * Dolibarr accepts two bank accounts with the same reference, but stores their documents in the same directory: the
     * IBAN certificate of one would replace the one of the other.
     *
     * @param  string   $ref      Reference
     * @param  string[] $usedRefs References already used
     * @return bool               True if the reference is already used
     */
    private static function isRefUsed(string $ref, array $usedRefs): bool
    {
        return in_array(dol_strtolower($ref), array_map('dol_strtolower', $usedRefs), true);
    }

    /**
     * Create the Dolibarr bank account of a Qonto bank account and link it to that Qonto bank account.
     *
     * The bank account gets the currency, IBAN (unless masked), BIC and status of the Qonto bank account, the bank
     * name 'Qonto' (empty for an external account), the organization as owner, and an initial balance of 0 on
     * January 1st of the current year. Its country is the one of the IBAN, else the legal country of the organization.
     *
     * @param  array<string,mixed> $qontoAccount Qonto bank account (QontoApi::getBankAccounts())
     * @param  array<string,mixed> $organization Organization (QontoApi::getOrganization())
     * @param  string              $ref          Reference of the bank account (12 characters at most, unique)
     * @param  string              $label        Label of the bank account (50 characters at most, unique)
     * @param  User                $user         User creating the bank account
     * @return int                               ID of the bank account created, -1 on error ($this->error is set)
     */
    public function createFromQonto(array $qontoAccount, array $organization, string $ref, string $label, User $user): int
    {
        global $langs;

        $this->error = '';
        $langs->load('errors');

        $qontoAccountId = (string) ($qontoAccount['id'] ?? '');
        if ($qontoAccountId === '') {
            $this->error = 'ErrorBadParameters';
            return -1;
        }

        $ref = dol_string_nospecial(trim($ref));
        $label = trim($label);
        if ($ref === '') {
            $this->error = $langs->trans('ErrorFieldRequired', $langs->transnoentitiesnoconv('Ref'));
            return -1;
        }
        if (dol_strlen($ref) > 12) {
            $this->error = $langs->trans('ErrorFieldTooLong', $langs->transnoentitiesnoconv('Ref'));
            return -1;
        }
        if ($label === '') {
            $this->error = $langs->trans('ErrorFieldRequired', $langs->transnoentitiesnoconv('Label'));
            return -1;
        }
        if (dol_strlen($label) > 50) {
            $this->error = $langs->trans('ErrorFieldTooLong', $langs->transnoentitiesnoconv('Label'));
            return -1;
        }
        // Same rule as the bank account card: the accounting code is then required, and it cannot be guessed here
        if (getDolGlobalInt('MAIN_BANK_ACCOUNTANCY_CODE_ALWAYS_REQUIRED')) {
            $this->error = $langs->trans('ErrorFieldRequired', $langs->transnoentitiesnoconv('AccountancyCode'));
            return -1;
        }

        if (!class_exists('QontoRepository')) dol_include_once('/qontosync/class/qontorepository.class.php', 'QontoRepository');
        $repository = new QontoRepository($this->db);
        $bankAccounts = $repository->getBankAccountsWithQontoLink();
        if ($bankAccounts === false) {
            $this->error = 'QontoAccountLinkNotRead';
            return -1;
        }
        if (empty(self::getUnlinkedQontoAccounts(array($qontoAccount), $bankAccounts))) {
            $this->error = 'QontoAccountAlreadyLinked';
            return -1;
        }
        if (self::isRefUsed($ref, array_column($bankAccounts, 'ref'))) {
            $this->error = dol_string_nohtmltag($langs->trans('ErrorRefAlreadyExists', $ref));
            return -1;
        }

        if (!class_exists('Account')) require_once DOL_DOCUMENT_ROOT . '/compta/bank/class/account.class.php';
        if (!function_exists('getCountry')) require_once DOL_DOCUMENT_ROOT . '/core/lib/company.lib.php';

        // A masked IBAN (organization verification pending) keeps its country code, followed by X only
        $iban = self::normalizeIban((string) ($qontoAccount['iban'] ?? ''));
        $ibanMasked = (bool) preg_match('/^[A-Z]{2}X+$/', $iban);
        $countryCode = preg_match('/^[A-Z]{2}/', $iban) ? dol_substr($iban, 0, 2) : dol_strtoupper((string) ($organization['legal_country'] ?? ''));
        // getCountry() gives the rowid as read from the database (a string), or a text when the code is unknown
        $countryId = ($countryCode !== '') ? (int) getCountry($countryCode, '3') : 0;
        if ($countryId <= 0) {
            $this->error = $langs->trans('ErrorFieldRequired', $langs->transnoentitiesnoconv('Country'));
            return -1;
        }

        $currency = dol_strtoupper((string) ($qontoAccount['currency'] ?? ''));
        $ownerName = (string) ($organization['legal_name'] ?? '');

        $account = new Account($this->db);
        $account->ref = $ref;
        $account->label = $label;
        $account->type = Account::TYPE_CURRENT;
        $account->status = (($qontoAccount['status'] ?? '') === 'closed') ? Account::STATUS_CLOSED : Account::STATUS_OPEN;
        $account->clos = $account->status;
        $account->rappro = 1;
        $account->bank = empty($qontoAccount['is_external_account']) ? 'Qonto' : '';
        $account->iban = $ibanMasked ? '' : $iban;
        $account->bic = (string) ($qontoAccount['bic'] ?? '');
        $account->currency_code = preg_match('/^[A-Z]{3}$/', $currency) ? $currency : getDolCurrency();
        $account->country_id = $countryId;
        $account->owner_name = $ownerName !== '' ? $ownerName : (string) ($organization['name'] ?? '');
        $account->owner_address = (string) ($organization['legal_address'] ?? '');
        $account->balance = 0;
        $account->date_solde = dol_mktime(12, 0, 0, 1, 1, (int) dol_print_date(dol_now(), '%Y'));
        $account->array_options['options_' . self::EXTRAFIELD] = $qontoAccountId;

        $id = $account->create($user);
        if ($id <= 0) {
            // Account::create() gives a message already translated and HTML-encoded: decoded, the caller encodes it
            $this->error = $account->error !== '' ? dol_html_entity_decode($account->error, ENT_QUOTES) : 'QontoAccountLinkNotSaved';
            dol_syslog(__METHOD__ . ": Unable to create the bank account of Qonto bank account " . qontosyncLogValue($qontoAccountId, 36), LOG_ERR);
            return -1;
        }

        dol_syslog(__METHOD__ . ": Bank account " . (int) $id . " created and linked to Qonto bank account " . qontosyncLogValue($qontoAccountId, 36), LOG_INFO);
        return (int) $id;
    }

    /**
     * Values of a Dolibarr bank account that differ from its Qonto bank account: IBAN, BIC, currency and status
     * (open/closed). The label is never compared: it is chosen in Dolibarr. A masked IBAN (organization verification
     * pending), an empty IBAN or BIC (external account) and a currency that is not a 3-letter code are not compared.
     *
     * @param  array<string,mixed> $qontoAccount Qonto bank account (QontoApi::getBankAccounts())
     * @param  object              $bankAccount  Dolibarr bank account with iban, bic, currency_code and status
     *                                           (a row of QontoRepository::getBankAccountsWithQontoLink(), or an Account)
     * @return array<string,array{old:string,new:string}> Changes keyed by field ('iban', 'bic', 'currency', 'status');
     *                                           status values are 'open' and 'closed'
     */
    public static function getQontoChanges(array $qontoAccount, object $bankAccount): array
    {
        $changes = array();

        $iban = self::normalizeIban((string) ($qontoAccount['iban'] ?? ''));
        if ($iban !== '' && !preg_match('/^[A-Z]{2}X+$/', $iban) && self::normalizeIban((string) $bankAccount->iban) !== $iban) {
            $changes['iban'] = array('old' => (string) $bankAccount->iban, 'new' => $iban);
        }

        $bic = dol_strtoupper(trim((string) ($qontoAccount['bic'] ?? '')));
        if ($bic !== '' && dol_strtoupper(trim((string) $bankAccount->bic)) !== $bic) {
            $changes['bic'] = array('old' => (string) $bankAccount->bic, 'new' => $bic);
        }

        $currency = dol_strtoupper((string) ($qontoAccount['currency'] ?? ''));
        if (preg_match('/^[A-Z]{3}$/', $currency) && (string) $bankAccount->currency_code !== $currency) {
            $changes['currency'] = array('old' => (string) $bankAccount->currency_code, 'new' => $currency);
        }

        $closedInDolibarr = ((int) $bankAccount->status === Account::STATUS_CLOSED);
        $closedInQonto = (($qontoAccount['status'] ?? '') === 'closed');
        if ($closedInDolibarr !== $closedInQonto) {
            $changes['status'] = array('old' => $closedInDolibarr ? 'closed' : 'open', 'new' => $closedInQonto ? 'closed' : 'open');
        }

        return $changes;
    }

    /**
     * Update a Dolibarr bank account from its Qonto bank account, for the chosen fields that differ
     * (see getQontoChanges()). The status is changed like the bank account card does (Account::setStatut()).
     *
     * @param  int                 $accountId    Dolibarr bank account ID, linked to $qontoAccount
     * @param  array<string,mixed> $qontoAccount Qonto bank account (QontoApi::getBankAccounts())
     * @param  string[]            $fields       Fields to update among 'iban', 'bic', 'currency', 'status'
     * @param  User                $user         User updating the bank account
     * @return int                               Number of fields updated, -1 on error ($this->error is set)
     */
    public function applyQontoChanges(int $accountId, array $qontoAccount, array $fields, User $user): int
    {
        $this->error = '';

        if (!$this->initAccount($accountId) || !$this->isAccountAllowed()) {
            $this->error = 'BankAccountNotFound';
            return -1;
        }
        $linkedTo = (string) ($this->account->array_options['options_' . self::EXTRAFIELD] ?? '');
        if ($linkedTo === '' || strcasecmp($linkedTo, (string) ($qontoAccount['id'] ?? '')) !== 0) {
            $this->error = 'BankAccountNotLinked';
            return -1;
        }

        // Changes computed again from the values in the database, the request only chooses the fields
        $changes = array_intersect_key(self::getQontoChanges($qontoAccount, $this->account), array_flip($fields));
        if (empty($changes)) {
            return 0;
        }

        $transactionLevel = (int) $this->db->transaction_opened;
        $this->db->begin();

        if (isset($changes['iban']) || isset($changes['bic']) || isset($changes['currency'])) {
            if (isset($changes['iban'])) {
                $this->account->iban = $changes['iban']['new'];
            }
            if (isset($changes['bic'])) {
                $this->account->bic = $changes['bic']['new'];
            }
            if (isset($changes['currency'])) {
                $this->account->currency_code = $changes['currency']['new'];
            }
            if ($this->account->update($user) < 0) {
                $this->rollbackTo($transactionLevel);
                $this->error = $this->account->error !== '' ? dol_html_entity_decode($this->account->error, ENT_QUOTES) : 'QontoAccountNotUpdated';
                dol_syslog(__METHOD__ . ": Unable to update bank account " . (int) $accountId, LOG_ERR);
                return -1;
            }
        }

        if (isset($changes['status'])) {
            $status = ($changes['status']['new'] === 'closed') ? Account::STATUS_CLOSED : Account::STATUS_OPEN;
            if ($this->account->setStatut($status, null, '', 'BANKACCOUNT_MODIFY') < 0) {
                $this->rollbackTo($transactionLevel);
                $this->error = $this->account->error !== '' ? dol_html_entity_decode($this->account->error, ENT_QUOTES) : 'QontoAccountNotUpdated';
                dol_syslog(__METHOD__ . ": Unable to change the status of bank account " . (int) $accountId, LOG_ERR);
                return -1;
            }
        }

        $this->db->commit();

        dol_syslog(__METHOD__ . ": Bank account " . (int) $accountId . " updated from Qonto (" . implode(', ', array_keys($changes)) . ")", LOG_INFO);
        return count($changes);
    }

    /**
     * Roll back the SQL transactions opened since a level, the ones that Dolibarr left open included: on an error,
     * Account::update() can return without closing its own. A transaction left open would lose all that the request
     * writes next.
     *
     * @param  int  $level Value of $this->db->transaction_opened to go back to
     * @return void
     */
    private function rollbackTo(int $level): void
    {
        while ((int) $this->db->transaction_opened > $level) {
            $this->db->rollback();
        }
    }

    /**
     * Tell whether Qonto delivers the IBAN certificate of a Qonto bank account: an active account, not external, with
     * its IBAN created (not masked). Qonto also requires the organization to have passed its compliance checks, which
     * only the API call tells.
     *
     * @param  array<string,mixed> $qontoAccount Qonto bank account (QontoApi::getBankAccounts())
     * @return bool                              True if the IBAN certificate can be asked for
     */
    public static function canGetIbanCertificate(array $qontoAccount): bool
    {
        $iban = self::normalizeIban((string) ($qontoAccount['iban'] ?? ''));

        return ($qontoAccount['status'] ?? '') === 'active' && empty($qontoAccount['is_external_account'])
            && $iban !== '' && !preg_match('/^[A-Z]{2}X+$/', $iban);
    }

    /**
     * Write or clear the extrafield qonto_account_id of a Dolibarr bank account of an allowed entity.
     *
     * The link is written with CommonObject::updateExtraField(). It is cleared to NULL by QontoRepository:
     * updateExtraField() writes nothing for a null value and stores '' for an empty one, and two '' values
     * would break the unique index of the extrafield.
     *
     * @param  int         $accountId      Dolibarr bank account ID
     * @param  string|null $qontoAccountId ID of the Qonto bank account, null to remove the link
     * @return bool                        True if written, false otherwise ($this->error is set)
     */
    private function writeLink(int $accountId, ?string $qontoAccountId): bool
    {
        if (!$this->initAccount($accountId) || !$this->isAccountAllowed()) {
            $this->error = 'BankAccountNotFound';
            return false;
        }

        if ($qontoAccountId === null) {
            if (!class_exists('QontoRepository')) dol_include_once('/qontosync/class/qontorepository.class.php', 'QontoRepository');
            $repository = new QontoRepository($this->db);
            $written = $repository->clearQontoAccountLink((int) $this->account->id);
        } else {
            $this->account->array_options['options_' . self::EXTRAFIELD] = $qontoAccountId;
            // 0: nothing written (extrafield not defined or extrafields disabled)
            $written = $this->account->updateExtraField(self::EXTRAFIELD) > 0;
        }

        if (!$written) {
            dol_syslog(__METHOD__ . ": Unable to write the Qonto link of bank account " . (int) $accountId, LOG_ERR);
            $this->error = 'QontoAccountLinkNotSaved';
            return false;
        }

        dol_syslog(__METHOD__ . ": Bank account " . (int) $accountId . ($qontoAccountId === null ? " unlinked from Qonto" : " linked to Qonto bank account " . qontosyncLogValue($qontoAccountId, 36)), LOG_INFO);
        return true;
    }
}
