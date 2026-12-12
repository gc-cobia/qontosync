<?php
/*
 * QontoSync dolibarr module
 * @file       ajax/bankaccount.ctrl.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

if (!class_exists('Account')) require_once DOL_DOCUMENT_ROOT . '/compta/bank/class/account.class.php';
if (!trait_exists('QontoAccountTrait')) dol_include_once('/qontosync/class/bankaccount/qontoaccount.trait.php');
if (!class_exists('QontoApi')) dol_include_once('/qontosync/class/qontoapi.class.php', 'QontoApi');
if (!class_exists('QontoBankAccountLinker')) dol_include_once('/qontosync/class/bankaccount/qontobankaccountlinker.class.php', 'QontoBankAccountLinker');
if (!class_exists('QontoGed')) dol_include_once('/qontosync/class/qontoged.class.php', 'QontoGed');

/**
 * Controller for the button "Update from Qonto" of the bank account card: update one bank account from its Qonto bank
 * account (label, IBAN, BIC, currency, status, bank address, state and web site, owner and IBAN certificate), like the Synchronize button of the setup does for all the
 * linked ones. Reserved to the users allowed to set up bank accounts (banque > configurer).
 *
 * The router closes the session before calling the controller, so setEventMessages() would be lost: the messages to
 * show are returned in 'messages', as plain text (the JavaScript escapes them).
 */
class BankaccountController
{
    use QontoAccountTrait;

    /** @var DoliDB */
    private $db;
    /** @var array */
    private $data;
    /** @var QontoApi */
    private $api;
    /** @var array<string,mixed> Qonto bank account linked to $this->account */
    private $qontoAccount = [];
    /** @var array<string,mixed> Qonto organization (QontoApi::getOrganization()) */
    private $organization = [];
    /** @var array<int,array{type:string,text:string}> Messages to show to the user */
    private $messages = [];

    /**
     * BankaccountController constructor.
     *
     * @param DoliDB $db   Database handler
     * @param array  $data Request data
     */
    public function __construct(DoliDB $db, array $data = [])
    {
        global $langs;

        $this->db = $db;
        $this->data = $data;

        // Texts of tpl/bankaccount_changes.tpl.php that the router does not load
        $langs->loadLangs(['admin', 'companies', 'dict']);
    }

    /**
     * Click on the button: store the Qonto IBAN certificate in the linked files of the bank account, replacing the
     * previous one (skipped when Qonto delivers none for the account), then list the values that differ.
     *
     * Request data: account_id (Dolibarr bank account ID).
     *
     * @return array Array containing http_code, messages and updates_html (table of the values to update, '' if none),
     *               or error code
     */
    public function getUpdates(): array
    {
        global $langs;

        $error = $this->loadAccount();
        if ($error !== null) {
            return $error;
        }

        if (QontoBankAccountLinker::canGetIbanCertificate($this->qontoAccount)) {
            $qontoGed = new QontoGed($this->db);
            $file = $qontoGed->saveIbanCertificate((int) $this->account->id, $this->qontoAccount, $this->api);
            if ($file !== '') {
                $this->addMessage('mesgs', $langs->transnoentitiesnoconv('QontoIbanCertificateSaved', $file));
            } else {
                $this->addMessage('errors', $langs->transnoentitiesnoconv($qontoGed->error));
            }
        }

        $updatesHtml = '';
        QontoBankAccountLinker::loadOwnerCountryCode($this->account);
        $changes = QontoBankAccountLinker::getQontoChanges($this->qontoAccount, $this->account, $this->organization);
        if (empty($changes)) {
            $this->addMessage('mesgs', $langs->transnoentitiesnoconv('QontoAccountUpToDate'));
        } else {
            // Only one row, numbered 1: its checkboxes are qupd_1_<field> (see js/bankaccount.js)
            $rows = [1 => ['accountid' => (int) $this->account->id, 'label' => (string) $this->account->label, 'changes' => $changes]];
            ob_start();
            include dol_buildpath('/qontosync/tpl/bankaccount_changes.tpl.php');
            $updatesHtml = (string) ob_get_clean();
        }

        return ['http_code' => 200, 'messages' => $this->messages, 'updates_html' => $updatesHtml];
    }

    /**
     * Answer of the dialog: update the chosen values from Qonto.
     *
     * Request data: account_id (Dolibarr bank account ID) and fields (list of 'label', 'iban', 'bic', 'currency',
     * 'status', 'address', 'state', 'url', 'owner_name', 'owner_address', 'owner_country'; the new values come from
     * Qonto, not from the request).
     *
     * @return array Array containing http_code, messages and updated (bool), or error code
     */
    public function applyUpdates(): array
    {
        global $langs, $user;

        $error = $this->loadAccount();
        if ($error !== null) {
            return $error;
        }

        $fields = is_array($this->data['fields'] ?? null) ? array_filter($this->data['fields'], 'is_string') : [];
        $linker = new QontoBankAccountLinker($this->db);
        $result = $linker->applyQontoChanges((int) $this->account->id, $this->qontoAccount, $this->organization, $fields, $user);
        if ($result > 0) {
            $this->addMessage('mesgs', $langs->transnoentitiesnoconv('QontoAccountUpdated'));
        } elseif ($result < 0) {
            // Translation key, or text already translated (and HTML-encoded by Translate::trans())
            $this->addMessage('errors', dol_html_entity_decode($langs->transnoentitiesnoconv($linker->error), ENT_QUOTES));
        }

        return ['http_code' => 200, 'messages' => $this->messages, 'updated' => $result > 0];
    }

    /**
     * Check that the user may set up bank accounts, then load the bank account and its Qonto bank account.
     *
     * @return array|null Error to return, null if everything is loaded
     */
    private function loadAccount(): ?array
    {
        global $user;

        if (!$user->hasRight('banque', 'configurer')) {
            return ['http_code' => 403, 'error' => 'PERMISSION_DENIED'];
        }
        if (!$this->initAccount((int) ($this->data['account_id'] ?? 0)) || !$this->isAccountAllowed()) {
            return ['http_code' => 404, 'error' => 'BANK_ACCOUNT_NOT_FOUND'];
        }
        $qontoAccountId = (string) ($this->account->array_options['options_' . QontoBankAccountLinker::EXTRAFIELD] ?? '');
        if ($qontoAccountId === '') {
            return ['http_code' => 400, 'error' => 'BANK_ACCOUNT_NOT_LINKED'];
        }

        $this->api = new QontoApi();
        $organization = $this->api->isConfigured() ? $this->api->getOrganization() : false;
        if ($organization === false) {
            return ['http_code' => 500, 'error' => 'QONTO_BANK_ACCOUNTS_NOT_RETRIEVED'];
        }
        $this->organization = $organization;
        foreach ($organization['bank_accounts'] as $qontoAccount) {
            if (strcasecmp((string) ($qontoAccount['id'] ?? ''), $qontoAccountId) === 0) {
                $this->qontoAccount = $qontoAccount;
                return null;
            }
        }

        return ['http_code' => 404, 'error' => 'QONTO_ACCOUNT_NOT_FOUND'];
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
}
