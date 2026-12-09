/*
 * QontoSync dolibarr module
 * @file       js/reconciliation/actions/various_payment.js
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

// Various payment (OD) of the reconciliation page (row menu): confirmation dialog with the accountancy code and
// an optional attached file, then creation of the various payment for the transaction.
$(document).ready(function () {
    const container = $('#qontosync_results_container');
    const searchForm = $('#qontosync_search_form');

    const langAjaxError = searchForm.data('lang-ajax-error') || 'Error';
    const langProcessBatch = searchForm.data('lang-processing-batch') || 'Processing...';

    const apiCall = (action, data) => QontoSync.apiCall('reconciliation', action, data);
    const showNotification = QontoSync.showNotification;
    const displaySpinner = (message) => QontoSync.displaySpinner(container, message);

    // ==========================================
    // CREATION
    // ==========================================

    /**
     * Convert an HTML5 File object to raw Base64 string
     * @param {File} file
     * @returns {Promise<string>}
     */
    function fileToBase64(file) {
        return new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => {
                const base64Data = (reader.result && typeof reader.result === 'string')
                    ? (reader.result.split(',')[1] || '')
                    : '';
                resolve(base64Data);
            };
            reader.onerror = error => reject(error);
            reader.readAsDataURL(file);
        });
    }

    // New various payment (createVariousPayment)
    async function newVariousPayment(qontoId, bankRowid, accountancyCode, attachedFile = null, trxSig = '') {
        displaySpinner(langProcessBatch);

        try {
            const data = await apiCall('createVariousPayment', {
                qonto_id: qontoId,
                sig: trxSig,
                bank_rowid: parseInt(bankRowid, 10) || 0,
                accountancy_code: accountancyCode || '',
                attached_file: attachedFile
            });

            if (data.error) {
                showNotification(data.error, 'error');
                QontoSync.reloadTransactions();
            } else {
                const translationsElem = document.getElementById('qontosync-js-translations');
                const msg = translationsElem?.dataset.successVariousPaymentCreated || 'Various payment created successfully';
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

    // Confirmation modal for various payment
    $(document).on('click', '.btn-ask-create-od', function (e) {
        e.preventDefault();
        const qontoId = $(this).attr('data-qonto-id');
        const trxSig = $(this).attr('data-trx-sig') || '';
        const bankRowid = $(this).attr('data-bank-rowid');

        // Retrieve data from the table row
        const tr = $(this).closest('tr');
        const trxDate = tr.find('.trx-date').text();
        const trxLabel = tr.find('.trx-label').text();
        const trxAmount = tr.find('.trx-amount').text();
        const trxAmountColor = tr.find('.trx-amount').css('color');

        // Hydrate the modal
        $('#od_dialog_date').text(trxDate);
        $('#od_dialog_label').text(trxLabel);
        $('#od_dialog_amount').text(trxAmount).css('color', trxAmountColor);

        // Reset the accountancy selector to empty
        if ($('#od_accountancy_code').length > 0) {
            $('#od_accountancy_code').val(null).trigger('change');
        }

        // Reset the attached file input
        $('#od_attached_file').val('');

        QontoSync.confirmDialog($('#dialog-confirm-create-od'), async function (close) {
            const accountancyCode = $('#od_accountancy_code').val() || '';
            const fileInput = document.getElementById('od_attached_file');

            let attachedFile = null;
            if (fileInput?.files?.length > 0) {
                const file = fileInput.files[0];
                try {
                    const base64Content = await fileToBase64(file);
                    attachedFile = {
                        filename: file.name,
                        content: base64Content
                    };
                } catch {
                    // The browser could not read the chosen file (moved, deleted, no longer reachable...): the dialog
                    // stays open so that it can be chosen again
                    showNotification('ATTACHMENT_UNREADABLE', 'error');
                    return;
                }
            }

            close();
            await newVariousPayment(qontoId, bankRowid, accountancyCode, attachedFile, trxSig);
        });
    });
});
