/*
 * QontoSync dolibarr module
 * @file       js/core.js
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

// Engine shared by the pages of the module: AJAX calls to the router, error translations, notifications,
// spinner and alert box. Load it before the scripts of the page ($arrayofjs), which use window.QontoSync.
//
// Each page using it provides, in its template:
// - <div id="qontosync-js-translations"> with data-router-url (dol_buildpath() of ajax/router.php) and one
//   data-error-* attribute per error code the page can receive, translated (see translateError());
// - the <template> tpl-spinner and tpl-alert-box, for displaySpinner() and displayAlert().
window.QontoSync = window.QontoSync || {};

(function (QontoSync) {

    // Hidden element holding the translations of the page and the router URL
    const TRANSLATIONS_ID = 'qontosync-js-translations';

    // Call an action of a controller through ajax/router.php; returns the decoded JSON answer.
    // Throws an Error on a refused session, token or permission or on no answer at all (translated message), or on an
    // unreadable answer (HTTP status).
    QontoSync.apiCall = async function (controller, action, data = {}) {
        const routerUrl = document.getElementById(TRANSLATIONS_ID)?.dataset.routerUrl;
        if (!routerUrl) {
            throw new Error('#' + TRANSLATIONS_ID + ' has no data-router-url');
        }

        const tokenVal = $('input[name="token"]').val() || '';

        const payload = {
            token: tokenVal,
            controller: controller,
            action: action,
            data: data
        };

        let response;
        try {
            response = await fetch(routerUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify(payload)
            });
        } catch {
            // No answer at all (network down, server stopped...): the browser's own message ("Failed to fetch") is
            // technical and in English, show the translated one instead
            throw new Error(QontoSync.translateError('SERVER_UNREACHABLE'));
        }

        if (response.status === 401 || response.status === 403) {
            // The router answers SESSION_EXPIRED, INVALID_TOKEN or PERMISSION_DENIED: show its translation
            const denied = await response.json().catch(() => null);
            throw new Error(QontoSync.translateError(denied?.error || 'PERMISSION_DENIED'));
        }

        const result = await response.json().catch(() => null);

        if (!result) {
            throw new Error('HTTP ' + response.status + ' ' + response.statusText);
        }

        if (!response.ok && !result.error) {
            throw new Error('HTTP ' + response.status + ' ' + response.statusText);
        }

        return result;
    };

    // Translation of an error code from the data-error-* attributes of #qontosync-js-translations,
    // e.g. FAILED_TO_CREATE_PAYMENT -> data-error-failed-to-create-payment. The code itself when not translated.
    QontoSync.translateError = function (errorCode) {
        if (!errorCode || typeof errorCode !== 'string') return errorCode || '';
        const translationsElem = document.getElementById(TRANSLATIONS_ID);
        if (translationsElem) {
            // e.g. FAILED_TO_CREATE_PAYMENT -> errorFailedToCreatePayment
            const parts = errorCode.toLowerCase().split('_');
            const camelKey = 'error' + parts.map(function (w) {
                return w.charAt(0).toUpperCase() + w.slice(1);
            }).join('');
            if (translationsElem.dataset?.[camelKey]) {
                return translationsElem.dataset[camelKey];
            }
        }
        return errorCode;
    };

    // Notification (jnotify) of a message; error and warning messages are taken as error codes to translate
    QontoSync.showNotification = function (message, type) {
        if (!message) return;

        const displayMsg = (type === 'errors' || type === 'error' || type === 'warnings' || type === 'warning') ? QontoSync.translateError(message) : message;

        // Mapping PHP (Dolibarr) types to JS (jnotify)
        let jnType = 'success'; // Default
        if (type === 'warnings' || type === 'warning') jnType = 'warning';
        if (type === 'errors' || type === 'error') jnType = 'error';

        if (typeof $.jnotify === 'function') {
            $.jnotify(displayMsg, jnType);
        } else {
            // Native Dolibarr notifications fallback
            alert(displayMsg);
        }
    };

    // Notification of a plain text or of an error code: escaped, as jnotify shows HTML
    QontoSync.notifyText = function (text, type) {
        QontoSync.showNotification(QontoSync.escapeHtml(text), type);
    };

    // Notifications of the messages of a controller: [{type: 'mesgs', 'warnings' or 'errors', text: plain text}]
    QontoSync.showMessages = function (messages) {
        (messages || []).forEach(function (message) {
            QontoSync.notifyText(message.text, message.type);
        });
    };

    // Show the Template Spinner / Loader with its message in target, replacing its content.
    // compact: smaller icon and padding, for a loader in a pop-up (see .qonto-loading-compact in qontosync.css)
    QontoSync.displaySpinner = function (target, message, compact = false) {
        const tpl = document.getElementById('tpl-spinner');
        if (!tpl) return;
        const clone = tpl.content.cloneNode(true);
        const textSpan = clone.querySelector('.qonto-spinner-text');
        if (textSpan) {
            textSpan.textContent = message;
        }
        const loadingBox = clone.querySelector('.qonto-loading-container');
        if (compact && loadingBox) {
            loadingBox.classList.add('qonto-loading-compact');
        }
        $(target).empty().append(clone);
    };

    // Show the Template Spinner / Loader with its message in a pop-up over target, whose content stays visible behind.
    // target must be in a positioned element (class qonto-overlay-area, dialog...), which the pop-up covers. Neither
    // target nor others, elements outside target (form, button...), can be used meanwhile.
    // Returns setMessage(message), which changes the message, setContent(content), which replaces the loader, and hide(),
    // which removes the pop-up.
    QontoSync.displayOverlay = function (target, others, message) {
        const blocked = $(target).add(others).prop('inert', true);
        const overlay = $('<div class="qonto-loading-overlay" role="status"><div class="qonto-loading-popup"></div></div>');
        const popup = overlay.children();

        QontoSync.displaySpinner(popup, message, true);
        $(target).after(overlay);

        return {
            setMessage: function (text) {
                popup.find('.qonto-spinner-text').text(text);
            },
            setContent: function (content) {
                popup.empty().append(content);
            },
            hide: function () {
                overlay.remove();
                blocked.prop('inert', false);
            }
        };
    };

    // Show the Template Alert Box (type: CSS class of the box, e.g. 'error') with its message in target,
    // replacing its content. The message is shown as is: translate error codes before.
    QontoSync.displayAlert = function (target, type, message) {
        const tpl = document.getElementById('tpl-alert-box');
        if (!tpl) return;
        const clone = tpl.content.cloneNode(true);
        const box = clone.querySelector('.qonto-alert-box');
        if (box) {
            box.classList.add(type);
        }
        const textSpan = clone.querySelector('.qonto-alert-text');
        if (textSpan) {
            textSpan.textContent = message;
        }
        $(target).empty().append(clone);
    };

    // Default width of the action dialogs (95% of the window on a small screen)
    const ACTION_DIALOG_MAX_WIDTH = 550;

    // Open the action dialog $dialog (a hidden element of the template, with its title and its Yes/No labels in
    // data-yes and data-no). No closes it; Yes runs onConfirm(close), which closes the dialog by calling close()
    // when it is ready, e.g. not if a check fails and the user must correct the form.
    // maxWidth: width of the dialog, for one that holds more than a short form.
    QontoSync.confirmDialog = function ($dialog, onConfirm, maxWidth = ACTION_DIALOG_MAX_WIDTH) {
        const textYes = $dialog.data('yes') || 'Yes';
        const textNo = $dialog.data('no') || 'No';

        $dialog.dialog({
            resizable: false,
            height: 'auto',
            width: Math.min($(window).width() * 0.95, maxWidth),
            modal: true,
            buttons: [
                {
                    text: textYes,
                    click: function () {
                        const $thisDialog = $(this);
                        return onConfirm(function () {
                            $thisDialog.dialog('close');
                        });
                    }
                },
                {
                    text: textNo,
                    click: function () {
                        $(this).dialog('close');
                    }
                }
            ]
        });
    };

    // Escape a text to insert it into HTML
    QontoSync.escapeHtml = function (str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    };

})(window.QontoSync);
