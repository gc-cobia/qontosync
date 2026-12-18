<?php
/*
 * QontoSync dolibarr module
 * @file       class/bank/repository.class.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

namespace QontoSync;

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

/**
 * SQL queries on the Dolibarr bank accounts and on their link to a Qonto bank account.
 *
 * SECURITY WARNING - SQL INJECTIONS
 * As this module relies on standard Dolibarr $db abstraction (no prepared statements),
 * ANY dynamic variable injected in SQL strings MUST strictly follow these rules:
 * - Numerical IDs MUST be casted to integer: (int)$id
 * - Strings MUST be escaped: $this->db->escape($string)
 * - Arrays/Lists MUST be validated before implode()
 */
class AccountRepo
{
    /** @var \DoliDB */
    private $db;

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
     * Retrieve the bank accounts of the allowed entities with the ID of the Qonto bank account they are linked to.
     *
     * @return array<int,object>|false Objects (rowid, ref, label, iban, bic, status, currency_code, address,
     *                                 country_code, state_code, url, owner_name, owner_address, owner_country_code,
     *                                 qonto_account_id) keyed by bank account ID,
     *                                 ordered by label; false on SQL error (the extrafield qonto_account_id is missing
     *                                 until the module is enabled again)
     * @phpstan-impure Reads the database: two calls can give different results
     */
    public function getBankAccountsWithQontoLink()
    {
        $sql = "SELECT ba.rowid, ba.ref, ba.label, ba.iban_prefix as iban, ba.bic, ba.clos as status, ba.currency_code,";
        $sql .= " ba.domiciliation as address, bc.code as country_code, d.code_departement as state_code, ba.url,";
        $sql .= " ba.proprio as owner_name, ba.owner_address, c.code as owner_country_code, ef.qonto_account_id";
        $sql .= " FROM " . $this->db->prefix() . "bank_account as ba";
        $sql .= " LEFT JOIN " . $this->db->prefix() . "bank_account_extrafields as ef ON ef.fk_object = ba.rowid";
        $sql .= " LEFT JOIN " . $this->db->prefix() . "c_country as c ON c.rowid = ba.owner_country_id";
        $sql .= " LEFT JOIN " . $this->db->prefix() . "c_country as bc ON bc.rowid = ba.fk_pays";
        $sql .= " LEFT JOIN " . $this->db->prefix() . "c_departements as d ON d.rowid = ba.state_id";
        $sql .= " WHERE ba.entity IN (" . getEntity('bank_account') . ")";
        $sql .= " ORDER BY ba.label";

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog(__METHOD__ . ": Unable to read the bank accounts", LOG_ERR);
            return false;
        }

