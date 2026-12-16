<?php
/*
 * QontoSync dolibarr module
 * @file       class/bank/linker.class.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

namespace QontoSync;

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

if (!function_exists('qontosyncLogValue')) dol_include_once('/qontosync/lib/qontosync.lib.php');
if (!trait_exists(AccountTrait::class)) dol_include_once('/qontosync/class/bank/account.trait.php');
if (!class_exists(Account::class)) dol_include_once('/qontosync/class/bank/account.class.php', Account::class);
if (!class_exists('Account')) require_once DOL_DOCUMENT_ROOT . '/compta/bank/class/account.class.php';

/**
 * Links a Dolibarr bank account to a bank account of the Qonto organization.
 *
 * The link is the ID of the Qonto bank account, stored in the extrafield qonto_account_id of the Dolibarr bank account.
 * A Qonto bank account is linked to one Dolibarr bank account at most.
 *
 * SECURITY WARNING - SQL INJECTIONS
 * As this module relies on standard Dolibarr $db abstraction (no prepared statements),
 * ANY dynamic variable injected in SQL strings MUST strictly follow these rules:
 * - Numerical IDs MUST be casted to integer: (int)$id
 * - Strings MUST be escaped: $this->db->escape($string)
 * - Arrays/Lists MUST be validated before implode()
 */
class AccountLinker
{
    use AccountTrait;

    /** @var string Name of the extrafield holding the ID of the Qonto bank account */
    const EXTRAFIELD = 'qonto_account_id';

    /** @var \DoliDB */
    private $db;

    /** @var string Translation key of the last error */
    public $error = '';

    /**
     * Constructor
     *
     * @param \DoliDB           $db          Database handler
     * @param \Account|int|null $accountOrId Account object or ID
     */
    public function __construct(\DoliDB $db, $accountOrId = null)
    {
        $this->db = $db;
        if ($accountOrId !== null) $this->initAccount($accountOrId);
    }

    /**
     * Link the bank account to a Qonto bank account, in place of the one it was linked to if any.
     *
     * The same Qonto bank account on two bank accounts is refused by the database: the extrafield is declared unique in
     * modQontosync::init() (addExtraField() with $unique = 1), so the save fails and the method returns -1.
     *
     * @param  string $qontoAccountId ID of the Qonto bank account
     * @return int                    1 on success, -1 on error
     */
    public function link(string $qontoAccountId): int
    {
        if (!$this->isAccountAllowed()) {
            return -1;
        }

        // An empty link is NULL, written by unlink(): two '' values would break the unique index of the extrafield
        if ($qontoAccountId === '') {
            dol_syslog(__METHOD__ . ": Error on input parameters", LOG_ERR);
            return -1;
        }

        // Read before the write (it loads the extrafields of an Account given without them), to restore it on error
        $previous = $this->qontoAccountId();

        $this->account->array_options['options_' . self::EXTRAFIELD] = $qontoAccountId;
        // 0: nothing written (extrafield not defined or extrafields disabled)
        if ($this->account->updateExtraField(self::EXTRAFIELD) <= 0) {
            $this->account->array_options['options_' . self::EXTRAFIELD] = ($previous !== '') ? $previous : null;
            dol_syslog(__METHOD__ . ": Unable to write the Qonto link of bank account " . (int) $this->account->id, LOG_ERR);
            return -1;
        }

        dol_syslog(__METHOD__ . ": Bank account " . (int) $this->account->id . " linked to Qonto bank account " . qontosyncLogValue($qontoAccountId, 36), LOG_INFO);
        return 1;
    }

    /**
     * Remove the link between the bank account and its Qonto bank account.
     *
     * @return int 1 on success (also when the bank account had no link), -1 on error
     */
    public function unlink(): int
    {
        if (!$this->isAccountAllowed()) {
            return -1;
        }

        // Direct SQL to force NULL: CommonObject::updateExtraField() writes nothing for a null value and stores '' for
        // an empty one, and two '' values would break the unique index of the extrafield
        $sql = "UPDATE " . $this->db->prefix() . "bank_account_extrafields";
        $sql .= " SET qonto_account_id = NULL";
        $sql .= " WHERE fk_object = " . (int) $this->account->id;
        if (!$this->db->query($sql)) {
            dol_syslog(__METHOD__ . ": Unable to clear the Qonto link of bank account " . (int) $this->account->id, LOG_ERR);
            return -1;
        }
        $this->account->array_options['options_' . self::EXTRAFIELD] = null;

        dol_syslog(__METHOD__ . ": Bank account " . (int) $this->account->id . " unlinked from Qonto", LOG_INFO);
        return 1;
    }

