/*
 * QontoSync dolibarr module
 * @file       js/reconciliation/advanced/modal.js
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

// Advanced modal of the reconciliation page ("Advanced search" of the row menu): loads the details of a
// transaction and its pending documents, renders them, and links the checked documents with their amounts.
// The rows (advanced/rows.js), the imputation summary (advanced/imputation.js) and the reading of the typed amounts
// (advanced/amounts.js) are handled in their own files.
$(document).ready(function () {
    const searchForm = $('#qontosync_search_form');

    const langAjaxError = searchForm.data('lang-ajax-error') || 'Error';
    const langProcessing = searchForm.data('lang-processing') || 'Processing...';
    const langProcessAdvanced = searchForm.data('lang-processing-advanced') || 'Processing...';

    const apiCall = (action, data) => QontoSync.apiCall('reconciliation', action, data);
    const translateError = QontoSync.translateError;
    const showNotification = QontoSync.showNotification;
    const escapeHtml = QontoSync.escapeHtml;
    const displaySpinner = (message, target, compact = false) => QontoSync.displaySpinner(target, message, compact);

    // ==========================================
    // LOADING
    // ==========================================

    // Load advanced info (getAdvancedInfo)
    async function loadAdvancedInfo(buttonEl) {
        const $btn = $(buttonEl);
        const qontoId = $btn.attr('data-qonto-id') || '';
        const trxSig = $btn.attr('data-trx-sig') || '';
        const bankRowid = parseInt($btn.attr('data-bank-rowid') || searchForm.find('[name="bank_rowid"]').val(), 10) || 0;
        const title = $btn.attr('title') || 'Advanced Search';

        $('#qonto-advanced-dialog').remove();
        const $dialog = $('<div id="qonto-advanced-dialog"></div>');

        const tplWrapper = document.getElementById('tpl-advanced-wrapper');
        if (tplWrapper) {
            $dialog.append(tplWrapper.content.cloneNode(true));
            displaySpinner(langProcessing, $dialog.find('#advanced_modal_loader'));
        }

        $dialog.dialog({
            // Replaces the default classes of the key: keep ui-corner-all, which the theme needs to put the dialog over the top menu
            classes: { 'ui-dialog': 'ui-corner-all qontosync-advanced-dialog' },
            modal: true,
            width: $(window).width() * 0.75,
            height: Math.min($(window).height() * 0.85, 700),
            title: title,
            close: function () {
                $(this).dialog('destroy').remove();
            }
        });

        // Closed, or replaced by the modal of another transaction, while waiting for the answer: closing removes the
        // modal from the page, and so does opening another one. The rendering below finds its elements by global ids,
        // so a late answer would fill the modal open now with another transaction (and Validate would link that one).
        const isStale = () => !document.contains($dialog[0]);

        try {
            const data = await apiCall('getAdvancedInfo', {
                qonto_id: qontoId,
                sig: trxSig,
                bank_rowid: bankRowid
            });
            if (isStale()) return;

            if (data.error) {
                showError(translateError(data.error));
            } else {
                renderAdvancedModal(data, bankRowid);
            }

        } catch (error) {
            if (isStale()) return;
            showError(langAjaxError + ' : ' + error.message);
        }
    }

    // ==========================================
    // RENDERING
    // ==========================================

    function showError(message) {
        $('#advanced_modal_loader').hide();
        $('#advanced_error_container').html('<div class="error" style="margin-top: 15px;">' + escapeHtml(message) + '</div>').show();
    }

    function renderAdvancedModal(data, bankRowid) {
        $('#advanced_modal_loader').hide();
        $('#advanced_error_container').hide();
        $('#advanced_content_container').show();

        const trx = data.transaction;

        // Render Transaction Details Header
        const tplInfo = document.getElementById('tpl-advanced-info');
        if (tplInfo) {
            const cloneInfo = tplInfo.content.cloneNode(true);
            $(cloneInfo).find('.info-label').text(trx.transaction.label || '');
            $(cloneInfo).find('.info-date').text(trx.transaction.date_formatted || '');

            const amountEl = $(cloneInfo).find('.info-amount');
            amountEl.text((trx.transaction.amount || '0.00') + ' ' + (trx.transaction.currency || ''));
            if (trx.transaction.side === 'debit') {
                amountEl.css('color', 'var(--amountremaintopaycolor, #d9534f)');
            } else {
                amountEl.css('color', 'var(--amountpaymentcomplete, #5cb85c)');
            }

            $(cloneInfo).find('.info-type').text(trx.transaction.type_label || '');
            $(cloneInfo).find('.info-id').text(trx.transaction.id || '');

            if (trx.transaction.reference) {
                $(cloneInfo).find('.info-ref-title').show();
                $(cloneInfo).find('.info-ref-val').text(trx.transaction.reference).show();
            }

            $('#advanced_transaction_info').empty().append(cloneInfo);
        }

        // Render Dynamic Section
        const dynamicSection = $('#advanced_dynamic_section');
        dynamicSection.empty();
        // Footer of a previous rendering, moved out of the dynamic section (see the pending documents below)
        dynamicSection.closest('.ui-dialog-content').children('.qontosync-modal-footer').remove();

        if (trx.linked.rowid > 0) {
            // Transaction already linked
            const tplLinked = document.getElementById('tpl-advanced-linked');
            if (tplLinked) {
                const cloneLinked = tplLinked.content.cloneNode(true);
                $(cloneLinked).find('.linked-message-text').html(trx.linked.message || '');

                if (trx.linked.details.length > 0) {
                    $(cloneLinked).find('.linked-details-container').show();
                    const tbody = $(cloneLinked).find('.linked-details-tbody');
                    const tplLinkedRow = document.getElementById('tpl-advanced-linked-row');

                    trx.linked.details.forEach(function (detail) {
                        if (tplLinkedRow) {
                            const cloneRow = tplLinkedRow.content.cloneNode(true);
                            $(cloneRow).find('.col-type').text(detail.doc_type_label || '');
                            $(cloneRow).find('.col-payment span').text('ID: ' + detail.payment_id);
                            $(cloneRow).find('.col-ref').text(detail.ref || '');
                            if (detail.ref_supplier) {
                                $(cloneRow).find('.col-ref-supplier').text(detail.ref_supplier).show();
                            }
                            $(cloneRow).find('.col-amount').text(detail.amount_formatted || '');
                            tbody.append(cloneRow);
                        }
                    });
                }

                dynamicSection.append(cloneLinked);
            }
        } else if (trx.linked.rowid < 0) {
            // Multiple links error
            const tplMultiple = document.getElementById('tpl-advanced-multiple-links');
            if (tplMultiple) {
                const cloneMultiple = tplMultiple.content.cloneNode(true);
                dynamicSection.append(cloneMultiple);
            }
        } else {
            // Pending documents to match
            const tplPending = document.getElementById('tpl-advanced-pending');
            if (tplPending) {
                const clonePending = tplPending.content.cloneNode(true);

                // Populate hidden inputs
                $(clonePending).find('input[name="qonto_id"]').val(trx.transaction.id || '');
                $(clonePending).find('input[name="trx_sig"]').val(trx.transaction.sig || '');
                $(clonePending).find('input[name="bank_rowid"]').val(bankRowid || searchForm.find('[name="bank_rowid"]').val() || '');
                // Signed (negative for a debit): advanced/imputation.js turns it into the total to impute with the sign of the checked documents
                $(clonePending).find('#qonto_trx_amount').val(trx.transaction.amount_signed || 0);
                $(clonePending).find('.qontosync-imputation-summary').attr('data-currency', trx.transaction.currency || '');

                const tbody = $(clonePending).find('.pending-documents-tbody');
                const tplPendingRow = document.getElementById('tpl-advanced-pending-row');

                // One list per document type, in the display order set by the server
                const documents = Object.values(trx.suggested).flat();

                if (documents.length > 0) {
                    documents.forEach(function (doc) {
                        if (tplPendingRow) {
                            const cloneRow = tplPendingRow.content.cloneNode(true);
                            const chk = $(cloneRow).find('.check_link_doc');
                            chk.val(doc.key)
                                .attr('data-doctype', doc.doctype)
                                .attr('data-thirdparty', doc.thirdparty)
                                .attr('data-remain', doc.remain_for_js)
                                .attr('data-sign', doc.sign);

                            $(cloneRow).find('.doctype-text').text(doc.doctype_label || '');
                            if (doc.is_credit_note) {
                                $(cloneRow).find('.badge-credit-note').text(doc.credit_note_label || 'Avoir').show();
                            }

                            $(cloneRow).find('.col-date').text(doc.date_formatted || '');
                            $(cloneRow).find('.ref-label').text(doc.label || '');
                            if (doc.ref_supplier) {
                                $(cloneRow).find('.ref-supplier').text('(' + doc.ref_supplier + ')').show();
                            }

                            $(cloneRow).find('.col-thirdparty').text(doc.thirdparty || '');
                            $(cloneRow).find('.col-remain').html(doc.amount_formatted || '');

                            const amtInput = $(cloneRow).find('.amount_input');
                            amtInput.attr('name', 'amount_' + doc.key);

                            tbody.append(cloneRow);
                        }
                    });
                } else {
                    const tplNoDocs = document.getElementById('tpl-advanced-no-docs');
                    if (tplNoDocs) {
                        tbody.append(tplNoDocs.content.cloneNode(true));
                    }
                }

                // The footer goes to the end of the dialog content (the scrolling box): a sticky element cannot rise
                // above the top of its parent, so inside the form it stayed below the visible area on short screens
                const footer = $(clonePending).find('.qontosync-modal-footer');
                dynamicSection.append(clonePending);
                dynamicSection.closest('.ui-dialog-content').append(footer);

                // Initial state of the live imputation summary (advanced/imputation.js): nothing imputed yet
                if (typeof QontoSync.updateImputationSummary === 'function') {
                    QontoSync.updateImputationSummary(dynamicSection.find('#form_advanced_matching'));
                }
            }
        }
    }

    // ==========================================
    // VALIDATION
    // ==========================================

    // Batch link advanced matching (batchLinkAdvanced)
    async function batchLinkAdvanced(formEl) {
        const modalForm = $(formEl);
        // Already being saved: Enter in an amount field submits the form again, the hidden button would not stop it
        if (modalForm.data('saving')) return;
        modalForm.data('saving', true);

        // The modal of this form: the one to close once saved, not whichever modal is open by then
        const $dialog = modalForm.closest('.ui-dialog-content');
        // The footer (button and loader) sits outside the form, at the end of the dialog content (renderAdvancedModal)
        const footer = $dialog.find('.qontosync-modal-footer');
        // Disabled too: a disabled default button stops the implicit submission by Enter
        footer.find('.action-buttons').hide().find('input[type="submit"]').prop('disabled', true);
        const matchLoader = footer.find('#advanced_match_loader');
        displaySpinner(langProcessAdvanced, matchLoader, true);
        matchLoader.show();

        // On failure: the form can be saved again, Validate shown back, enabled if the imputation is still balanced
        const restoreFooter = () => {
            modalForm.removeData('saving');
            matchLoader.hide();
            footer.find('.action-buttons').show();
            QontoSync.updateImputationSummary(modalForm);
        };

        const qontoId = modalForm.find('input[name="qonto_id"]').val() || '';
        const trxSig = modalForm.find('input[name="trx_sig"]').val() || '';
        const bankRowid = parseInt(modalForm.find('input[name="bank_rowid"]').val(), 10) || 0;
        const linkDocs = [];
        const amounts = {};

        // Read like the totals of the footer (advanced/amounts.js), so the server gets the amounts shown
        QontoSync.checkedAmounts(modalForm).forEach(function (doc) {
            linkDocs.push(doc.key);
            amounts[doc.key] = doc.amount.toFixed(2);
        });

        try {
            const data = await apiCall('batchLinkAdvanced', {
                bank_rowid: bankRowid,
                qonto_id: qontoId,
                sig: trxSig,
                link_doc: linkDocs,
                amounts: amounts
            });

            if (data.error) {
                restoreFooter();
                showNotification(data.error, 'error');
            } else {
                // Already closed, or replaced by the modal of another transaction, while saving: leave the open one alone
                if (document.contains($dialog[0])) {
                    $dialog.dialog('close');
                }
                const translationsElem = document.getElementById('qontosync-js-translations');
                const msg = translationsElem?.dataset.successTransactionLinked || 'Transaction successfully linked';
                showNotification(msg, 'success');
                QontoSync.reloadTransactions();
            }

        } catch (error) {
            restoreFooter();
            showNotification(langAjaxError + ' : ' + error.message, 'error');
        }
    }

    // ==========================================
    // EVENT HANDLERS
    // ==========================================

    // Open Advanced Match (hamburger menu)
    $(document).on('click', '.btn-open-advanced-match', function (e) {
        e.preventDefault();
        loadAdvancedInfo(this);
    });

    // Intercept advanced matching form submission
    $(document).on('submit', '#form_advanced_matching', function (e) {
        e.preventDefault();
        batchLinkAdvanced(this);
    });
});
