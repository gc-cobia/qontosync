/*
 * QontoSync dolibarr module
 * @file       js/admin/accounts.js
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

// Bank accounts tab of the setup: list of the Qonto bank accounts, synchronization with Qonto (IBAN certificates one
// by one, then the dialog of the creations and updates) and unlinking.
$(document).ready(function () {
    const container = $('#qontosync_accounts_container');
    const syncButton = $('#btn_sync_accounts');
    const syncDialog = $('#dialog-sync-accounts');

    // The page shows only a message when the module is not ready (API not configured...)
    if (container.length === 0) return;

    const labels = document.getElementById('qontosync-js-translations').dataset;

    // Wider than the other action dialogs: it holds tables
    const SYNC_DIALOG_MAX_WIDTH = 900;

    // ==========================================
    // SHARED ENGINE (core.js)
    // ==========================================

    const apiCall = (action, data) => QontoSync.apiCall('admin', action, data);

    const notify = QontoSync.notifyText;
    const showMessages = QontoSync.showMessages;

    // Call an action and show its messages. Returns its answer, null on error (already shown)
    async function callAndNotify(action, data) {
        try {
            const answer = await apiCall(action, data);
            if (answer.error) {
                notify(answer.error, 'error');
                return null;
            }
            showMessages(answer.messages);
            return answer;
        } catch (error) {
            notify(labels.ajaxError + ' : ' + error.message, 'error');
            return null;
        }
    }

    // Replace the %s of a translated text, in order
    function formatText(text, ...values) {
        return values.reduce((result, value) => result.replace('%s', () => String(value)), text);
    }

    // ==========================================
    // SYNCHRONIZE BUTTON
    // ==========================================

    const syncButtonText = syncButton.text();

    // Loader with its text in the Synchronize button, which cannot be clicked meanwhile
    function setBusy(text) {
        const icon = $('<i class="fas fa-spinner fa-pulse marginrightonly"></i>');
        syncButton.prop('disabled', true).empty().append(icon, document.createTextNode(text));
    }

    function setReady() {
        syncButton.prop('disabled', false).text(syncButtonText);
    }

    // ==========================================
    // ACTIONS
    // ==========================================

    // List the bank accounts (getAccounts)
    async function loadAccounts() {
        syncButton.prop('disabled', true);
        QontoSync.displaySpinner(container, labels.loading);

        try {
            const data = await apiCall('getAccounts');
            if (data.error) {
                QontoSync.displayAlert(container, 'error', QontoSync.translateError(data.error));
            } else {
                showMessages(data.messages);
                renderAccounts(data);
            }
        } catch (error) {
            QontoSync.displayAlert(container, 'error', labels.ajaxError + ' : ' + error.message);
        }

        setReady();
    }

    // Synchronize (syncAccounts), then ask what to create and update if there is something left
    async function syncAccounts() {
        setBusy(labels.processing);

        const data = await callAndNotify('syncAccounts');
        if (data) {
            renderAccounts(data);
            await saveCertificates(data.certificates);

            if (data.missing.length > 0 || data.updates_html !== '') {
                openSyncDialog(data);
            } else {
                notify(labels.upToDate, 'success');
            }
        }

        setReady();
    }

    // Create and update what was chosen in the dialog (applySync)
    async function applySync(creations, updates) {
        setBusy(labels.processing);

        const data = await callAndNotify('applySync', { creations: creations, updates: updates });
        if (data) {
            renderAccounts(data);
            await saveCertificates(data.certificates);
        }

        setReady();
    }

    // Store the IBAN certificates (saveIbanCertificate), one call per bank account
    async function saveCertificates(accountIds) {
        let saved = 0;

        for (const [index, accountId] of accountIds.entries()) {
            setBusy(formatText(labels.certificateProgress, index + 1, accountIds.length));
            const data = await callAndNotify('saveIbanCertificate', { account_id: accountId });
            // Session expired, server or Qonto unreachable...: the next calls would fail too
            if (!data) break;
            if (data.saved) saved++;
        }

        if (saved > 0) {
            notify(formatText(labels.certificatesSaved, saved), 'success');
        }
    }

    // Remove a link (unlinkAccount)
    async function unlinkAccount(accountId) {
        if (await callAndNotify('unlinkAccount', { account_id: accountId })) {
            loadAccounts();
        }
    }

    // ==========================================
    // CLIENT-SIDE RENDERING ENGINE
    // ==========================================

    const cloneTemplate = (id) => document.getElementById(id).content.cloneNode(true);

    function renderAccounts(data) {
        const content = cloneTemplate('tpl-accounts-table');
        const tbody = content.querySelector('tbody');

        if (data.accounts.length === 0) {
            tbody.append(cloneTemplate('tpl-accounts-empty-row'));
        }

        data.accounts.forEach(function (account) {
            const row = cloneTemplate('tpl-account-row');
            row.querySelector('.col-name').textContent = account.name;
            row.querySelector('.col-iban').textContent = account.iban;
            row.querySelector('.col-currency').textContent = account.currency;
            row.querySelector('.col-type').textContent = account.external ? labels.external : 'Qonto';
            row.querySelector('.col-status').textContent = account.closed ? labels.closed : labels.open;
            if (account.bank_account_html) {
                // Link made and escaped by Dolibarr (Account::getNomUrl())
                row.querySelector('.col-bank-account').innerHTML = account.bank_account_html;
            }
            tbody.append(row);
        });

        if (data.orphans.length > 0) {
            content.append(renderOrphans(data.orphans));
        }

        container.empty().append(content);

        // Tooltips of the new links (Dolibarr 24 and above)
        window.Dolibarr?.initNewContent?.('#qontosync_accounts_container');
    }

    // Dolibarr bank accounts linked to a Qonto bank account that the organization no longer returns
    function renderOrphans(orphans) {
        const content = cloneTemplate('tpl-orphans-table');
        const tbody = content.querySelector('tbody');

        orphans.forEach(function (orphan) {
            const row = cloneTemplate('tpl-orphan-row');
            row.querySelector('.col-bank-account').innerHTML = orphan.bank_account_html;
            row.querySelector('.col-qonto-id').textContent = '(' + orphan.qonto_account_id + ')';
            row.querySelector('.btn-unlink-account').dataset.accountId = orphan.account_id;
            tbody.append(row);
        });

        return content;
    }

    // ==========================================
    // SYNCHRONIZATION DIALOG
    // ==========================================

    function openSyncDialog(data) {
        const missingBlock = syncDialog.find('.sync-missing').toggle(data.missing.length > 0);
        const missingBody = missingBlock.find('tbody').empty();
        data.missing.forEach(function (account) {
            const row = cloneTemplate('tpl-missing-row');
            row.querySelector('tr').dataset.qontoId = account.id;
            row.querySelector('.missing-name').textContent = account.name;
            row.querySelector('.missing-closed').hidden = !account.closed;
            row.querySelector('.missing-ref').value = account.ref;
            row.querySelector('.missing-label').value = account.label;
            missingBody.append(row);
        });

        // Table made and escaped by tpl/bankaccount_changes.tpl.php
        syncDialog.find('.sync-updates').toggle(data.updates_html !== '')
            .find('.sync-updates-table').html(data.updates_html);

        QontoSync.confirmDialog(syncDialog, function (close) {
            const creations = readCreations();
            const updates = readUpdates();
            close();
            if (creations.length > 0 || updates.length > 0) {
                applySync(creations, updates);
            }
        }, SYNC_DIALOG_MAX_WIDTH);
    }

    // Qonto bank accounts checked in the dialog, with their reference and label
    function readCreations() {
        return syncDialog.find('.sync-missing tbody tr').has('.missing-check:checked').map(function () {
            const row = $(this);
            return {
                id: this.dataset.qontoId,
                ref: row.find('.missing-ref').val(),
                label: row.find('.missing-label').val()
            };
        }).get();
    }

    // Values checked in the dialog, by bank account (inputs of tpl/bankaccount_changes.tpl.php: qupdacc_<n> holds the ID
    // of the bank account, qupd_<n>_<field> are its checkboxes)
    function readUpdates() {
        return syncDialog.find('[id^="qupdacc_"]').map(function () {
            const prefix = 'qupd_' + this.id.slice('qupdacc_'.length) + '_';
            const fields = syncDialog.find('[id^="' + prefix + '"]:checked').map(function () {
                return this.id.slice(prefix.length);
            }).get();
            return fields.length > 0 ? { account_id: parseInt(this.value, 10) || 0, fields: fields } : null;
        }).get();
    }

    // ==========================================
    // EVENT HANDLERS
    // ==========================================

    syncButton.on('click', syncAccounts);

    container.on('click', '.btn-unlink-account', function () {
        $(this).prop('disabled', true);
        unlinkAccount(parseInt(this.dataset.accountId, 10) || 0);
    });

    loadAccounts();
});