    /**
     * Link the Qonto bank accounts that are not linked yet to the unlinked Dolibarr bank account having the same IBAN.
     *
     * A Qonto bank account is linked only when exactly one unlinked Dolibarr bank account has its IBAN. A masked IBAN
     * (organization verification pending) matches no Dolibarr bank account.
     *
     * @param  array<int,array<string,mixed>> $qontoAccounts Bank accounts of Api::getBankAccounts()
     * @param  array<int,object>              $bankAccounts  Bank accounts of AccountRepo::getBankAccountsWithQontoLink()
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
            $iban = Account::normalizeIban((string) $bankAccount->iban);
            if ($iban !== '') {
                $unlinkedByIban[$iban][] = (int) $rowid;
            }
        }

        $count = 0;
        foreach ($qontoAccounts as $qontoAccount) {
            $qontoAccountId = (string) ($qontoAccount['id'] ?? '');
            $iban = Account::normalizeIban((string) ($qontoAccount['iban'] ?? ''));
            if ($qontoAccountId === '' || $iban === '' || isset($linkedQontoIds[dol_strtolower($qontoAccountId)])) {
                continue;
            }
            if (count($unlinkedByIban[$iban] ?? array()) !== 1) {
                continue;
            }
            if ($this->initAccount($unlinkedByIban[$iban][0]) && $this->link($qontoAccountId) > 0) {
                unset($unlinkedByIban[$iban]);
                $count++;
            }
        }

        return $count;
    }

    /**
     * Qonto bank accounts that no Dolibarr bank account is linked to.
     *
     * @param  array<int,array<string,mixed>> $qontoAccounts Bank accounts of Api::getBankAccounts()
     * @param  array<int,object>              $bankAccounts  Bank accounts of AccountRepo::getBankAccountsWithQontoLink()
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
     * Set the owner country code of a bank account from its owner country ID: \Account::fetch() does not load it, and
     * getQontoChanges() compares it.
     *
     * @param  \Account $account Bank account, fetched
     * @return void
     */
    public static function loadOwnerCountryCode(\Account $account): void
    {
        if (!function_exists('getCountry')) require_once DOL_DOCUMENT_ROOT . '/core/lib/company.lib.php';

        // getCountry() gives a text ('NotDefined', 'Error') when it does not find the country
        $code = ((int) $account->owner_country_id > 0) ? (string) getCountry((int) $account->owner_country_id, '2') : '';
        $account->owner_country_code = preg_match('/^[A-Z]{2}$/', $code) ? $code : '';
    }

    /**
     * Create the Dolibarr bank account of a Qonto bank account and link it to that Qonto bank account.
     *
     * The bank account gets the currency, IBAN (unless masked), BIC and status of the Qonto bank account, the bank
     * name 'Qonto' (empty for an external account), the bank address, state and web site of Qonto
     * (Account::getBankAddress(), Account::getBankStateCode(), Account::getBankUrl()), the organization as owner
     * (Account::getOwner()), and an initial balance of 0 on January 1st of the current year. Its country is the one
     * of the IBAN, else the legal country of the organization.
     *
     * @param  array<string,mixed> $qontoAccount Qonto bank account (Api::getBankAccounts())
     * @param  array<string,mixed> $organization Organization (Api::getOrganization())
     * @param  string              $ref          Reference of the bank account (12 characters at most, unique)
     * @param  string              $label        Label of the bank account (50 characters at most, unique)
     * @param  \User               $user         User creating the bank account
     * @return int                               ID of the bank account created, -1 on error ($this->error is set)
     */
    public function createFromQonto(array $qontoAccount, array $organization, string $ref, string $label, \User $user): int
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

