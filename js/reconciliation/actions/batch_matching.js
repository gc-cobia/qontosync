/*
 * QontoSync dolibarr module 
 * @file       js/reconciliation/actions/batch_matching.js
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

// Batch matching of the transaction table: one document chosen per transaction in its dropdown, all linked
// at once by the Validate button of the table.
$(document).ready(function () {
    const container = $('#qontosync_results_container');
    const searchForm = $('#qontosync_search_form');

    const langProcessBatch = searchForm.data('lang-processing-batch') || 'Processing...';

    const apiCall = (action, data) => QontoSync.apiCall('reconciliation', action, data);
    const showNotification = QontoSync.showNotification;
    const displaySpinner = (message) => QontoSync.displaySpinner(container, message);

    // ==========================================
    // DROPDOWNS
    // ==========================================

    // PREVENT DUPLICATE SELECTION IN DROPDOWNS
    $(document).on('change', 'select[name^="target_val"]', function () {
        const allSelects = $('select[name^="target_val"]');
        const selectedValues = [];

        // Collect all selected values
        allSelects.each(function () {
            const val = $(this).val();
            if (val) {
                selectedValues.push(val);
            }
        });

        // Update the options of each dropdown
        allSelects.each(function () {
            const currentSelect = $(this);
            const currentVal = currentSelect.val();
            let hasChanged = false;

            currentSelect.find('option').each(function () {
                const optionVal = $(this).val();

                // Ignore empty options (placeholder)
                if (optionVal) {
                    // If the option is selected elsewhere, disable it
                    if (optionVal !== currentVal && selectedValues.includes(optionVal)) {
                        if (!$(this).prop('disabled')) {
                            $(this).prop('disabled', true);
                            hasChanged = true;
                        }
                    } else {
                        // Ensure it's active
                        if ($(this).prop('disabled')) {
                            $(this).prop('disabled', false);
                            hasChanged = true;
                        }
                    }
                }
            });

            // Refresh Select2 if options changed
            if (hasChanged && currentSelect.hasClass('select2-hidden-accessible')) {
                currentSelect.select2('destroy').select2({
                    width: 'resolve',
                    dropdownAutoWidth: false,
                    minimumResultsForSearch: 5
                });
            }
        });
    });

    // ==========================================
    // BATCH LINK
    // ==========================================

    // Batch link transactions (batchLink)
    async function batchLink() {
        const tableWrapper = container.find('#qonto-table-wrapper');
        const bankRowid = parseInt(tableWrapper.attr('data-bank-rowid') || searchForm.find('[name="bank_rowid"]').val(), 10) || 0;

        const itemsToLink = [];
        container.find('select.trx-select').each(function () {
            const selectEl = $(this);
            const val = selectEl.val();
            if (!val) return;

            const qontoId = selectEl.attr('data-qonto-id');
            const trxSig = selectEl.attr('data-trx-sig') || '';
            const selectedOpt = selectEl.find('option:selected');
            const type = selectedOpt.attr('data-type');
            const docId = parseInt(selectedOpt.attr('data-doc-id'), 10) || 0;

            if (qontoId && type && docId > 0) {
                itemsToLink.push({
                    qonto_id: qontoId,
                    sig: trxSig,
                    type: type,
                    doc_id: docId
                });
            }
        });

        if (itemsToLink.length === 0) {
            showNotification('NO_TRANSACTION_TO_LINK', 'warning');
            return;
        }

        displaySpinner(langProcessBatch);

        let successCount = 0;
        let errorCount = 0;
        let completedCount = 0;
        const total = itemsToLink.length;

        const spinnerText = container.find('.qonto-spinner-text');
        if (spinnerText.length > 0) {
            spinnerText.text(langProcessBatch + ' (0/' + total + ')');
        }

        const CHUNK_SIZE = 5;

        for (let i = 0; i < total; i += CHUNK_SIZE) {
            const chunk = itemsToLink.slice(i, i + CHUNK_SIZE);
            const chunkMatches = {};

            chunk.forEach(function (item) {
                chunkMatches[item.qonto_id] = {
                    type: item.type,
                    doc_id: item.doc_id,
                    sig: item.sig
                };
            });

            try {
                const res = await apiCall('batchLink', {
                    bank_rowid: bankRowid,
                    matches: chunkMatches
                });

                if (res && !res.error) {
                    successCount += parseInt(res.success_count, 10) || 0;
                    errorCount += parseInt(res.error_count, 10) || 0;
                } else {
                    errorCount += chunk.length;
                }
            } catch {
                errorCount += chunk.length;
            } finally {
                completedCount += chunk.length;
                if (spinnerText.length > 0) {
                    spinnerText.text(langProcessBatch + ' (' + completedCount + '/' + total + ')');
                }
            }
        }

        const translationsElem = document.getElementById('qontosync-js-translations');
        const batchPattern = translationsElem?.dataset.successBatchCompleted || '%s transaction(s) linked, %s failed.';
        let msg = batchPattern;
        if (msg.includes('%s')) {
            msg = msg.replace('%s', successCount).replace('%s', errorCount);
        } else {
            msg = msg + ' (' + successCount + ' OK, ' + errorCount + ' KO)';
        }
        showNotification(msg, (errorCount > 0 ? 'warning' : 'success'));
        QontoSync.reloadTransactions();
    }

    // ==========================================
    // EVENT HANDLERS
    // ==========================================

    // Validate all batch matches
    $(document).on('click', '#btn_validate_conciliation', function (e) {
        e.preventDefault();
        batchLink();
    });
});
