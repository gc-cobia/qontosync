<?php
/*
 * QontoSync dolibarr module
 * @file       class/bankaccount/bankaccountlinker.class.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

namespace QontoSync;

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

if (!function_exists('qontosyncLogValue')) dol_include_once('/qontosync/lib/qontosync.lib.php');
if (!trait_exists(AccountTrait::class)) dol_include_once('/qontosync/class/bankaccount/account.trait.php');
if (!class_exists('Account')) require_once DOL_DOCUMENT_ROOT . '/compta/bank/class/account.class.php';

/**
 * Links Dolibarr bank accounts to the bank accounts of the Qonto organization.
 *
 * The link is the ID of the Qonto bank account, stored in the extrafield qonto_account_id of the Dolibarr bank account.
 * A Qonto bank account is linked to one Dolibarr bank account at most.
 */
class BankAccountLinker
{
    use AccountTrait;

    /** @var string Name of the extrafield holding the ID of the Qonto bank account */
    const EXTRAFIELD = 'qonto_account_id';

    /** @var string Bank address (domiciliation) of the Qonto bank accounts, which the Qonto API does not give */
    const BANK_ADDRESS = 'Qonto SA, 6 impasse Bonne Nouvelle, 75010 Paris, France';

    /** @var string Code of the country of BANK_ADDRESS */
    const BANK_COUNTRY_CODE = 'FR';

    /** @var string Code of the state (department) of BANK_ADDRESS, in BANK_COUNTRY_CODE */
    const BANK_STATE_CODE = '75';

    /** @var string Web site of Qonto, for the Web field of the Qonto bank accounts */
    const BANK_URL = 'https://qonto.com/';

    /** @var \DoliDB */
    private $db;

    /** @var string Translation key of the last error */
    public $error = '';

    /**
     * Constructor
     *
     * @param \DoliDB $db Database handler
     */
    public function __construct(\DoliDB $db)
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
     * Label of the Dolibarr bank account of a Qonto bank account: its name, prefixed with 'Qonto' unless it is an
     * external account (like the bank name, see createFromQonto()) or the name already starts with 'Qonto' (whatever
     * the case), cut to the 50 characters of a Dolibarr label.
     *
     * @param  array<string,mixed> $qontoAccount Qonto bank account (QontoApi::getBankAccounts())
     * @return string                            Label, '' if the Qonto bank account has no name
     */
    public static function suggestLabel(array $qontoAccount): string
    {
        $name = trim((string) ($qontoAccount['name'] ?? ''));
        if ($name === '') {
            return '';
        }
        if (empty($qontoAccount['is_external_account']) && stripos($name, 'Qonto') !== 0) {
            $name = 'Qonto ' . $name;
        }

        return trim(dol_substr($name, 0, 50));
    }

    /**
     * Clean a bank address as it is compared and stored: line breaks as \n, no space around, cut to the 255 characters
     * of the Dolibarr field.
     *
     * @param  string $address Bank address, as typed or as stored
     * @return string          Cleaned bank address
     */
    public static function cleanBankAddress(string $address): string
    {
        return trim(dol_substr(trim(str_replace(array("\r\n", "\r"), "\n", $address)), 0, 255));
    }

    /**
     * Bank address (domiciliation) of the Dolibarr bank account of a Qonto bank account. The Qonto API does not give
     * it: it is the fixed BANK_ADDRESS. None for an external account, held by another bank.
     *
     * @param  array<string,mixed> $qontoAccount Qonto bank account (QontoApi::getBankAccounts())
     * @return string                            Bank address, '' if there is none
     */
    public static function getBankAddress(array $qontoAccount): string
    {
        if (!empty($qontoAccount['is_external_account'])) {
            return '';
        }

        return self::cleanBankAddress(self::BANK_ADDRESS);
    }

