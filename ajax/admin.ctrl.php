<?php
/*
 * QontoSync dolibarr module
 * @file       ajax/admin.ctrl.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

if (!class_exists('ExtraFields')) require_once DOL_DOCUMENT_ROOT . '/core/class/extrafields.class.php';
if (!class_exists('Account')) require_once DOL_DOCUMENT_ROOT . '/compta/bank/class/account.class.php';
if (!class_exists('QontoApi')) dol_include_once('/qontosync/class/qontoapi.class.php', 'QontoApi');
if (!class_exists('QontoRepository')) dol_include_once('/qontosync/class/qontorepository.class.php', 'QontoRepository');
if (!class_exists('QontoBankAccountLinker')) dol_include_once('/qontosync/class/bankaccount/qontobankaccountlinker.class.php', 'QontoBankAccountLinker');
if (!class_exists('QontoGed')) dol_include_once('/qontosync/class/qontoged.class.php', 'QontoGed');

/**
 * Controller for the AJAX actions of the setup pages (Configuration and Bank accounts tabs).
 *
 * The router does not check that the user is an administrator: each action does it first, by isAdmin() or
 * loadAccounts().
 *
 * The router closes the session before calling the controller, so setEventMessages() would be lost: the messages to
 * show are returned in 'messages', as plain text (the JavaScript escapes them).
 */
class AdminController
{
    /** @var DoliDB */
    private $db;
    /** @var array */
    private $data;
    /** @var QontoBankAccountLinker */
    private $linker;
    /** @var QontoApi */
    private $api;
    /** @var array<string,mixed> Qonto organization (QontoApi::getOrganization()) */
    private $organization = [];
    /** @var array<string,array<string,mixed>> Bank accounts of the Qonto organization, keyed by lower case ID */
    private $qontoAccounts = [];
    /** @var array<int,object> Dolibarr bank accounts (QontoRepository::getBankAccountsWithQontoLink()) */
    private $bankAccounts = [];
    /** @var array<int,array{type:string,text:string}> Messages to show to the user */
    private $messages = [];

    /**
     * AdminController constructor.
     *
     * @param DoliDB $db   Database handler
     * @param array  $data Request data
     */
    public function __construct(DoliDB $db, array $data = [])
    {
        global $langs;

        $this->db = $db;
        $this->data = $data;
        $this->linker = new QontoBankAccountLinker($db);

        // The router only loads the texts of the other pages
        $langs->loadLangs(['admin', 'companies', 'dict', 'errors', 'qontoadmin@qontosync']);
    }

    /**
     * Test button of the Configuration tab: try the connection to Qonto with the credentials typed, without saving
     * them. The sandbox mode is the saved one: its switch saves it at once.
     *
     * Request data: slug, api_key and sandbox_token. A secret left empty is the saved one: the page never shows it.
     *
     * @return array Array containing http_code and messages, or error code
     */
    public function testConnection(): array
    {
        global $langs;

        if (!self::isAdmin()) {
            return ['http_code' => 403, 'error' => 'PERMISSION_DENIED'];
        }

        $slug = self::text($this->data['slug'] ?? null);
        $apiKey = is_string($this->data['api_key'] ?? null) ? $this->data['api_key'] : '';
        $sandboxToken = is_string($this->data['sandbox_token'] ?? null) ? $this->data['sandbox_token'] : '';

        // QontoApi takes the saved value of what is empty: right for the secrets, not for the slug, which the page shows
        $api = ($slug !== '') ? new QontoApi($apiKey, $slug, null, $sandboxToken) : null;
        if ($api === null || !$api->isConfigured()) {
            $this->addMessage('warnings', $langs->transnoentitiesnoconv('NoParameters'));
        } elseif ($api->testConnection()) {
            $this->addMessage('mesgs', $langs->transnoentitiesnoconv('Connected'));
        } else {
            $this->addMessage('errors', $langs->transnoentitiesnoconv('ConnectionError'));
        }

        return ['http_code' => 200, 'messages' => $this->messages];
    }