        if (!class_exists(AccountRepo::class)) dol_include_once('/qontosync/class/bank/repository.class.php', AccountRepo::class);
        $repository = new AccountRepo($this->db);
        $bankAccounts = $repository->getBankAccountsWithQontoLink();
        if ($bankAccounts === false) {
            $this->error = 'QontoAccountLinkNotRead';
            return -1;
        }
        if (empty(self::getUnlinkedQontoAccounts(array($qontoAccount), $bankAccounts))) {
            $this->error = 'QontoAccountAlreadyLinked';
            return -1;
        }
        if (Account::isRefUsed($ref, array_column($bankAccounts, 'ref'))) {
            $this->error = dol_string_nohtmltag($langs->trans('ErrorRefAlreadyExists', $ref));
            return -1;
        }

        if (!class_exists('Account')) require_once DOL_DOCUMENT_ROOT . '/compta/bank/class/account.class.php';
        if (!function_exists('getCountry')) require_once DOL_DOCUMENT_ROOT . '/core/lib/company.lib.php';

        // A masked IBAN (organization verification pending) keeps its country code, followed by X only
        $iban = Account::normalizeIban((string) ($qontoAccount['iban'] ?? ''));
        $ibanMasked = (bool) preg_match('/^[A-Z]{2}X+$/', $iban);
        $countryCode = preg_match('/^[A-Z]{2}/', $iban) ? dol_substr($iban, 0, 2) : dol_strtoupper((string) ($organization['legal_country'] ?? ''));
        // getCountry() gives the rowid as read from the database (a string), or a text when the code is unknown
        $countryId = ($countryCode !== '') ? (int) getCountry($countryCode, '3') : 0;
        if ($countryId <= 0) {
            $this->error = $langs->trans('ErrorFieldRequired', $langs->transnoentitiesnoconv('Country'));
            return -1;
        }

        $currency = dol_strtoupper((string) ($qontoAccount['currency'] ?? ''));
        $owner = Account::getOwner($organization);
        $ownerCountryId = ($owner['country'] !== '') ? (int) getCountry($owner['country'], '3') : 0;

        $account = new \Account($this->db);
        $account->ref = $ref;
        $account->label = $label;
        $account->type = \Account::TYPE_CURRENT;
        $account->status = (($qontoAccount['status'] ?? '') === 'closed') ? \Account::STATUS_CLOSED : \Account::STATUS_OPEN;
        $account->clos = $account->status;
        $account->rappro = 1;
        $account->bank = empty($qontoAccount['is_external_account']) ? 'Qonto' : '';
        $account->address = Account::getBankAddress($qontoAccount);
        $stateCode = Account::getBankStateCode($qontoAccount, $countryCode);
        $account->state_id = ($stateCode !== '') ? max(0, (int) $repository->getStateId($stateCode, $countryCode)) : 0;
        $account->url = Account::getBankUrl($qontoAccount);
        $account->iban = $ibanMasked ? '' : $iban;
        $account->bic = (string) ($qontoAccount['bic'] ?? '');
        $account->currency_code = preg_match('/^[A-Z]{3}$/', $currency) ? $currency : getDolCurrency();
        $account->country_id = $countryId;
        $account->owner_name = $owner['name'];
        $account->owner_address = $owner['address'];
        $account->owner_country_id = max(0, $ownerCountryId);
        $account->balance = 0;
        $account->date_solde = dol_mktime(12, 0, 0, 1, 1, (int) dol_print_date(dol_now(), '%Y'));
        $account->array_options['options_' . self::EXTRAFIELD] = $qontoAccountId;

        $id = $account->create($user);
        if ($id <= 0) {
            // \Account::create() gives a message already translated and HTML-encoded: decoded, the caller encodes it
            $this->error = $account->error !== '' ? dol_html_entity_decode($account->error, ENT_QUOTES) : 'QontoAccountLinkNotSaved';
            dol_syslog(__METHOD__ . ": Unable to create the bank account of Qonto bank account " . qontosyncLogValue($qontoAccountId, 36), LOG_ERR);
            return -1;
        }

