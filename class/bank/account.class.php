<?php
/*
 * QontoSync dolibarr module
 * @file       class/bank/account.class.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

namespace QontoSync;

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

/**
 * Reads a Qonto bank account array (Api::getBankAccounts()) and the organization it belongs to
 * (Api::getOrganization()), and gives the values of the Dolibarr bank account made from them.
 *
 * Not the Dolibarr bank account: inside the QontoSync namespace, Account is this class and \Account the one of
 * Dolibarr.
 *
 * @link https://docs.qonto.com/api-reference/business-api/organization-accounts/organizations/retrieve-the-authenticated-organization-and-list-bank-accounts
 */
final class Account
{
    /** @var string Bank address (domiciliation) of the Qonto bank accounts, which the Qonto API does not give */
    const BANK_ADDRESS = 'Qonto SA, 6 impasse Bonne Nouvelle, 75010 Paris';
    /** @var string Code of the country of BANK_ADDRESS */
    const BANK_COUNTRY_CODE = 'FR';
    /** @var string Code of the state (department) of BANK_ADDRESS, in BANK_COUNTRY_CODE */
    const BANK_STATE_CODE = '75';
    /** @var string Web site of Qonto, for the Web field of the Qonto bank accounts */
    const BANK_URL = 'https://qonto.com/';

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
    public static function isRefUsed(string $ref, array $usedRefs): bool
    {
        return in_array(dol_strtolower($ref), array_map('dol_strtolower', $usedRefs), true);
    }

    /**
     * Label of the Dolibarr bank account of a Qonto bank account: its name, prefixed with 'Qonto' unless it is an
     * external account (like the bank name, see AccountLinker::createFromQonto()) or the name already starts with 'Qonto' (whatever
     * the case), cut to the 50 characters of a Dolibarr label.
     *
     * @param  array<string,mixed> $qontoAccount Qonto bank account (Api::getBankAccounts())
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
     * @param  array<string,mixed> $qontoAccount Qonto bank account (Api::getBankAccounts())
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
     * @param  array<string,mixed> $qontoAccount Qonto bank account (Api::getBankAccounts())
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
     * @param  array<string,mixed> $qontoAccount Qonto bank account (Api::getBankAccounts())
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
     * @param  array<string,mixed> $organization Organization (Api::getOrganization())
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
     * Tell whether Qonto delivers the IBAN certificate of a Qonto bank account: an active account, not external, with
     * its IBAN created (not masked). Qonto also requires the organization to have passed its compliance checks, which
     * only the API call tells.
     *
     * @param  array<string,mixed> $qontoAccount Qonto bank account (Api::getBankAccounts())
     * @return bool                              True if the IBAN certificate can be asked for
     */
    public static function canGetIbanCertificate(array $qontoAccount): bool
    {
        $iban = self::normalizeIban((string) ($qontoAccount['iban'] ?? ''));

        return ($qontoAccount['status'] ?? '') === 'active' && empty($qontoAccount['is_external_account'])
            && $iban !== '' && !preg_match('/^[A-Z]{2}X+$/', $iban);
    }
}
