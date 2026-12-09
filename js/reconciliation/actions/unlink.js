/*
 * QontoSync dolibarr module
 * @file       js/reconciliation/actions/unlink.js
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

// Unlinking of a linked transaction of the reconciliation page (row menu): confirmation dialog, then removal of
// the link between the Qonto transaction and its bank line.
$(document).ready(function () {
    const container = $('#qontosync_results_container');
    const searchForm = $('#qontosync_search_form');

    const langAjaxError = searchForm.data('lang-ajax-error') || 'Error';
    const langProcessBatch = searchForm.data('lang-processing-batch') || 'Processing...';

    const apiCall = (action, data) => QontoSync.apiCall('reconciliation', action, data);
    const showNotification = QontoSync.showNotification;
    const displaySpinner = (message) => QontoSync.displaySpinner(container, message);

    // ==========================================
    // UNLINKING
    // ==========================================

    // Unlink transaction (unlinkTransaction)
    async function unlinkTransaction(bankRowid, bankLineId) {
        displaySpinner(langProcessBatch);

        try {
            const data = await apiCall('unlinkTransaction', {
                bank_rowid: parseInt(bankRowid, 10) || 0,
                bank_line_id: parseInt(bankLineId, 10) || 0
            });

            if (data.error) {
                showNotification(data.error, 'error');
                QontoSync.reloadTransactions();
            } else {
                const translationsElem = document.getElementById('qontosync-js-translations');
                const msg = translationsElem?.dataset.successTransactionUnlinked || 'Transaction successfully unlinked';
                showNotification(msg, 'success');
                QontoSync.reloadTransactions();
            }

        } catch (error) {
            showNotification(langAjaxError + ' : ' + error.message, 'error');
            QontoSync.reloadTransactions();
        }
    }

    // ==========================================
    // EVENT HANDLERS
    // ==========================================

    // Confirmation modal for unlinking
    $(document).on('click', '.btn-ask-unlink', function (e) {
        e.preventDefault();
        const bankLineIdToUnlink = $(this).attr('data-bank-line-id');
        const bankRowidToUnlink = $(this).attr('data-bank-rowid') || searchForm.find('[name="bank_rowid"]').val();

        QontoSync.confirmDialog($('#dialog-confirm-unlink'), function (close) {
            close();
            unlinkTransaction(bankRowidToUnlink, bankLineIdToUnlink);
        });
    });
});
