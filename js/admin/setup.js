/*
 * QontoSync dolibarr module
 * @file       js/admin/setup.js
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

// Configuration tab of the setup: test of the connection to Qonto, with the credentials typed in the form.
$(document).ready(function () {
    const testButton = $('#btn_test_connection');
    const form = testButton.closest('form');
    const labels = document.getElementById('qontosync-js-translations').dataset;

    // Test the connection (testConnection), without saving the credentials
    async function testConnection() {
        const originalText = testButton.val();
        testButton.prop('disabled', true).val(labels.processing);

        try {
            const data = await QontoSync.apiCall('admin', 'testConnection', {
                slug: form.find('[name="QONTOSYNC_SLUG"]').val(),
                api_key: form.find('[name="QONTOSYNC_API_KEY"]').val(),
                sandbox_token: form.find('[name="QONTOSYNC_SANDBOX_TOKEN"]').val()
            });
            if (data.error) {
                QontoSync.notifyText(data.error, 'error');
            } else {
                QontoSync.notifyText(labels.connected, 'success');
            }
        } catch (error) {
            QontoSync.notifyText(labels.ajaxError + ' : ' + error.message, 'error');
        }

        testButton.prop('disabled', false).val(originalText);
    }

    testButton.on('click', testConnection);
});
