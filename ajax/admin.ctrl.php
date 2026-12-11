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

if (!class_exists('QontoApi')) dol_include_once('/qontosync/class/qontoapi.class.php', 'QontoApi');

/**
 * Controller for the AJAX actions of the setup pages (Configuration tab).
 *
 * The router does not check that the user is an administrator: each action does it first, by isAdmin().
 *
 * The router closes the session before calling the controller, so setEventMessages() would be lost: the messages to
 * show are returned in 'messages', as plain text (the JavaScript escapes them).
 */
class AdminController
{
    /** @var array */
    private $data;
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

        $this->data = $data;

        // The router only loads the texts of the other pages
        $langs->loadLangs(['admin', 'qontoadmin@qontosync']);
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
     * Text of the request, cleaned like GETPOST('...', 'alphanohtml').
     *
     * @param  mixed  $value Value of the request
     * @return string        Cleaned text, '' if the value is not a text
     */
    private static function text($value): string
    {
        return is_string($value) ? trim((string) sanitizeVal($value, 'alphanohtml')) : '';
    }
}
