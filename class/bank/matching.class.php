<?php
/*
 * QontoSync dolibarr module
 * @file       class/bank/matching.class.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

namespace QontoSync;

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

if (!class_exists(Account::class)) dol_include_once('/qontosync/class/bank/account.class.php', Account::class);

/**
 * Matches the bank accounts of the Qonto organization with the Dolibarr bank accounts.
 *
 * It only reads: the link of a match is written by AccountLinker::link().
 */
class AccountMatching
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
     * Match the Qonto bank accounts that are not linked yet with the unlinked Dolibarr bank account having the same
     * IBAN.
     *
     * A Qonto bank account is matched only when exactly one unlinked Dolibarr bank account of the allowed entities has
     * its IBAN. A masked IBAN (organization verification pending) matches no Dolibarr bank account.
     *
     * @param  array<int,array<string,mixed>> $qontoAccounts Bank accounts of Api::getBankAccounts()
     * @return array<int,string>|false                       IDs of the Qonto bank accounts keyed by the ID of the
     *                                                       Dolibarr bank account they match, false if the bank
     *                                                       accounts cannot be read
     */
    public function matchAccounts(array $qontoAccounts): array|false
    {
        if (!class_exists(AccountRepo::class)) dol_include_once('/qontosync/class/bank/repository.class.php', AccountRepo::class);
        $repository = new AccountRepo($this->db);

        // The errors are logged by the repository
        $links = $repository->getLinkedQontoAccountIds();
        $unlinkedIbans = $repository->getUnlinkedBankAccountIbans();
        if ($links === false || $unlinkedIbans === false) {
            return false;
        }

        $linkedQontoIds = array();
        foreach (array_keys($links) as $linkedQontoId) {
            $linkedQontoIds[dol_strtolower((string) $linkedQontoId)] = true;
        }

        $unlinkedByIban = array();
        foreach ($unlinkedIbans as $rowid => $iban) {
            $iban = Account::normalizeIban($iban);
            if ($iban !== '') {
                $unlinkedByIban[$iban][] = (int) $rowid;
            }
        }

        $matches = array();
        foreach ($qontoAccounts as $qontoAccount) {
            $qontoAccountId = (string) ($qontoAccount['id'] ?? '');
            $iban = Account::normalizeIban((string) ($qontoAccount['iban'] ?? ''));
            if ($qontoAccountId === '' || $iban === '' || isset($linkedQontoIds[dol_strtolower($qontoAccountId)])) {
                continue;
            }
            if (count($unlinkedByIban[$iban] ?? array()) !== 1) {
                continue;
            }
            $matches[$unlinkedByIban[$iban][0]] = $qontoAccountId;
            unset($unlinkedByIban[$iban]);
        }

        return $matches;
    }
}
