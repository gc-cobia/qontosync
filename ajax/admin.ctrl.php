<?php
/*
 * QontoSync dolibarr module
 * @file       ajax/admin.ctrl.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

namespace QontoSync;

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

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
    /** @var \DoliDB */
    private $db;
    /** @var array */
    private $data;
    /** @var Api */
    private $api;
    /** @var array<int,array{type:string,text:string}> Messages to show to the user */
    private $messages = [];

    /**
     * AdminController constructor.
     *
     * @param \DoliDB $db   Database handler
     * @param array   $data Request data
     */
    public function __construct(\DoliDB $db, array $data = [])
    {
        global $user;

        $this->db   = $db;
        $this->data = $data;

        if (!empty($user->admin)) {
            return ['http_code' => 403, 'error' => 'PERMISSION_DENIED'];
        }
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
        $slug           = $this->data['slug'] ?? null;
        $apiKey         = $this->data['api_key'] ?? null;
        $sandboxToken   = $this->data['sandbox_token'] ?? null;

        if (!class_exists(Api::class)) dol_include_once('/qontosync/class/api.class.php', Api::class);
        $api = new Api($apiKey, $slug, null, $sandboxToken);

        if ($api->isConfigured() === false) {
            return ['http_code' => 400, 'error' => 'API_NOT_CONFIGURED'];
        }

        if (!$api->testConnection()) {
            return ['http_code' => 400, 'error' => 'API_CONNECTION_ERROR'];
        }

        return ['http_code' => 200];
    }

    /**
     * Get the list of bank accounts of the Qonto organization.
     *
     * @return array Array containing http_code and accounts, or error code
     */
    public function getBankAccounts(): array
    {
        if (!class_exists(Api::class)) dol_include_once('/qontosync/class/api.class.php', Api::class);
        $api = new Api();

        if ($api->isConfigured() === false) {
            return ['http_code' => 400, 'error' => 'API_NOT_CONFIGURED'];
        }

        $accounts = $api->getBankAccounts();
        if ($accounts === false) {
            return ['http_code' => 400, 'error' => 'API_ERROR'];
        }

        return ['http_code' => 200, 'accounts' => $accounts];
    }

}