    /**
     * Get the bank accounts of the Qonto organization and the Dolibarr bank account linked to each one.
     *
     * First setup: when no Dolibarr bank account is linked yet, they are linked by IBAN.
     *
     * @return array Array containing http_code and accounts, orphans, messages, or error code
     */
    public function getAccounts(): array
    {
        $error = $this->loadAccounts();
        if ($error !== null) {
            return $error;
        }

        $hasLink = false;
        foreach ($this->bankAccounts as $bankAccount) {
            if ($bankAccount->qonto_account_id !== '') {
                $hasLink = true;
                break;
            }
        }
        if (!$hasLink && !$this->linkByIban()) {
            return ['http_code' => 500, 'error' => 'QONTO_ACCOUNT_LINK_NOT_READ'];
        }

        return $this->accountsResponse();
    }

    /**
     * Synchronize button: link the bank accounts by IBAN, then list what is left to do.
     *
     * Nothing else is written: the IBAN certificates are stored one by one by saveIbanCertificate(), the creations and
     * the updates chosen by the user are made by applySync().
     *
     * @return array Array containing http_code and accounts, orphans, messages, certificates (bank accounts whose IBAN
     *               certificate can be stored), missing (Qonto bank accounts without Dolibarr bank account) and
     *               updates_html (table of the values to update, '' if none), or error code
     */
    public function syncAccounts(): array
    {
        $error = $this->loadAccounts();
        if ($error !== null) {
            return $error;
        }
        if (!$this->linkByIban()) {
            return ['http_code' => 500, 'error' => 'QONTO_ACCOUNT_LINK_NOT_READ'];
        }

        $missing = [];
        $usedRefs = array_column($this->bankAccounts, 'ref');
        foreach (QontoBankAccountLinker::getUnlinkedQontoAccounts(array_values($this->qontoAccounts), $this->bankAccounts) as $qontoAccount) {
            $name = (string) ($qontoAccount['name'] ?? '');
            $ref = QontoBankAccountLinker::suggestRef($name, $usedRefs);
            $usedRefs[] = $ref;
            $missing[] = [
                'id' => (string) $qontoAccount['id'],
                'name' => $name,
                'closed' => ($qontoAccount['status'] ?? '') === 'closed',
                'ref' => $ref,
                'label' => QontoBankAccountLinker::suggestLabel($qontoAccount)
            ];
        }

        $updates = $this->accountsToUpdate();

        return $this->accountsResponse() + [
            'certificates' => $this->certificatesToSave(array_keys($this->bankAccounts)),
            'missing' => $missing,
            'updates_html' => empty($updates) ? '' : $this->updatesTable($updates)
        ];
    }

    /**
     * Answer of the synchronization dialog: create the chosen bank accounts and update the chosen values from Qonto.
     *
     * Request data: creations (list of id, ref, label; id is the one of the Qonto bank account) and updates (list of
     * account_id, fields; the new values come from Qonto, not from the request).
     *
     * @return array Array containing http_code and accounts, orphans, messages, certificates (bank accounts created
     *               whose IBAN certificate can be stored), or error code
     */
    public function applySync(): array
    {
        global $langs, $user;

        $error = $this->loadAccounts();
        if ($error !== null) {
            return $error;
        }

        $createdIds = [];
        foreach (self::listOfArrays($this->data['creations'] ?? null) as $creation) {
            $qontoAccount = $this->qontoAccounts[dol_strtolower(self::text($creation['id'] ?? null))] ?? null;
            if ($qontoAccount === null) {
                $this->addMessage('errors', $langs->transnoentitiesnoconv('QontoAccountNotFound'));
                continue;
            }
            $newId = $this->linker->createFromQonto($qontoAccount, $this->organization, self::text($creation['ref'] ?? null), self::text($creation['label'] ?? null), $user);
            if ($newId > 0) {
                $createdIds[] = $newId;
            } else {
                $this->addMessage('errors', $langs->transnoentitiesnoconv('QontoAccountCreateFailed', (string) ($qontoAccount['name'] ?? ''), $this->errorText($this->linker->error)));
            }
        }
        if (!empty($createdIds)) {
            $this->addMessage('mesgs', $langs->transnoentitiesnoconv('QontoAccountsCreated', (string) count($createdIds)));
        }

        $nbUpdated = 0;
        foreach (self::listOfArrays($this->data['updates'] ?? null) as $update) {
            $accountId = (int) ($update['account_id'] ?? 0);
            $fields = is_array($update['fields'] ?? null) ? array_filter($update['fields'], 'is_string') : [];
            $bankAccount = $this->bankAccounts[$accountId] ?? null;
            if ($bankAccount === null || empty($fields)) {
                continue;
            }
            $qontoAccount = $this->linkedQontoAccount($bankAccount);
            if ($qontoAccount === null) {
                // Unlinked since the dialog was shown, or linked to an account that Qonto no longer returns
                $this->addMessage('errors', $langs->transnoentitiesnoconv('QontoAccountUpdateFailed', (string) $bankAccount->label, $langs->transnoentitiesnoconv('BankAccountNotLinked')));
                continue;
            }
            if ($this->linker->applyQontoChanges($accountId, $qontoAccount, $this->organization, $fields, $user) > 0) {
                $nbUpdated++;
            } elseif ($this->linker->error !== '') {
                $this->addMessage('errors', $langs->transnoentitiesnoconv('QontoAccountUpdateFailed', (string) $bankAccount->label, $this->errorText($this->linker->error)));
            }
        }
        if ($nbUpdated > 0) {
            $this->addMessage('mesgs', $langs->transnoentitiesnoconv('QontoAccountsUpdated', (string) $nbUpdated));
        }

        if (!$this->loadBankAccounts()) {
            return ['http_code' => 500, 'error' => 'QONTO_ACCOUNT_LINK_NOT_READ'];
        }

        // The bank accounts just created get their IBAN certificate too, like the linked ones at the synchronization
        return $this->accountsResponse() + ['certificates' => $this->certificatesToSave($createdIds)];
    }