    /**
     * Code of the state (department) of the Dolibarr bank account of a Qonto bank account: the one of BANK_ADDRESS.
     * None for an external account, held by another bank, nor for a bank account of another country than
     * BANK_ADDRESS: Dolibarr only offers the states of the country of the bank account.
     *
     * @param  array<string,mixed> $qontoAccount Qonto bank account (QontoApi::getBankAccounts())
     * @param  string              $countryCode  Code of the country of the Dolibarr bank account
     * @return string                            State code, '' if there is none
     */
    public static function getBankStateCode(array $qontoAccount, string $countryCode): string
    {
        if (!empty($qontoAccount['is_external_account']) || dol_strtoupper($countryCode) !== self::BANK_COUNTRY_CODE) {
            return '';
        }

        return self::BANK_STATE_CODE;
    }

    /**
     * Web site of the bank of the Dolibarr bank account of a Qonto bank account: the fixed BANK_URL. None for an
     * external account, held by another bank.
     *
     * @param  array<string,mixed> $qontoAccount Qonto bank account (QontoApi::getBankAccounts())
     * @return string                            URL, '' if there is none
     */
    public static function getBankUrl(array $qontoAccount): string
    {
        return empty($qontoAccount['is_external_account']) ? self::BANK_URL : '';
    }

    /**
     * Owner of the Dolibarr bank accounts of a Qonto organization, from its legal information: name (legal_name, else
     * name), address (legal_address) and country (legal_country). The name and the address are cut to the size of the
     * Dolibarr fields (60 and 255 characters). Qonto gives the address as one text: the zip code and the town of the
     * owner are not set apart.
     *
     * @param  array<string,mixed> $organization Organization (QontoApi::getOrganization())
     * @return array{name:string,address:string,country:string} Country: 2-letter code in upper case, '' if it is not one
     */
    public static function getOwner(array $organization): array
    {
        $name = trim((string) ($organization['legal_name'] ?? ''));
        if ($name === '') {
            $name = trim((string) ($organization['name'] ?? ''));
        }
        $country = dol_strtoupper(trim((string) ($organization['legal_country'] ?? '')));

        return array(
            'name' => trim(dol_substr($name, 0, 60)),
            'address' => trim(dol_substr(trim((string) ($organization['legal_address'] ?? '')), 0, 255)),
            'country' => preg_match('/^[A-Z]{2}$/', $country) ? $country : ''
        );
    }

