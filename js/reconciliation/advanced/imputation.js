/*
 * QontoSync dolibarr module
 * @file       js/reconciliation/advanced/imputation.js
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

// Live imputation summary of the footer of the advanced modal of the reconciliation page. The rows and their amounts
// are displayed by advanced/rows.js; the typed amounts are read by QontoSync.parseAmount (advanced/amounts.js).

$(document).ready(function () {

    // The amount of a row is typed freely, sign included: only the auto-fill of a checked row (advanced/rows.js)
    // writes a sign, that of the document.

    // LIVE IMPUTATION SUMMARY (sticky footer of the advanced modal)
    // A row filled, emptied or reformatted by advanced/rows.js fires "change" on its amount; a row checked or
    // unchecked by typing its amount fires "change" on its box. Either way the summary is computed again once the row
    // is done, whatever the order of the handlers.
    $(document).on("input change", ".amount_input", function () {
        QontoSync.updateImputationSummary($(this).closest("form"));
    });
    $(document).on("change", ".check_link_doc", function () {
        QontoSync.updateImputationSummary($(this).closest("form"));
    });

});

// Signed transaction amount in cents (#qonto_trx_amount, negative for a debit)
QontoSync.trxSignedCents = function (form) {
    // Machine-formatted by PHP ("-1234.5"), not typed: read as is
    return Math.round((parseFloat($(form).find("#qonto_trx_amount").val()) || 0) * 100);
};

// Sign of the checked documents' type (data-sign, QontoUpdater::docSign()), turning the signed transaction amount into
// the total to impute on them and back: all checked documents share one type. 0 when none is checked.
QontoSync.checkedDocSign = function (form) {
    const sign = parseInt($(form).find(".check_link_doc:checked").first().attr("data-sign"), 10);
    return (sign === 1 || sign === -1) ? sign : 0;
};

// Format an amount with the separators of price() given by the template (data-dec, data-thousand), e.g. "1 234,50"
QontoSync.formatAmount = function (amount, dec, thousand) {
    const [intPart, decPart] = Math.abs(amount).toFixed(2).split(".");
    const sign = Math.round(amount * 100) < 0 ? "-" : "";
    return sign + intPart.replace(/\B(?=(\d{3})+(?!\d))/g, thousand) + dec + decPart;
};

// Refresh the imputation summary of the advanced modal form: transaction amount, total imputed on the checked
// documents and what remains, all with the sign of the transaction. The server only accepts a total equal to the
// transaction amount (QontoUpdater::imputationMatches()), so compared in integer cents like it, and the Validate button
// stays disabled until then.
// Also called by advanced/modal.js once the form is rendered.
QontoSync.updateImputationSummary = function (form) {
    // The footer (summary and button) sits outside the form, at the end of the dialog content (advanced/modal.js)
    const footer = $(form).closest(".ui-dialog-content").find(".qontosync-modal-footer");
    const summary = footer.find(".qontosync-imputation-summary");
    if (!summary.length) return;

    // attr(), not data(): separators must stay raw strings
    const dec = summary.attr("data-dec") ?? ",";
    const thousand = summary.attr("data-thousand") ?? " ";
    const currency = summary.attr("data-currency") || "";
    const format = (cents) => QontoSync.formatAmount(cents / 100, dec, thousand) + (currency ? " " + currency : "");

    // Shown with the sign of the transaction, like the header of the modal (negative for a debit): the amounts typed
    // on the documents (+ invoice, - credit note) are turned into the bank movement they stand for, e.g. 35.67 typed
    // on a supplier invoice counts -35.67 on a debit. Same check as QontoUpdater::imputationMatches(): balanced when
    // the typed total times the documents' sign equals the signed transaction amount.
    const totalCents = QontoSync.trxSignedCents(form);
    const docSign = QontoSync.checkedDocSign(form);
    let typedCents = 0;
    QontoSync.checkedAmounts(form).forEach(function (doc) {
        typedCents += Math.round(doc.amount * 100);
    });
    const imputedCents = typedCents * docSign;
    const remainCents = totalCents - imputedCents;
    // Remaining counted in the direction of the transaction: > 0 still to impute, < 0 exceeded
    const remainDirCents = totalCents < 0 ? -remainCents : remainCents;

    summary.find(".imputation-total").text(format(totalCents));
    summary.find(".imputation-imputed").text(format(imputedCents));

    const remainBox = summary.find(".qontosync-imputation-remain");
    const label = summary.find(".imputation-remain-label");
    remainBox.removeClass("is-balanced is-partial is-exceeded");
    summary.find(".imputation-status-icon").removeClass("fa-check-circle fa-hourglass-half fa-exclamation-triangle");
    if (remainCents === 0) {
        remainBox.addClass("is-balanced");
        summary.find(".imputation-status-icon").addClass("fa-check-circle");
    } else if (remainDirCents > 0) {
        remainBox.addClass("is-partial");
        summary.find(".imputation-status-icon").addClass("fa-hourglass-half");
    } else {
        remainBox.addClass("is-exceeded");
        summary.find(".imputation-status-icon").addClass("fa-exclamation-triangle");
    }
    label.text(remainDirCents < 0 ? label.data("label-exceeded") : label.data("label-remain"));

    // Still to impute: signed like the transaction; an excess: its size
    summary.find(".imputation-remain-value").text(format(remainDirCents < 0 ? Math.abs(remainCents) : remainCents));

    // Validation only once the transaction is fully imputed: the server would refuse any other total.
    // A disabled submit button also blocks the implicit submission (Enter in an amount field).
    footer.find('.action-buttons input[type="submit"]').prop("disabled", remainCents !== 0);
};