    /**
     * Store the Qonto IBAN certificate of one bank account in its linked files, replacing the previous one.
     *
     * One bank account per request: each certificate is a download from Qonto.
     * Request data: account_id (Dolibarr bank account ID).
     *
     * @return array Array containing http_code and saved (bool), messages, or error code
     */
    public function saveIbanCertificate(): array
    {
        global $langs;

        $error = $this->loadAccounts();
        if ($error !== null) {
            return $error;
        }

        $accountId = (int) ($this->data['account_id'] ?? 0);
        $bankAccount = $this->bankAccounts[$accountId] ?? null;
        if ($bankAccount === null) {
            return ['http_code' => 404, 'error' => 'BANK_ACCOUNT_NOT_FOUND'];
        }
        $qontoAccount = $this->linkedQontoAccount($bankAccount);
        if ($qontoAccount === null) {
            return ['http_code' => 400, 'error' => 'BANK_ACCOUNT_NOT_LINKED'];
        }

        $qontoGed = new QontoGed($this->db);
        $saved = $qontoGed->saveIbanCertificate($accountId, $qontoAccount, $this->api) !== '';
        if (!$saved) {
            $this->addMessage('errors', $langs->transnoentitiesnoconv('QontoIbanCertificateFailed', (string) $bankAccount->label, $this->errorText($qontoGed->error)));
        }

        return ['http_code' => 200, 'saved' => $saved, 'messages' => $this->messages];
    }

    /**
     * Remove the link between a Dolibarr bank account and its Qonto bank account. No Qonto API call.
     *
     * Request data: account_id (Dolibarr bank account ID).
     *
     * @return array Array containing http_code and messages, or error code
     */
    public function unlinkAccount(): array
    {
        global $langs;

        if (!self::isAdmin()) {
            return ['http_code' => 403, 'error' => 'PERMISSION_DENIED'];
        }

        if ($this->linker->unlink((int) ($this->data['account_id'] ?? 0))) {
            $this->addMessage('mesgs', $langs->transnoentitiesnoconv('QontoAccountUnlinked'));
        } else {
            $this->addMessage('errors', $this->errorText($this->linker->error));
        }

        return ['http_code' => 200, 'messages' => $this->messages];
    }

    /**
     * Tell whether the user is an administrator, as the setup pages require.
     *
     * @return bool True if the user is an administrator
     */
    private static function isAdmin(): bool
    {
        global $user;

        return !empty($user->admin);
    }