    /**
     * Set the owner country code of a bank account from its owner country ID: Account::fetch() does not load it, and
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
     * name 'Qonto' (empty for an external account), the bank address, state and web site of Qonto (getBankAddress(),
     * getBankStateCode(), getBankUrl()), the organization as owner (getOwner()), and an initial balance of 0 on
     * January 1st of the current year. Its country is the one of the IBAN, else the legal country of the organization.
     *
     * @param  array<string,mixed> $qontoAccount Qonto bank account (QontoApi::getBankAccounts())
     * @param  array<string,mixed> $organization Organization (QontoApi::getOrganization())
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

        if (!class_exists('QontoRepository')) dol_include_once('/qontosync/class/repository.class.php', 'QontoRepository');
        $repository = new \QontoRepository($this->db);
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
        $owner = self::getOwner($organization);
        $ownerCountryId = ($owner['country'] !== '') ? (int) getCountry($owner['country'], '3') : 0;

        $account = new \Account($this->db);
        $account->ref = $ref;
        $account->label = $label;
        $account->type = \Account::TYPE_CURRENT;
        $account->status = (($qontoAccount['status'] ?? '') === 'closed') ? \Account::STATUS_CLOSED : \Account::STATUS_OPEN;
        $account->clos = $account->status;
        $account->rappro = 1;
        $account->bank = empty($qontoAccount['is_external_account']) ? 'Qonto' : '';
        $account->address = self::getBankAddress($qontoAccount);
        $stateCode = self::getBankStateCode($qontoAccount, $countryCode);
        $account->state_id = ($stateCode !== '') ? max(0, (int) $repository->getStateId($stateCode, $countryCode)) : 0;
        $account->url = self::getBankUrl($qontoAccount);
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
            // Account::create() gives a message already translated and HTML-encoded: decoded, the caller encodes it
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
     * compared to the one made from the name of the Qonto bank account (suggestLabel()), the bank address, state and
     * web site to the ones of Qonto (getBankAddress(), getBankStateCode(), getBankUrl()), the owner to the one made
     * from the organization (getOwner()).
     * An empty name, a masked IBAN (organization verification pending), an empty IBAN or BIC (external account), a
     * currency that is not a 3-letter code, an empty bank address, state or web site and an empty value of the owner
     * are not compared.
     *
     * @param  array<string,mixed> $qontoAccount Qonto bank account (QontoApi::getBankAccounts())
     * @param  object              $bankAccount  Dolibarr bank account with label, iban, bic, currency_code, status,
     *                                           address, country_code, state_code, url, owner_name, owner_address and
     *                                           owner_country_code (a row of
     *                                           QontoRepository::getBankAccountsWithQontoLink(), or an Account after
     *                                           loadOwnerCountryCode())
     * @param  array<string,mixed> $organization Organization (QontoApi::getOrganization())
     * @return array<string,array{old:string,new:string}> Changes keyed by field ('label', 'iban', 'bic', 'currency',
     *                                           'status', 'address', 'state', 'url', 'owner_name', 'owner_address',
     *                                           'owner_country'); status values are 'open' and 'closed', state ones
     *                                           are state codes, owner_country ones are country codes
     */
    public static function getQontoChanges(array $qontoAccount, object $bankAccount, array $organization): array
    {
        $changes = array();

        $label = self::suggestLabel($qontoAccount);
        if ($label !== '' && (string) $bankAccount->label !== $label) {
            $changes['label'] = array('old' => (string) $bankAccount->label, 'new' => $label);
        }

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

        $closedInDolibarr = ((int) $bankAccount->status === \Account::STATUS_CLOSED);
        $closedInQonto = (($qontoAccount['status'] ?? '') === 'closed');
        if ($closedInDolibarr !== $closedInQonto) {
            $changes['status'] = array('old' => $closedInDolibarr ? 'closed' : 'open', 'new' => $closedInQonto ? 'closed' : 'open');
        }

        $address = self::getBankAddress($qontoAccount);
        if ($address !== '' && self::cleanBankAddress((string) $bankAccount->address) !== $address) {
            $changes['address'] = array('old' => (string) $bankAccount->address, 'new' => $address);
        }

        $stateCode = self::getBankStateCode($qontoAccount, (string) $bankAccount->country_code);
        if ($stateCode !== '' && (string) $bankAccount->state_code !== $stateCode) {
            $changes['state'] = array('old' => (string) $bankAccount->state_code, 'new' => $stateCode);
        }

        $url = self::getBankUrl($qontoAccount);
        if ($url !== '' && trim((string) $bankAccount->url) !== $url) {
            $changes['url'] = array('old' => (string) $bankAccount->url, 'new' => $url);
        }

        $owner = self::getOwner($organization);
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
     * (see getQontoChanges()). The status is changed like the bank account card does (Account::setStatut()).
     * Nothing is updated when the label is chosen and another bank account of the entity already has it, or when the
     * state or the owner country is chosen and Dolibarr does not know it.
     *
     * @param  int                 $accountId    Dolibarr bank account ID, linked to $qontoAccount
     * @param  array<string,mixed> $qontoAccount Qonto bank account (QontoApi::getBankAccounts())
     * @param  array<string,mixed> $organization Organization (QontoApi::getOrganization())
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

        if (!class_exists('QontoRepository')) dol_include_once('/qontosync/class/repository.class.php', 'QontoRepository');
        $repository = new \QontoRepository($this->db);

        if (isset($changes['label'])) {
            // The label is unique in the entity: checked here, as Account::update() prints the SQL error of a duplicate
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

        // All the values but the status are written by Account::update()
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
            if (!class_exists('QontoRepository')) dol_include_once('/qontosync/class/repository.class.php', 'QontoRepository');
            $repository = new \QontoRepository($this->db);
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
