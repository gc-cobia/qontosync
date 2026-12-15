/*
 * QontoSync dolibarr module
 * @file       js/admin/accounts.js
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

// Bank accounts tab of the setup: list of the Qonto bank accounts.
$(document).ready(function () {
    const container = $('#qontosync_accounts_container');

    // The page shows only a message when the module is not ready (API not configured...)
    if (container.length === 0) return;

    const labels = document.getElementById('qontosync-js-translations').dataset;

    const cloneTemplate = (id) => document.getElementById(id).content.cloneNode(true);

    // List the Qonto bank accounts (getBankAccounts)
    async function loadAccounts() {
        QontoSync.displaySpinner(container, labels.loading);

        try {
            const data = await QontoSync.apiCall('admin', 'getBankAccounts');
            if (data.error) {
                container.empty();
                QontoSync.showNotification(data.error, 'error');
            } else {
                renderAccounts(data.accounts);
            }
        } catch (error) {
            container.empty();
            QontoSync.notifyText(labels.ajaxError + ' : ' + error.message, 'error');
        }
    }

    // Table of the bank accounts, as Qonto returns them
    function renderAccounts(accounts) {
        const content = cloneTemplate('tpl-accounts-table');
        const tbody = content.querySelector('tbody');

        if (accounts.length === 0) {
            tbody.append(cloneTemplate('tpl-accounts-empty-row'));
        }

        accounts.forEach(function (account) {
            const row = cloneTemplate('tpl-account-row');
            row.querySelector('.col-name').textContent = account.name;
            row.querySelector('.col-iban').textContent = account.iban;
            row.querySelector('.col-currency').textContent = account.currency;
            row.querySelector('.col-type').textContent = account.is_external_account ? labels.external : 'Qonto';
            row.querySelector('.col-status').textContent = account.status === 'closed' ? labels.closed : labels.open;
            tbody.append(row);
        });

        container.empty().append(content);
    }

    loadAccounts();
});
