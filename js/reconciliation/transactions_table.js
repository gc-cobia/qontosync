/*
 * QontoSync dolibarr module
 * @file       js/reconciliation/transactions_table.js
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

// Table of the Qonto transactions of the reconciliation page: search, rendering, hiding of the linked
// transactions. Publishes QontoSync.reloadTransactions(), which the actions of the page call once done.
$(document).ready(function () {
    const container = $('#qontosync_results_container');
    const searchForm = $('#qontosync_search_form');

    const langAjaxError = searchForm.data('lang-ajax-error') || 'Error';
    const langSearching = searchForm.data('lang-searching') || 'Searching...';

    const apiCall = (action, data) => QontoSync.apiCall('reconciliation', action, data);
    const showNotification = QontoSync.showNotification;

    // ==========================================
    // LOADING
    // ==========================================

    // Search and signed rows of the displayed table, to refresh it without calling Qonto
    let displayedPage = null;

    // Pop-up over the table when it could not be reloaded after an action, until a search succeeds. Null otherwise
    let outdatedPopup = null;

    // Load transactions (getTransactions).
    // refresh: reload the displayed page from its signed rows, instead of searching with the form values
    async function loadTransactions(refresh = false) {
        const payloadData = (refresh && displayedPage) || {
            month: parseInt(searchForm.find('[name="month"]').val(), 10) || 0,
            year: parseInt(searchForm.find('[name="year"]').val(), 10) || 0,
            bank_rowid: parseInt(searchForm.find('[name="bank_rowid"]').val(), 10) || 0
        };

        if (payloadData.bank_rowid <= 0) {
            showNotification('NO_BANK_SELECTED', 'warning');
            return;
        }

        const wasOutdated = outdatedPopup !== null;
        outdatedPopup?.hide();

        // Loader over the previous results, which are kept if the call fails or finds nothing
        const overlay = QontoSync.displayOverlay(container, searchForm, langSearching);
        let loaded = false;

        try {
            const data = await apiCall('getTransactions', payloadData);

            if (data.error === 'NO_TRANSACTIONS_FOUND') {
                showNotification(data.error, 'warning');
            } else if (data.error) {
                showNotification(data.error, 'error');
            } else {
                displayedPage = {
                    month: payloadData.month,
                    year: payloadData.year,
                    bank_rowid: payloadData.bank_rowid,
                    rows: data.transactions.map(t => ({ id: t.transaction.id, sig: t.transaction.sig }))
                };
                renderTransactions(data);
                loaded = true;
            }

        } catch (error) {
            QontoSync.notifyText(langAjaxError + ' : ' + error.message, 'error');
        }

        overlay.hide();

        outdatedPopup = (!loaded && (refresh || wasOutdated)) ? showOutdatedPopup() : null;
    }

    // Pop-up asking to search again. The table may no longer match Dolibarr: neither its rows nor the Validate button,
    // which links them, can be used meanwhile
    function showOutdatedPopup() {
        const popup = QontoSync.displayOverlay(container, '#btn_validate_conciliation', '');
        popup.setContent(document.getElementById('tpl-not-refreshed').content.cloneNode(true));

        return popup;
    }

    // Reload the displayed page from its signed rows, without calling Qonto (after linking, unlinking...)
    QontoSync.reloadTransactions = function () {
        return loadTransactions(true);
    };

    // ==========================================
    // CLIENT-SIDE RENDERING ENGINE
    // ==========================================

    function renderTransactions(data) {
        const tplTable = document.getElementById('tpl-results-table');
        const tplRow = document.getElementById('tpl-transaction-row');
        const tplErrTooMany = document.getElementById('tpl-status-error-too-many');
        const tplLinked = document.getElementById('tpl-status-linked');
        const tplNoMatch = document.getElementById('tpl-status-no-correspondence');
        const tplSelect = document.getElementById('tpl-correspondence-select');
        const tplOptgroup = document.getElementById('tpl-optgroup');
        const tplOption = document.getElementById('tpl-select-option');

        if (!tplTable || !tplRow) return;

        const tableNode = tplTable.content.cloneNode(true);
        const tableWrapper = tableNode.querySelector('#qonto-table-wrapper');
        const tbody = tableNode.querySelector('.qonto-transactions-tbody');

        if (tableWrapper) {
            tableWrapper.setAttribute('data-bank-rowid', data.bank_rowid || '');
        }

        const translationsElem = document.getElementById('qontosync-js-translations');
        const groupKeys = [
            { key: 'bank', dataAttr: 'optgroupBank' },
            { key: 'cinv', dataAttr: 'optgroupCinv' },
            { key: 'sinv', dataAttr: 'optgroupSinv' },
            { key: 'vat', dataAttr: 'optgroupVat' },
            { key: 'social', dataAttr: 'optgroupSocial' },
            { key: 'salary', dataAttr: 'optgroupSalary' },
            { key: 'expense', dataAttr: 'optgroupExpense' }
        ];

        const transactions = data.transactions || [];

        transactions.forEach(function (t) {
            const row = tplRow.content.cloneNode(true);
            const tr = row.querySelector('tr');

            const isLinked = (t.trx_status === 'linked' && t.linked.rowid > 0);
            tr.classList.add(isLinked ? 'trx-linked' : 'trx-unlinked');

            if (data.hide_linked && isLinked) {
                tr.style.display = 'none';
            }

            // 1. Date
            const dateCell = tr.querySelector('.trx-date');
            if (dateCell) dateCell.textContent = t.transaction.date_formatted || '';

            // 2. Label & Reference & ID
            const labelElem = tr.querySelector('.trx-label');
            if (labelElem) labelElem.textContent = t.transaction.label || '';

            if (t.transaction.reference) {
                const refBadge = tr.querySelector('.trx-reference');
                if (refBadge) {
                    refBadge.textContent = t.transaction.reference;
                    refBadge.style.display = 'inline-block';
                }
            }

            const idElem = tr.querySelector('.trx-id-display');
            if (idElem) idElem.textContent = 'ID: ' + t.transaction.id;

            // 3. Amount
            const amountElem = tr.querySelector('.trx-amount');
            if (amountElem) {
                amountElem.textContent = (t.transaction.amount || '') + ' ' + (t.transaction.currency || '');
                amountElem.style.color = t.transaction.side === 'debit' ? 'var(--amountremaintopaycolor)' : 'var(--amountpaymentcomplete)';
            }

            // 4. Correspondence Column
            const correspCell = tr.querySelector('.trx-correspondence-cell');
            if (correspCell) {
                if (t.trx_status === 'errorTooManyTrx') {
                    if (tplErrTooMany) {
                        correspCell.appendChild(tplErrTooMany.content.cloneNode(true));
                    }
                } else if (isLinked) {
                    if (tplLinked) {
                        const linkedBadge = tplLinked.content.cloneNode(true);
                        const linkA = linkedBadge.querySelector('.trx-link-url');
                        if (linkA) linkA.href = t.linked.url;
                        const linkedIdSpan = linkedBadge.querySelector('.trx-linked-id');
                        if (linkedIdSpan) linkedIdSpan.textContent = t.linked.rowid;
                        correspCell.appendChild(linkedBadge);
                    }
                } else {
                    const hasSuggestions = groupKeys.some(grp => t.suggested[grp.key]?.length > 0);
                    if (hasSuggestions && tplSelect) {
                        const selectNode = tplSelect.content.cloneNode(true);
                        const select = selectNode.querySelector('select');
                        const sanitizedId = t.transaction.id.replace(/[^a-zA-Z0-9_-]/g, '_');
                        select.name = 'target_val[' + t.transaction.id + ']';
                        select.id = 'form_select_' + sanitizedId;
                        select.setAttribute('data-qonto-id', t.transaction.id);
                        select.setAttribute('data-trx-sig', t.transaction.sig || '');

                        groupKeys.forEach(function (grp) {
                            const items = t.suggested[grp.key] || [];
                            if (items.length > 0 && tplOptgroup) {
                                const optgroupNode = tplOptgroup.content.cloneNode(true);
                                const optgroup = optgroupNode.querySelector('optgroup');
                                if (translationsElem?.dataset[grp.dataAttr]) {
                                    optgroup.label = translationsElem.dataset[grp.dataAttr];
                                }

                                items.forEach(function (item) {
                                    if (tplOption) {
                                        const optNode = tplOption.content.cloneNode(true);
                                        const opt = optNode.querySelector('option');
                                        opt.value = item.type + '_' + item.doc_id;
                                        opt.setAttribute('data-type', item.type);
                                        opt.setAttribute('data-doc-id', item.doc_id);
                                        opt.textContent = item.label;
                                        optgroup.appendChild(opt);
                                    }
                                });

                                select.appendChild(optgroup);
                            }
                        });

                        correspCell.appendChild(selectNode);
                    } else if (tplNoMatch) {
                        correspCell.appendChild(tplNoMatch.content.cloneNode(true));
                    }
                }
            }

            // 5. Actions Dropdown
            const advMatchBtn = tr.querySelector('.btn-open-advanced-match');
            if (advMatchBtn) {
                advMatchBtn.setAttribute('data-qonto-id', t.transaction.id);
                advMatchBtn.setAttribute('data-trx-sig', t.transaction.sig || '');
                advMatchBtn.setAttribute('data-bank-rowid', data.bank_rowid || '');
            }

            if (isLinked) {
                const unlinkBtn = tr.querySelector('.btn-ask-unlink');
                if (unlinkBtn) {
                    unlinkBtn.setAttribute('data-bank-line-id', t.linked.rowid);
                    unlinkBtn.setAttribute('data-bank-rowid', data.bank_rowid || '');
                    unlinkBtn.style.display = 'block';
                }
            } else if (t.trx_status === 'unlinked') {
                const odBtn = tr.querySelector('.btn-ask-create-od');
                if (odBtn) {
                    odBtn.setAttribute('data-qonto-id', t.transaction.id);
                    odBtn.setAttribute('data-trx-sig', t.transaction.sig || '');
                    odBtn.setAttribute('data-bank-rowid', data.bank_rowid || '');
                    odBtn.style.display = 'block';
                }
                const transferBtn = tr.querySelector('.btn-ask-create-transfer');
                if (transferBtn) {
                    transferBtn.setAttribute('data-qonto-id', t.transaction.id);
                    transferBtn.setAttribute('data-trx-sig', t.transaction.sig || '');
                    transferBtn.setAttribute('data-bank-rowid', data.bank_rowid || '');
                    transferBtn.setAttribute('data-side', t.transaction.side || '');
                    transferBtn.style.display = 'block';
                }
            }

            tbody.appendChild(tr);
        });

        container.empty().append(tableNode);

        const tplAllLinked = document.getElementById('tpl-all-linked-message');
        if (tplAllLinked) {
            container.append(tplAllLinked.content.cloneNode(true));
        }

        // Initialize Select2 on newly rendered selects
        container.find('select.flat').select2({
            width: 'resolve',
            dropdownAutoWidth: false,
            minimumResultsForSearch: 5
        });

        checkAllLinkedVisibility();
    }

    function checkAllLinkedVisibility() {
        const totalRows = container.find('.trx-row').length;
        const unlinkedRows = container.find('.trx-unlinked').length;

        const isHidingLinked = $('#qontosync_eye_icon').hasClass('fa-eye-slash');

        const tableWrapper = container.find('#qonto-table-wrapper');
        const allLinkedMsg = container.find('#qonto-all-linked-message');

        if (totalRows > 0 && unlinkedRows === 0 && isHidingLinked) {
            tableWrapper.hide();
            allLinkedMsg.show();
        } else {
            tableWrapper.show();
            allLinkedMsg.hide();
        }
    }

    // ==========================================
    // EVENT HANDLERS
    // ==========================================

    // Form search submit
    searchForm.on('submit', function (e) {
        e.preventDefault();
        loadTransactions();
    });


    // Hide/show linked transactions. The native Dolibarr switch (ajax_constantonoff) only swaps its
    // #set_/#del_ spans once the server has saved the user setting: reflect that state, never guess it.
    $(document).ajaxSuccess(function (_event, _xhr, settings) {
        if (String(settings.url).indexOf('/core/ajax/constantonoff.php') === -1
            || String(settings.data).indexOf('name=QONTOSYNC_HIDE_LINKED') === -1) {
            return;
        }
        // Deferred so that the native success callback has updated the switch first
        setTimeout(function () {
            const hide = $('#del_QONTOSYNC_HIDE_LINKED').is(':visible');
            $('.trx-linked').toggle(!hide);
            $('#qontosync_eye_icon').toggleClass('fa-eye-slash', hide).toggleClass('fa-eye', !hide);
            checkAllLinkedVisibility();
        }, 0);
    });

    // Auto-loader if bank account is already selected
    const bankSelect = searchForm.find('select[name="bank_rowid"]');
    if (bankSelect.length > 0 && bankSelect.val() > 0) {
        setTimeout(function () {
            loadTransactions();
        }, 150);
    }
});