        $accounts = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $obj->qonto_account_id = (string) $obj->qonto_account_id;
            $obj->owner_country_code = (string) $obj->owner_country_code;
            $accounts[(int) $obj->rowid] = $obj;
        }
        $this->db->free($resql);

        return $accounts;
    }

    /**
     * Retrieve the IDs of the bank accounts of the allowed entities that are linked to a Qonto bank account.
     *
     * @return int[]|false Bank account IDs, false on SQL error
     */
    public function getLinkedBankAccountIds()
    {
        $sql = "SELECT ba.rowid";
        $sql .= " FROM " . $this->db->prefix() . "bank_account as ba";
        $sql .= " INNER JOIN " . $this->db->prefix() . "bank_account_extrafields as ef ON ef.fk_object = ba.rowid";
        $sql .= " WHERE ba.entity IN (" . getEntity('bank_account') . ")";
        $sql .= " AND ef.qonto_account_id IS NOT NULL AND ef.qonto_account_id <> ''";

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog(__METHOD__ . ": Unable to read the linked bank accounts", LOG_ERR);
            return false;
        }

        $ids = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $ids[] = (int) $obj->rowid;
        }
        $this->db->free($resql);

        return $ids;
    }

    /**
     * Retrieve the Qonto bank accounts that the bank accounts of the allowed entities are linked to.
     *
     * @return array<string,int>|false Bank account IDs keyed by the ID of their Qonto bank account, false on SQL error
     */
    public function getLinkedQontoAccountIds()
    {
        $sql = "SELECT ef.qonto_account_id, ba.rowid";
        $sql .= " FROM " . $this->db->prefix() . "bank_account as ba";
        $sql .= " INNER JOIN " . $this->db->prefix() . "bank_account_extrafields as ef ON ef.fk_object = ba.rowid";
        $sql .= " WHERE ba.entity IN (" . getEntity('bank_account') . ")";
        $sql .= " AND ef.qonto_account_id IS NOT NULL AND ef.qonto_account_id <> ''";

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog(__METHOD__ . ": Unable to read the linked Qonto bank accounts", LOG_ERR);
            return false;
        }

        $ids = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $ids[(string) $obj->qonto_account_id] = (int) $obj->rowid;
        }
        $this->db->free($resql);

        return $ids;
    }

    /**
     * Retrieve the IBAN of the bank accounts of the allowed entities that are not linked to a Qonto bank account.
     *
     * @return array<int,string>|false IBANs as stored ('' if the bank account has none) keyed by bank account ID,
     *                                 false on SQL error
     */
    public function getUnlinkedBankAccountIbans()
    {
        $sql = "SELECT ba.rowid, ba.iban_prefix as iban";
        $sql .= " FROM " . $this->db->prefix() . "bank_account as ba";
        $sql .= " LEFT JOIN " . $this->db->prefix() . "bank_account_extrafields as ef ON ef.fk_object = ba.rowid";
        $sql .= " WHERE ba.entity IN (" . getEntity('bank_account') . ")";
        $sql .= " AND (ef.qonto_account_id IS NULL OR ef.qonto_account_id = '')";

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog(__METHOD__ . ": Unable to read the unlinked bank accounts", LOG_ERR);
            return false;
        }

        $ibans = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $ibans[(int) $obj->rowid] = (string) $obj->iban;
        }
        $this->db->free($resql);

        return $ibans;
    }

    /**
     * ID of a state (department) of a country, among the ones the State field of a Dolibarr card offers: active
     * state, region and country.
     *
     * @param  string   $stateCode   Code of the state (c_departements.code_departement)
     * @param  string   $countryCode Code of the country (c_country.code)
     * @return int|null              State ID, 0 if there is none, null on SQL error
     */
    public function getStateId(string $stateCode, string $countryCode): ?int
    {
        $sql = "SELECT d.rowid";
        $sql .= " FROM " . $this->db->prefix() . "c_departements as d";
        $sql .= " INNER JOIN " . $this->db->prefix() . "c_regions as r ON r.code_region = d.fk_region";
        $sql .= " INNER JOIN " . $this->db->prefix() . "c_country as c ON c.rowid = r.fk_pays";
        $sql .= " WHERE d.active = 1 AND r.active = 1 AND c.active = 1";
        $sql .= " AND c.code = '" . $this->db->escape($countryCode) . "'";
        $sql .= " AND d.code_departement = '" . $this->db->escape($stateCode) . "'";
        $sql .= $this->db->plimit(1);

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog(__METHOD__ . ": Unable to read the states", LOG_ERR);
            return null;
        }
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);

        return $obj ? (int) $obj->rowid : 0;
    }

    /**
     * Tell whether another bank account of an entity already has a label: the label of a bank account is unique in its
     * entity (index uk_bank_account_label). The database compares the labels, with its own rules (case, accents).
     *
     * @param  string    $label     Label to look for
     * @param  int       $entity    Entity of the bank account that would get the label
     * @param  int       $accountId ID of that bank account, left out of the search
     * @return bool|null            True if another bank account has the label, false if none, null on SQL error
     */
    public function isBankAccountLabelUsed(string $label, int $entity, int $accountId): ?bool
    {
        $sql = "SELECT rowid";
        $sql .= " FROM " . $this->db->prefix() . "bank_account";
        $sql .= " WHERE label = '" . $this->db->escape($label) . "'";
        $sql .= " AND entity = " . (int) $entity;
        $sql .= " AND rowid <> " . (int) $accountId;
        $sql .= $this->db->plimit(1);

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog(__METHOD__ . ": Unable to read the labels of the bank accounts", LOG_ERR);
            return null;
        }
        $used = $this->db->num_rows($resql) > 0;
        $this->db->free($resql);

        return $used;
    }
}