    /**
     * Check that the user is an administrator, then load the bank accounts of the Qonto organization (external accounts
     * connected to Qonto included) and the Dolibarr bank accounts.
     *
     * @return array|null Error to return, null if everything is loaded
     */
    private function loadAccounts(): ?array
    {
        if (!self::isAdmin()) {
            return ['http_code' => 403, 'error' => 'PERMISSION_DENIED'];
        }

        $extrafields = new ExtraFields($this->db);
        $extrafields->fetch_name_optionals_label('bank_account');
        if (empty($extrafields->attributes['bank_account']['label'][QontoBankAccountLinker::EXTRAFIELD])) {
            return ['http_code' => 400, 'error' => 'QONTO_ACCOUNT_EXTRAFIELD_MISSING'];
        }
        $this->api = new QontoApi();
        if (!$this->api->isConfigured()) {
            return ['http_code' => 400, 'error' => 'NO_PARAMETERS'];
        }

        $organization = $this->api->getOrganization();
        if ($organization === false) {
            return ['http_code' => 500, 'error' => 'QONTO_BANK_ACCOUNTS_NOT_RETRIEVED'];
        }
        $this->organization = $organization;
        $this->qontoAccounts = [];
        foreach ($organization['bank_accounts'] as $qontoAccount) {
            $id = (string) ($qontoAccount['id'] ?? '');
            if ($id !== '') {
                $this->qontoAccounts[dol_strtolower($id)] = $qontoAccount;
            }
        }

        return $this->loadBankAccounts() ? null : ['http_code' => 500, 'error' => 'QONTO_ACCOUNT_LINK_NOT_READ'];
    }

    /**
     * Load the Dolibarr bank accounts, with the Qonto bank account each one is linked to.
     *
     * @return bool True if loaded, false on error
     */
    private function loadBankAccounts(): bool
    {
        $repository = new QontoRepository($this->db);
        $bankAccounts = $repository->getBankAccountsWithQontoLink();
        $this->bankAccounts = ($bankAccounts === false) ? [] : $bankAccounts;

        return $bankAccounts !== false;
    }

    /**
     * Link by IBAN the bank accounts that are not linked yet.
     *
     * @return bool False if the links could not be read again, true otherwise
     */
    private function linkByIban(): bool
    {
        global $langs;

        $nbLinked = $this->linker->autoLink(array_values($this->qontoAccounts), $this->bankAccounts);
        if ($nbLinked <= 0) {
            return true;
        }
        $this->addMessage('mesgs', $langs->transnoentitiesnoconv('QontoAccountsAutoLinked', (string) $nbLinked));

        return $this->loadBankAccounts();
    }

    /**
     * Qonto bank account a Dolibarr bank account is linked to.
     *
     * @param  object $bankAccount       Dolibarr bank account, one of $this->bankAccounts
     * @return array<string,mixed>|null  Qonto bank account, null if there is no link or if Qonto no longer returns it
     */
    private function linkedQontoAccount(object $bankAccount): ?array
    {
        if ($bankAccount->qonto_account_id === '') {
            return null;
        }

        return $this->qontoAccounts[dol_strtolower($bankAccount->qonto_account_id)] ?? null;
    }

    /**
     * Linked bank accounts whose values differ from their Qonto bank account, for updatesTable().
     *
     * @return array<int,array{accountid:int,label:string,changes:array<string,array{old:string,new:string}>}> Rows numbered from 1
     */
    private function accountsToUpdate(): array
    {
        $rows = [];
        $n = 0;
        foreach ($this->bankAccounts as $rowid => $bankAccount) {
            $qontoAccount = $this->linkedQontoAccount($bankAccount);
            if ($qontoAccount === null) {
                continue;
            }
            $changes = QontoBankAccountLinker::getQontoChanges($qontoAccount, $bankAccount, $this->organization);
            if (!empty($changes)) {
                $rows[++$n] = ['accountid' => (int) $rowid, 'label' => (string) $bankAccount->label, 'changes' => $changes];
            }
        }

        return $rows;
    }

    /**
     * HTML table of the values to update, for the synchronization dialog.
     *
     * @param  array<int,array{accountid:int,label:string,changes:array<string,array{old:string,new:string}>}> $rows accountsToUpdate()
     * @return string HTML of tpl/bankaccount_changes.tpl.php
     */
    private function updatesTable(array $rows): string
    {
        global $langs;

        ob_start();
        include dol_buildpath('/qontosync/tpl/bankaccount_changes.tpl.php');

        return (string) ob_get_clean();
    }

