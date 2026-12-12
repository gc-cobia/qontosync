<?php
/*
 * QontoSync dolibarr module
 * @file       tpl/bankaccount_changes.tpl.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

/**
 * Table, shown in a modal, of the values of Dolibarr bank accounts that differ from Qonto, with one checkbox per value
 * (checked). Its inputs are read by their ID: qupdacc_<n> (hidden, ID of the bank account) and qupd_<n>_<field>
 * (checkbox, value 1). The caller loads the translations (admin, banks, bills, companies, dict, qontosync@qontosync).
 *
 * @var Translate $langs
 * @var array<int,array{accountid:int,label:string,changes:array<string,array{old:string,new:string}>}> $rows
 *      Bank accounts to update, keyed by row number n (1, 2...), with their changes (QontoBankAccountLinker::getQontoChanges())
 */
$field_labels = array(
    'label' => 'Label', 'iban' => 'IBANNumber', 'bic' => 'BICNumber', 'currency' => 'Currency', 'status' => 'Status',
    'address' => 'BankAccountDomiciliation', 'state' => 'State', 'url' => 'Web', 'owner_name' => 'BankAccountOwner', 'owner_address' => 'BankAccountOwnerAddress', 'owner_country' => 'BankAccountOwnerCountry'
);
$status_labels = array('open' => 'StatusAccountOpened', 'closed' => 'StatusAccountClosed');
// HTML of a value: translated status, name of the country (its code when dict.lang does not have it), else the escaped
// text with its line breaks (addresses)
$value_html = static function (string $field, string $value) use ($langs, $status_labels): string {
    if ($field === 'status') {
        return $langs->trans($status_labels[$value]);
    }
    if ($field === 'owner_country' && $value !== '' && $langs->trans('Country' . $value) !== 'Country' . $value) {
        return $langs->trans('Country' . $value);
    }
    return nl2br(dol_escape_htmltag($value, 0, 1));
};

?>
<table class="noborder centpercent">
    <tr class="liste_titre">
        <td></td>
        <td><?php print $langs->trans('BankAccount'); ?></td>
        <td><?php print $langs->trans('Field'); ?></td>
        <td><?php print $langs->trans('QontoValueInDolibarr'); ?></td>
        <td><?php print $langs->trans('QontoValueInQonto'); ?></td>
    </tr>
<?php foreach ($rows as $n => $row) { ?>
    <?php foreach ($row['changes'] as $field => $change) {
        $old = $value_html($field, $change['old']);
        $new = $value_html($field, $change['new']);
    ?>
    <tr class="oddeven">
        <td>
            <?php if ($field === array_key_first($row['changes'])) { ?>
            <input type="hidden" id="qupdacc_<?php print (int) $n; ?>" value="<?php print (int) $row['accountid']; ?>">
            <?php } ?>
            <input type="checkbox" id="qupd_<?php print (int) $n; ?>_<?php print dol_escape_htmltag($field); ?>" value="1" checked>
        </td>
        <td><?php print dol_escape_htmltag($row['label']); ?></td>
        <td><?php print $langs->trans($field_labels[$field]); ?></td>
        <td><?php print $old !== '' ? $old : '<span class="opacitymedium">-</span>'; ?></td>
        <td><?php print $new; ?></td>
    </tr>
    <?php } ?>
<?php } ?>
</table>
