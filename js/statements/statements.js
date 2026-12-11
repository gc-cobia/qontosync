/*
 * QontoSync dolibarr module 
 * @file       js/statements/statements.js
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

$(document).ready(function () {
    const container = $('#qontosync_results_container');
    const searchForm = $('#qontosync_search_form');

    // Message inviting to search, shown again when a search finds nothing
    const initialContent = container.html();

    // ==========================================
    // SHARED ENGINE (core.js)
    // ==========================================

    const apiCall = (action, data) => QontoSync.apiCall('statements', action, data);
    const translateError = QontoSync.translateError;
    const showNotification = QontoSync.showNotification;
    const displaySpinner = (message) => QontoSync.displaySpinner(container, message);
    const displayAlert = (type, message) => QontoSync.displayAlert(container, type, message);

    // ==========================================
    // ASYNC FETCH FUNCTIONS
    // ==========================================

    // Load statements (getStatements)
    async function loadStatements() {
        const payloadData = {
            year: parseInt(searchForm.find('[name="year"]').val(), 10) || 0,
            bank_rowid: parseInt(searchForm.find('[name="bank_rowid"]').val(), 10) || 0
        };

        if (payloadData.bank_rowid <= 0) {
            showNotification('NO_BANK_SELECTED', 'warning');
            return;
        }

        displaySpinner(langSearching);

        try {
            const data = await apiCall('getStatements', payloadData);

            if (data.error === 'NO_TRANSACTIONS_FOUND') {
                container.html(initialContent);
                showNotification(data.error, 'warning');
            } else if (data.error) {
                displayAlert('error', translateError(data.error));
            } else {
                renderStatements(data);
            }

        } catch (error) {
            displayAlert('error', langAjaxError + ' : ' + error.message);
        }
    }

    // Import / synchronize statements into GED (updateStatements)
    async function updateStatements() {
        const statementsWrapper = container.find('#qonto-statements-wrapper');
        const bankRowid = parseInt(statementsWrapper.attr('data-bank-rowid') || searchForm.find('[name="bank_rowid"]').val(), 10) || 0;
        const year = parseInt(statementsWrapper.attr('data-year') || searchForm.find('[name="year"]').val(), 10) || 0;

        if (bankRowid <= 0) {
            showNotification('NO_BANK_SELECTED', 'warning');
            return;
        }

        const btn = $('#btn_import_statements');
        const originalHtml = btn.html();

        // Change import button to loader
        btn.html('<i class="fas fa-spinner fa-pulse marginrightonly"></i>' + langProcessBatch);
        btn.prop('disabled', true);

        try {
            const data = await apiCall('updateStatements', {
                bank_rowid: bankRowid,
                year: year
            });

            btn.html(originalHtml);
            btn.prop('disabled', false);

            if (data.error) {
                showNotification(data.error, 'error');
            } else if (data.error_count > 0) {
                const translationsElem = document.getElementById('qontosync-js-translations');
                const batchPattern = translationsElem?.dataset.successSyncBatch || 'Synchronization completed: %s statement(s) downloaded, %s failed.';
                const successCount = (data.success_count !== undefined) ? data.success_count : 0;
                const errorCount = (data.error_count !== undefined) ? data.error_count : 0;
                let msg = batchPattern;
                if (msg.includes('%s')) {
                    msg = msg.replace('%s', successCount).replace('%s', errorCount);
                } else {
                    msg = msg + ' (' + successCount + ' OK, ' + errorCount + ' KO)';
                }
                showNotification(msg, 'warning');
                loadStatements();
            } else {
                const translationsElem = document.getElementById('qontosync-js-translations');
                const msg = translationsElem?.dataset.successSync || 'Bank statements successfully synchronized.';
                showNotification(msg, 'success');
                loadStatements();
            }

        } catch (error) {
            btn.html(originalHtml);
            btn.prop('disabled', false);
            showNotification(langAjaxError + ' : ' + error.message, 'error');
        }
    }

    // Fetching translations from HTML
    const langAjaxError = searchForm.data('lang-ajax-error') || 'Error';
    const langProcessBatch = searchForm.data('lang-processing-batch') || 'Processing...';
    const langSearching = searchForm.data('lang-searching') || 'Searching...';

    // ==========================================
    // CLIENT-SIDE RENDERING ENGINE
    // ==========================================

    function renderStatements(data) {
        const tplTable = document.getElementById('tpl-statements-table');
        const tplRow = document.getElementById('tpl-statement-row');
        const translationsElem = document.getElementById('qontosync-js-translations');

        if (!tplTable || !tplRow) return;

        const tableNode = tplTable.content.cloneNode(true);
        const statementsWrapper = tableNode.querySelector('#qonto-statements-wrapper');
        const tbody = tableNode.querySelector('.qonto-statements-tbody');

        if (statementsWrapper) {
            statementsWrapper.setAttribute('data-bank-rowid', data.bank_rowid || '');
            statementsWrapper.setAttribute('data-year', data.year || '');
        }

        const transOpen = translationsElem?.dataset.open || 'Open';
        const transAvailable = translationsElem?.dataset.available || 'Available';
        const transNotAvailable = translationsElem?.dataset.notAvailable || 'Not available';

        const months = data.statements || [];

        months.forEach(function (item) {
            const row = tplRow.content.cloneNode(true);
            const tr = row.querySelector('tr');

            // Month label
            const monthText = tr.querySelector('.col-month-text');
            if (monthText) {
                monthText.textContent = item.label || '';
            } else {
                const monthCol = tr.querySelector('.col-month');
                if (monthCol) monthCol.textContent = item.label || '';
            }

            const colDoliOpen = tr.querySelector('.col-doli-open');
            const colQontoOpen = tr.querySelector('.col-qonto-open');
            const colDiffOpen = tr.querySelector('.col-diff-open');
            const colDoliClose = tr.querySelector('.col-doli-close');
            const colQontoClose = tr.querySelector('.col-qonto-close');
            const colDiffClose = tr.querySelector('.col-diff-close');
            const colAction = tr.querySelector('.col-action');

            if (item.is_future) {
                if (colDoliOpen) colDoliOpen.textContent = '-';
                if (colQontoOpen) colQontoOpen.textContent = '-';
                if (colDiffOpen) colDiffOpen.textContent = '-';
                if (colDoliClose) colDoliClose.textContent = '-';
                if (colQontoClose) colQontoClose.textContent = '-';
                if (colDiffClose) colDiffClose.textContent = '-';
                if (colAction) colAction.textContent = '-';
            } else {
                if (colDoliOpen) colDoliOpen.textContent = item.dolibarr_opening || '0';
                if (colQontoOpen) colQontoOpen.textContent = item.qonto_opening || '0';
                if (colDiffOpen) {
                    colDiffOpen.textContent = item.diff_open_formatted || '0';
                    colDiffOpen.style.color = (item.diff_open === 0) ? 'var(--amountpaymentcomplete)' : 'var(--amountremaintopaycolor)';
                }

                if (colDoliClose) colDoliClose.textContent = item.dolibarr_closing || '0';
                if (colQontoClose) colQontoClose.textContent = item.qonto_closing || '0';
                if (colDiffClose) {
                    colDiffClose.textContent = item.diff_close_formatted || '0';
                    colDiffClose.style.color = (item.diff_close === 0) ? 'var(--amountpaymentcomplete)' : 'var(--amountremaintopaycolor)';
                }

                if (colAction) {
                    colAction.textContent = '';
                    if (item.in_dolibarr) {
                        const linkA = document.createElement('a');
                        linkA.href = item.dolibarr_url;
                        linkA.target = '_blank';
                        linkA.className = 'badge badge-success';
                        linkA.style.color = 'white';
                        linkA.style.textDecoration = 'none';
                        linkA.style.padding = '6px';

                        const icon = document.createElement('i');
                        icon.className = 'fas fa-file-pdf marginrightonly';
                        linkA.appendChild(icon);
                        linkA.appendChild(document.createTextNode(transOpen));

                        colAction.appendChild(linkA);
                    } else if (item.in_qonto) {
                        const spanAvail = document.createElement('span');
                        spanAvail.className = 'badge badge-warning qonto-sync-available';
                        spanAvail.setAttribute('data-url', item.dolibarr_url || '');
                        spanAvail.setAttribute('data-open-text', transOpen);

                        const icon = document.createElement('i');
                        icon.className = 'fas fa-sync marginrightonly';
                        spanAvail.appendChild(icon);
                        spanAvail.appendChild(document.createTextNode(transAvailable));

                        colAction.appendChild(spanAvail);
                    } else {
                        const spanNotAvail = document.createElement('span');
                        spanNotAvail.className = 'opacitymedium small';
                        spanNotAvail.textContent = transNotAvailable;
                        colAction.appendChild(spanNotAvail);
                    }
                }
            }

            tbody.appendChild(tr);
        });

        container.empty().append(tableNode);
    }

    // ==========================================
    // EVENT HANDLERS
    // ==========================================

    // Form search submit
    searchForm.on('submit', function (e) {
        e.preventDefault();
        loadStatements();
    });

    // Process import statements
    $(document).on('click', '#btn_import_statements', function (e) {
        e.preventDefault();
        updateStatements();
    });

    // Auto-loader if bank account is already selected
    const bankSelect = searchForm.find('select[name="bank_rowid"]');
    if (bankSelect.length > 0 && bankSelect.val() > 0) {
        setTimeout(function () {
            loadStatements();
        }, 150);
    }
});