    /**
     * Bank accounts whose IBAN certificate Qonto delivers, among the given ones.
     *
     * @param  int[] $accountIds Dolibarr bank account IDs
     * @return int[]             IDs to give to saveIbanCertificate(), one by one
     */
    private function certificatesToSave(array $accountIds): array
    {
        $ids = [];
        foreach ($accountIds as $accountId) {
            $bankAccount = $this->bankAccounts[$accountId] ?? null;
            $qontoAccount = ($bankAccount !== null) ? $this->linkedQontoAccount($bankAccount) : null;
            if ($qontoAccount !== null && QontoBankAccountLinker::canGetIbanCertificate($qontoAccount)) {
                $ids[] = (int) $accountId;
            }
        }

        return $ids;
    }

    /**
     * Response listing the bank accounts, with the messages to show.
     *
     * @return array Array containing http_code, messages, accounts (bank accounts of the Qonto organization) and orphans
     *               (Dolibarr bank accounts linked to a Qonto bank account that the organization no longer returns)
     */
    private function accountsResponse(): array
    {
        $linked = [];
        $orphans = [];
        foreach ($this->bankAccounts as $rowid => $bankAccount) {
            if ($bankAccount->qonto_account_id === '') {
                continue;
            }
            if ($this->linkedQontoAccount($bankAccount) !== null) {
                $linked[dol_strtolower($bankAccount->qonto_account_id)] = (int) $rowid;
            } else {
                $orphans[] = [
                    'account_id' => (int) $rowid,
                    'bank_account_html' => $this->bankAccountLink((int) $rowid),
                    'qonto_account_id' => $bankAccount->qonto_account_id
                ];
            }
        }

        $accounts = [];
        foreach ($this->qontoAccounts as $key => $qontoAccount) {
            $accounts[] = [
                'name' => (string) ($qontoAccount['name'] ?? ''),
                'iban' => (string) ($qontoAccount['iban'] ?? ''),
                'currency' => (string) ($qontoAccount['currency'] ?? ''),
                'external' => !empty($qontoAccount['is_external_account']),
                'closed' => ($qontoAccount['status'] ?? '') === 'closed',
                'bank_account_html' => isset($linked[$key]) ? $this->bankAccountLink($linked[$key]) : ''
            ];
        }

        return ['http_code' => 200, 'messages' => $this->messages, 'accounts' => $accounts, 'orphans' => $orphans];
    }

    /**
     * HTML link to the card of a Dolibarr bank account.
     *
     * @param  int    $accountId Bank account ID
     * @return string            HTML link, '' if not found
     */
    private function bankAccountLink(int $accountId): string
    {
        $account = new Account($this->db);

        return ($account->fetch($accountId) > 0) ? $account->getNomUrl(1) : '';
    }

    /**
     * Add a message to show to the user.
     *
     * @param  string $type 'mesgs', 'warnings' or 'errors'
     * @param  string $text Plain text, translated
     * @return void
     */
    private function addMessage(string $type, string $text): void
    {
        $this->messages[] = ['type' => $type, 'text' => $text];
    }

    /**
     * Error of QontoBankAccountLinker or QontoGed, as plain text.
     *
     * @param  string $error Translation key, or text already translated (and HTML-encoded by Translate::trans())
     * @return string        Plain text, translated
     */
    private function errorText(string $error): string
    {
        global $langs;

        return dol_html_entity_decode($langs->transnoentitiesnoconv($error), ENT_QUOTES);
    }

    /**
     * Text of the request, cleaned like GETPOST('...', 'alphanohtml').
     *
     * @param  mixed  $value Value of the request
     * @return string        Cleaned text, '' if the value is not a text
     */
    private static function text($value): string
    {
        return is_string($value) ? trim((string) sanitizeVal($value, 'alphanohtml')) : '';
    }

    /**
     * List of arrays of the request, without the elements that are not arrays.
     *
     * @param  mixed $value Value of the request
     * @return array<int,array<mixed>>
     */
    private static function listOfArrays($value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
