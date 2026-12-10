<?php
/*
 * QontoSync dolibarr module 
 * @file       class/bankaccount/qontoaccount.trait.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

/**
 * Shares a bank account (Dolibarr Account object) and its entity-scope check
 * with the classes that use it.
 *
 * The host class must provide a DoliDB handler in $this->db.
 *
 * @property DoliDB $db Database handler (declared by the host class)
 */
trait QontoAccountTrait
{
    /** @var Account|null */
    protected $account;

    /**
     * Initialize $this->account from a Dolibarr Account instance or bank account ID.
     *
     * Resets $this->account to null before loading. When an ID is provided, loads the
     * record via Account::fetch(). When an existing Account instance is provided,
     * validates only that id > 0; call isAccountAllowed() afterward to enforce
     * entity scope.
     * Logs the reason on failure, so callers do not need to.
     *
     * @param  Account|int|null $accountOrId Dolibarr Account object or llx_bank_account rowid
     * @return bool True if a valid Account was loaded into $this->account, false otherwise
     */
    protected function initAccount($accountOrId): bool
    {
        $this->account = null;

        if ($accountOrId instanceof Account) {
            if ((int) $accountOrId->id > 0) {
                $this->account = $accountOrId;
                return true;
            }
            dol_syslog(__METHOD__ . ": Invalid Account object (id <= 0)", LOG_WARNING);
            return false;
        }

        if (is_int($accountOrId) && $accountOrId > 0) {
            if (!class_exists('Account')) require_once DOL_DOCUMENT_ROOT . '/compta/bank/class/account.class.php';
            $acc = new Account($this->db);
            if ($acc->fetch($accountOrId) > 0) {
                $this->account = $acc;
                return true;
            }
        }

        dol_syslog(__METHOD__ . ": Bank account " . (is_int($accountOrId) ? $accountOrId : '(not an integer ID)') . " not found", LOG_WARNING);
        return false;
    }

    /**
     * Check whether the loaded bank account belongs to an allowed entity.
     *
     * Clears $this->account to null if no valid account is loaded or if access is denied.
     * Logs the reason on failure, so callers do not need to.
     *
     * @return bool True if $this->account is valid and within getEntity('bank_account'), false otherwise
     */
    protected function isAccountAllowed(): bool
    {
        if (empty($this->account) || (int) $this->account->id <= 0) {
            dol_syslog(__METHOD__ . ": No valid bank account loaded", LOG_ERR);
            $this->account = null;
            return false;
        }

        if (!in_array((string) (int) $this->account->entity, explode(',', getEntity('bank_account')), true)) {
            dol_syslog(__METHOD__ . ": Bank account " . $this->account->id . " (entity " . $this->account->entity . ") NOT allowed for current entity scope", LOG_ERR);
            $this->account = null;
            return false;
        }

        return true;
    }
}