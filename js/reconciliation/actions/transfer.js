/*
 * QontoSync dolibarr module
 * @file       js/reconciliation/actions/transfer.js
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

// Internal transfer of the reconciliation page (row menu): confirmation dialog with the other bank account, the
// payment mode, the label and, when the other account has another currency, the amount on it; then creation of the
// transfer for the transaction. A debit transaction goes to the other account, a credit one comes from it.
$(document).ready(function () {
    const container = $('#qontosync_results_container');
    const searchForm = $('#qontosync_search_form');
    const dialog = $('#dialog-confirm-create-transfer');

    if (!dialog.length) return;

    const langAjaxError = searchForm.data('lang-ajax-error') || 'Error';
    const langProcessBatch = searchForm.data('lang-processing-batch') || 'Processing...';

    const apiCall = (action, data) => QontoSync.apiCall('reconciliation', action, data);
    const showNotification = QontoSync.showNotification;
    const displaySpinner = (message) => QontoSync.displaySpinner(container, message);

    const accountSelect = $('#selecttransfer_other_account');
    const typeSelect = $('#selecttransfer_payment_type');
    const labelInput = $('#transfer_label');
    const otherAmountRow = $('#transfer_other_amount_row');
    const otherAmountInput = $('#transfer_other_amount');

    // Payment mode selected when the page loads (VIR), restored each time the dialog opens
    const defaultType = typeSelect.val();

    // Currency of a bank account, from the data-currency-code of its option ('' when unknown)
    function accountCurrency(accountId) {
        return accountSelect.find('option[value="' + accountId + '"]').attr('data-currency-code') || '';
    }

    // True when the chosen account has another currency than the account of the transaction
    function currenciesDiffer(bankRowid) {
        const otherCurrency = accountSelect.find('option:selected').attr('data-currency-code') || '';
        const ownCurrency = accountCurrency(bankRowid);
        return otherCurrency !== '' && ownCurrency !== '' && otherCurrency !== ownCurrency;
    }

    // ==========================================
    // CREATION
    // ==========================================

    // New internal transfer (createTransfer)
    async function newTransfer(payload) {
        displaySpinner(langProcessBatch);

        try {
            const data = await apiCall('createTransfer', payload);

            if (data.error) {
                showNotification(data.error, 'error');
            } else {
                const translationsElem = document.getElementById('qontosync-js-translations');
                const msg = translationsElem?.dataset.successTransferCreated || 'Internal transfer created successfully';
                showNotification(msg, 'success');
            }
        } catch (error) {
            showNotification(langAjaxError + ' : ' + error.message, 'error');
        }

        QontoSync.reloadTransactions();
    }

    // ==========================================
    // EVENT HANDLERS
    // ==========================================

    $(document).on('click', '.btn-ask-create-transfer', function (e) {
        e.preventDefault();
        const qontoId = $(this).attr('data-qonto-id');
        const trxSig = $(this).attr('data-trx-sig') || '';
        const bankRowid = parseInt($(this).attr('data-bank-rowid'), 10) || 0;
        const isDebit = $(this).attr('data-side') === 'debit';

        // Retrieve data from the table row
        const tr = $(this).closest('tr');
        const trxLabel = tr.find('.trx-label').text();

        // Hydrate the modal
        $('#transfer_dialog_date').text(tr.find('.trx-date').text());
        $('#transfer_dialog_label').text(trxLabel);
        $('#transfer_dialog_amount').text(tr.find('.trx-amount').text()).css('color', tr.find('.trx-amount').css('color'));
        $('#transfer_other_account_label').text(dialog.data(isDebit ? 'lang-to' : 'lang-from') || '');

        // The account of the transaction cannot be the other account
        accountSelect.find('option').prop('disabled', false);
        accountSelect.find('option[value="' + bankRowid + '"]').prop('disabled', true);
        accountSelect.val('-1').trigger('change');
        typeSelect.val(defaultType).trigger('change');
        labelInput.val(trxLabel);
        otherAmountInput.val('');
        otherAmountRow.hide();

        accountSelect.off('change.qontoTransfer').on('change.qontoTransfer', function () {
            otherAmountRow.toggle(currenciesDiffer(bankRowid));
        });

        QontoSync.confirmDialog(dialog, async function (close) {
            const otherAccount = parseInt(accountSelect.val(), 10) || 0;
            const paymentType = parseInt(typeSelect.val(), 10) || 0;
            const label = (labelInput.val() || '').trim();
            const needsOtherAmount = currenciesDiffer(bankRowid);
            const otherAmount = (otherAmountInput.val() || '').trim();

            // The dialog stays open until the form is complete
            let error = '';
            if (otherAccount <= 0) error = 'TRANSFER_ACCOUNT_REQUIRED';
            else if (otherAccount === bankRowid) error = 'TRANSFER_SAME_ACCOUNT';
            else if (paymentType <= 0) error = 'TRANSFER_TYPE_REQUIRED';
            else if (label === '') error = 'TRANSFER_LABEL_REQUIRED';
            else if (needsOtherAmount && otherAmount === '') error = 'TRANSFER_OTHER_AMOUNT_REQUIRED';
            if (error) {
                showNotification(error, 'error');
                return;
            }

            close();
            await newTransfer({
                qonto_id: qontoId,
                sig: trxSig,
                bank_rowid: bankRowid,
                other_account: otherAccount,
                payment_type: paymentType,
                label: label,
                other_amount: needsOtherAmount ? otherAmount : ''
            });
        });
    });
});
