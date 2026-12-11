/*
 * QontoSync dolibarr module
 * @file       js/bankaccount.js
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

// Button "Update from Qonto" of the Dolibarr bank account card (tpl/bankaccount_card.tpl.php): store the IBAN
// certificate, then ask which values to update from Qonto if some differ.
$(document).ready(function () {
    const button = $('#btn_qonto_update');
    const dialog = $('#dialog-qonto-update');

    if (button.length === 0) return;

    const labels = document.getElementById('qontosync-js-translations').dataset;
    const buttonText = button.text();
    let busy = false;

    // Wider than the other action dialogs: it holds a table
    const DIALOG_MAX_WIDTH = 900;

    // Messages to show once the card is reloaded
    const MESSAGES_KEY = 'qontosync-bankaccount-messages';

    // Call an action on the bank account, with a loader in the button, which cannot be clicked meanwhile.
    // Returns its answer, null on error (already shown)
    async function callWithLoader(action, data = {}) {
        const icon = $('<i class="fas fa-spinner fa-pulse marginrightonly"></i>');
        busy = true;
        button.empty().append(icon, document.createTextNode(labels.processing));

        let answer = null;
        try {
            answer = await QontoSync.apiCall('bankaccount', action, { account_id: button.data('account-id'), ...data });
            if (answer.error) {
                QontoSync.notifyText(answer.error, 'error');
                answer = null;
            }
        } catch (error) {
            QontoSync.notifyText(labels.ajaxError + ' : ' + error.message, 'error');
        }

        busy = false;
        button.text(buttonText);
        return answer;
    }

    // Click on the button (getUpdates)
    async function getUpdates() {
        const answer = await callWithLoader('getUpdates');
        if (!answer) return;

        QontoSync.showMessages(answer.messages);
        if (answer.updates_html === '') return;

        // Table made and escaped by tpl/bankaccount_changes.tpl.php, its checkboxes are qupd_1_<field>
        dialog.find('.updates-table').html(answer.updates_html);
        QontoSync.confirmDialog(dialog, function (close) {
            const fields = dialog.find('[id^="qupd_1_"]:checked').map(function () {
                return this.id.slice('qupd_1_'.length);
            }).get();
            close();
            if (fields.length > 0) {
                applyUpdates(fields);
            }
        }, DIALOG_MAX_WIDTH);
    }

    // Update the values chosen in the dialog (applyUpdates), then reload the card to show them
    async function applyUpdates(fields) {
        const answer = await callWithLoader('applyUpdates', { fields: fields });
        if (!answer) return;

        if (answer.updated) {
            sessionStorage.setItem(MESSAGES_KEY, JSON.stringify(answer.messages));
            // Not location.reload(): it would send again the form the card may come from
            window.location.href = button.data('card-url');
        } else {
            QontoSync.showMessages(answer.messages);
        }
    }

    button.on('click', function (event) {
        event.preventDefault();
        if (!busy) {
            getUpdates();
        }
    });

    const pendingMessages = sessionStorage.getItem(MESSAGES_KEY);
    if (pendingMessages) {
        sessionStorage.removeItem(MESSAGES_KEY);
        QontoSync.showMessages(JSON.parse(pendingMessages));
    }
});
