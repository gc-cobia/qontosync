/*
 * QontoSync dolibarr module
 * @file       js/reconciliation/advanced/imputation.js
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

// Amounts to impute in the advanced modal of the reconciliation page: reading of the typed amounts, auto-fill of
// the checked documents in the order they are checked, and live imputation summary of the footer.

// Reads an amount typed in the advanced modal, whatever the user's habits: "1 234,56", "1.234,56", "1,234.56", "1'234.56", "12,5 €"...
// Also used by advanced/modal.js to send the amounts as read here, so PHP gets the same numbers as the totals shown.
// - Everything but digits, ".", "," and "-" is ignored (spaces, apostrophes, currency).
// - With both "." and ",", the last one is the decimal separator.
// - A repeated separator ("1.234.567"), or a single one followed by exactly 3 digits after a 1 to 3 digit integer part
//   not starting with 0 ("1.234", "12,345"), separates thousands: an amount has 2 decimals at most.
// - Otherwise it is the decimal separator ("12,5", "0,285").
// A number (e.g. a remaining amount read by jQuery .data()) is returned as is: these rules are for typed text only.
QontoSync.parseAmount = function (val) {
    if (typeof val === 'number') return Number.isFinite(val) ? val : 0;
    let str = String(val ?? '').replace(/[^\d.,-]/g, '');
    const negative = str.startsWith('-');
    str = str.replace(/-/g, '');

    const lastDot = str.lastIndexOf('.');
    const lastComma = str.lastIndexOf(',');
    let decimalPos = -1;
    if (lastDot >= 0 && lastComma >= 0) {
        decimalPos = Math.max(lastDot, lastComma);
    } else if (lastDot >= 0 || lastComma >= 0) {
        const parts = str.split(lastDot >= 0 ? '.' : ',');
        const isThousands = parts.length > 2 || (/^[1-9]\d{0,2}$/.test(parts[0]) && parts[1].length === 3);
        if (!isThousands) decimalPos = Math.max(lastDot, lastComma);
    }

    const intPart = (decimalPos >= 0 ? str.slice(0, decimalPos) : str).replace(/[.,]/g, '');
    const decPart = decimalPos >= 0 ? str.slice(decimalPos + 1) : '';
    const amount = Number((intPart || '0') + '.' + (decPart || '0')) || 0;
    return negative ? -amount : amount;
};

$(document).ready(function () {

    const getAmount = QontoSync.parseAmount;

    // 1. AUTO-FILL WHEN CHECKING THE BOX
    $(document).on("change", ".check_link_doc", function () {
        const amountInput = $(this).closest("tr").find(".amount_input");
        const modalForm = $(this).closest("form");

        if ($(this).is(":checked")) {
            // Total to impute, signed like the amounts of the checked documents' type (see QontoSync.imputationTargetCents)
            const target = QontoSync.imputationTargetCents(modalForm) / 100;
            // Direction of the target: +1 when the documents paid are positive (invoices), -1 for a refund (credit notes)
            const dir = target < 0 ? -1 : 1;

            // Add the values already entered (positive or negative)
            let otherAllocated = 0;
            modalForm.find(".amount_input").not(amountInput).each(function () {
                if (!$(this).prop("disabled") && $(this).val() !== "") {
                    otherAllocated += getAmount($(this).val());
                }
            });

            // Remaining amount to allocate, counted in the direction of the target
            const available = (target - otherAllocated) * dir;

            // Remaining amount to pay (positive for invoice, negative for credit note)
            const remain = getAmount($(this).data("remain"));
            let toAllocate = 0;

            if (remain * dir > 0) {
                // A document in the direction of the target (an invoice, or a credit note for a refund):
                // allocate the maximum available without exceeding its remainder
                toAllocate = (available > 0) ? dir * Math.min(available, remain * dir) : 0;
            } else if (remain !== 0) {
                // A document in the other direction (a credit note against invoices, or the reverse): allocate it
                // systematically in full to "dig" the gap and increase the available amount for the other documents
                toAllocate = remain;
            }

            if (toAllocate !== 0) {
                amountInput.val(toAllocate.toFixed(2));
            } else {
                amountInput.val("");
            }
        }
    });

    // 2. LIVE CONTROL DURING ENTRY (UX)
    $(document).on("input", ".amount_input", function () {
        const checkbox = $(this).closest("tr").find(".check_link_doc");
        if (!checkbox.is(":checked")) return;

        let rawVal = $(this).val();
        const remain = getAmount(checkbox.data("remain"));

        // --- LIVE UX FEATURE: FORCING SIGNS DIRECTLY ---
        if (remain < 0 && rawVal !== "" && rawVal !== "-" && !rawVal.startsWith("-")) {
            // If it's a credit note and he types a number without the minus, add it
            rawVal = "-" + rawVal;
            $(this).val(rawVal);
        } else if (remain > 0 && rawVal.startsWith("-")) {
            // If it's an invoice and he types a minus, remove it
            rawVal = rawVal.replace("-", "");
            $(this).val(rawVal);
        }
        // ----------------------------------------------------

        // Let the user type a minus alone or clear the box without blocking it
        if (rawVal === "" || rawVal === "-") return;

        let val = getAmount(rawVal);

        // Mathematical limitation of boundaries
        if (remain > 0) {
            // Entry on an invoice: Only negative numbers are forbidden
            if (val < 0) val = 0;
        } else if (remain < 0) {
            // Entry on a credit note: Force in negative, without blocking the quantity
            if (val > 0) val = -val;
        }

        // Reformat completely (which breaks decimal entry) only if the user has entered an amount outside the limits
        if (getAmount(rawVal) !== val) {
            $(this).val(val.toFixed(2));
        }
    });

    // 3. CLEAN FORMATTING WHEN LEAVING THE FIELD
    $(document).on("change", ".amount_input", function () {
        const rawVal = $(this).val();
        // When the user clicks elsewhere, ensure cents are displayed (e.g.: -50.00)
        if (rawVal !== "" && rawVal !== "-") {
            $(this).val(getAmount(rawVal).toFixed(2));
        }
    });

    // 4. LIVE IMPUTATION SUMMARY (sticky footer of the advanced modal)
    // Bound after 1. to 3., so it reads the amounts once auto-filled or reformatted
    $(document).on("change", ".check_link_doc", function () {
        QontoSync.updateImputationSummary($(this).closest("form"));
    });
    $(document).on("input change", ".amount_input", function () {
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

// Total to impute on the checked documents, in cents, as QontoUpdater::imputationMatches() checks it: the signed
// transaction amount times the sign of the documents' type. A debit of 100 pays supplier invoices for +100 (sign -1),
// but refunds customer credit notes for -100 (sign +1); a credit of 100 pays customer invoices for +100, but a
// supplier refund is -100. With none checked, the absolute amount (the usual case of paid invoices).
QontoSync.imputationTargetCents = function (form) {
    const signedCents = QontoSync.trxSignedCents(form);
    const sign = QontoSync.checkedDocSign(form);
    return sign ? signedCents * sign : Math.abs(signedCents);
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
    $(form).find(".check_link_doc:checked").each(function () {
        const val = $(this).closest("tr").find(".amount_input").val();
        typedCents += Math.round(QontoSync.parseAmount(val) * 100);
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