        dol_syslog(__METHOD__ . ": Bank account " . (int) $id . " created and linked to Qonto bank account " . qontosyncLogValue($qontoAccountId, 36), LOG_INFO);
        return (int) $id;
    }

    /**
     * Values of a Dolibarr bank account that differ from its Qonto bank account: label, IBAN, BIC, currency, status
     * (open/closed), bank address, state and web site, and name, address and country of the owner. The label is
     * compared to the one made from the name of the Qonto bank account (Account::suggestLabel()), the bank address,
     * state and web site to the ones of Qonto (Account::getBankAddress(), Account::getBankStateCode(),
     * Account::getBankUrl()), the owner to the one made from the organization (Account::getOwner()).
     * An empty name, a masked IBAN (organization verification pending), an empty IBAN or BIC (external account), a
     * currency that is not a 3-letter code, an empty bank address, state or web site and an empty value of the owner
     * are not compared.
     *
     * @param  array<string,mixed> $qontoAccount Qonto bank account (Api::getBankAccounts())
     * @param  object              $bankAccount  Dolibarr bank account with label, iban, bic, currency_code, status,
     *                                           address, country_code, state_code, url, owner_name, owner_address and
     *                                           owner_country_code (a row of
     *                                           AccountRepo::getBankAccountsWithQontoLink(), or an Account after
     *                                           loadOwnerCountryCode())
     * @param  array<string,mixed> $organization Organization (Api::getOrganization())
     * @return array<string,array{old:string,new:string}> Changes keyed by field ('label', 'iban', 'bic', 'currency',
     *                                           'status', 'address', 'state', 'url', 'owner_name', 'owner_address',
     *                                           'owner_country'); status values are 'open' and 'closed', state ones
     *                                           are state codes, owner_country ones are country codes
     */
    public static function getQontoChanges(array $qontoAccount, object $bankAccount, array $organization): array
    {
        $changes = array();

        $label = Account::suggestLabel($qontoAccount);
        if ($label !== '' && (string) $bankAccount->label !== $label) {
            $changes['label'] = array('old' => (string) $bankAccount->label, 'new' => $label);
        }

        $iban = Account::normalizeIban((string) ($qontoAccount['iban'] ?? ''));
        if ($iban !== '' && !preg_match('/^[A-Z]{2}X+$/', $iban) && Account::normalizeIban((string) $bankAccount->iban) !== $iban) {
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

        $closedInDolibarr = ((int) $bankAccount->status === \Account::STATUS_CLOSED);
        $closedInQonto = (($qontoAccount['status'] ?? '') === 'closed');
        if ($closedInDolibarr !== $closedInQonto) {
            $changes['status'] = array('old' => $closedInDolibarr ? 'closed' : 'open', 'new' => $closedInQonto ? 'closed' : 'open');
        }

        $address = Account::getBankAddress($qontoAccount);
        if ($address !== '' && Account::cleanBankAddress((string) $bankAccount->address) !== $address) {
            $changes['address'] = array('old' => (string) $bankAccount->address, 'new' => $address);
        }

        $stateCode = Account::getBankStateCode($qontoAccount, (string) $bankAccount->country_code);
        if ($stateCode !== '' && (string) $bankAccount->state_code !== $stateCode) {
            $changes['state'] = array('old' => (string) $bankAccount->state_code, 'new' => $stateCode);
        }

        $url = Account::getBankUrl($qontoAccount);
        if ($url !== '' && trim((string) $bankAccount->url) !== $url) {
            $changes['url'] = array('old' => (string) $bankAccount->url, 'new' => $url);
        }

        $owner = Account::getOwner($organization);
        if ($owner['name'] !== '' && trim((string) $bankAccount->owner_name) !== $owner['name']) {
            $changes['owner_name'] = array('old' => (string) $bankAccount->owner_name, 'new' => $owner['name']);
        }
        if ($owner['address'] !== '' && trim((string) $bankAccount->owner_address) !== $owner['address']) {
            $changes['owner_address'] = array('old' => (string) $bankAccount->owner_address, 'new' => $owner['address']);
        }
        if ($owner['country'] !== '' && dol_strtoupper((string) $bankAccount->owner_country_code) !== $owner['country']) {
            $changes['owner_country'] = array('old' => (string) $bankAccount->owner_country_code, 'new' => $owner['country']);
        }

        return $changes;
    }

    /**
     * Update a Dolibarr bank account from its Qonto bank account, for the chosen fields that differ
     * (see getQontoChanges()). The status is changed like the bank account card does (\Account::setStatut()).
     * Nothing is updated when the label is chosen and another bank account of the entity already has it, or when the
     * state or the owner country is chosen and Dolibarr does not know it.
     *
     * @param  int                 $accountId    Dolibarr bank account ID, linked to $qontoAccount
     * @param  array<string,mixed> $qontoAccount Qonto bank account (Api::getBankAccounts())
     * @param  array<string,mixed> $organization Organization (Api::getOrganization())
     * @param  string[]            $fields       Fields to update among 'label', 'iban', 'bic', 'currency', 'status',
     *                                           'address', 'state', 'url', 'owner_name', 'owner_address',
     *                                           'owner_country'
     * @param  \User               $user         User updating the bank account
     * @return int                               Number of fields updated, -1 on error ($this->error is set)
     */
    public function applyQontoChanges(int $accountId, array $qontoAccount, array $organization, array $fields, \User $user): int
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
        self::loadOwnerCountryCode($this->account);
        $changes = array_intersect_key(self::getQontoChanges($qontoAccount, $this->account, $organization), array_flip($fields));
        if (empty($changes)) {
            return 0;
        }

        if (!class_exists(AccountRepo::class)) dol_include_once('/qontosync/class/bank/repository.class.php', AccountRepo::class);
        $repository = new AccountRepo($this->db);

        if (isset($changes['label'])) {
            // The label is unique in the entity: checked here, as \Account::update() prints the SQL error of a duplicate
            $labelUsed = $repository->isBankAccountLabelUsed($changes['label']['new'], (int) $this->account->entity, (int) $accountId);
            if ($labelUsed !== false) {
                $this->error = ($labelUsed === null) ? 'QontoAccountNotUpdated' : 'ErrorBankLabelAlreadyExists';
                return -1;
            }
        }

        $stateId = 0;
        if (isset($changes['state'])) {
            // A state that the State field of the bank account card would not offer is refused (null: SQL error)
            $stateId = (int) $repository->getStateId($changes['state']['new'], (string) $this->account->country_code);
            if ($stateId <= 0) {
                $this->error = 'QontoAccountNotUpdated';
                return -1;
            }
        }

        $ownerCountryId = 0;
        if (isset($changes['owner_country'])) {
            // getCountry() gives a text ('NotDefined', 'Error') when it does not find the country
            $ownerCountryId = (int) getCountry($changes['owner_country']['new'], '3');
            if ($ownerCountryId <= 0) {
                $this->error = 'QontoAccountNotUpdated';
                return -1;
            }
        }

        $transactionLevel = (int) $this->db->transaction_opened;
        $this->db->begin();

        // All the values but the status are written by \Account::update()
        if (!empty(array_diff_key($changes, array('status' => true)))) {
            if (isset($changes['address'])) {
                $this->account->address = $changes['address']['new'];
            }
            if (isset($changes['state'])) {
                $this->account->state_id = $stateId;
            }
            if (isset($changes['url'])) {
                $this->account->url = $changes['url']['new'];
            }
            if (isset($changes['owner_name'])) {
                $this->account->owner_name = $changes['owner_name']['new'];
            }
            if (isset($changes['owner_address'])) {
                $this->account->owner_address = $changes['owner_address']['new'];
            }
            if (isset($changes['owner_country'])) {
                $this->account->owner_country_id = $ownerCountryId;
            }
            if (isset($changes['label'])) {
                $this->account->label = $changes['label']['new'];
            }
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
            $status = ($changes['status']['new'] === 'closed') ? \Account::STATUS_CLOSED : \Account::STATUS_OPEN;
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
     * \Account::update() can return without closing its own. A transaction left open would lose all that the request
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
}
