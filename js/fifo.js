/*
 * QontoSync dolibarr module 
 * @file       js/fifo.js
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

// Reads an amount typed in the advanced modal, whatever the user's habits: "1 234,56", "1.234,56", "1,234.56", "1'234.56", "12,5 €"...
// Also used by reconciliation.js to send the amounts as read here, so PHP gets the same numbers as the totals shown.
// - Everything but digits, ".", "," and "-" is ignored (spaces, apostrophes, currency).
// - With both "." and ",", the last one is the decimal separator.
// - A repeated separator ("1.234.567"), or a single one followed by exactly 3 digits after a 1 to 3 digit integer part
//   not starting with 0 ("1.234", "12,345"), separates thousands: an amount has 2 decimals at most.
// - Otherwise it is the decimal separator ("12,5", "0,285").
// A number (e.g. a remaining amount read by jQuery .data()) is returned as is: these rules are for typed text only.
window.qontosyncParseAmount = function (val) {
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

    const getAmount = window.qontosyncParseAmount;

    // 1. AUTO-FILL WHEN CHECKING THE BOX
    $(document).on("change", ".check_link_doc", function () {
        const amountInput = $(this).closest("tr").find(".amount_input");
        const modalForm = $(this).closest("form");

        if ($(this).is(":checked")) {
            // The transaction amount is always absolute in HTML
            // Machine-formatted by PHP ("1234.5"), not typed: read as is
            const totalBank = parseFloat($("#qonto_trx_amount").val()) || 0;

            // Add the values already entered (positive or negative)
            let otherAllocated = 0;
            modalForm.find(".amount_input").not(amountInput).each(function () {
                if (!$(this).prop("disabled") && $(this).val() !== "") {
                    otherAllocated += getAmount($(this).val());
                }
            });

            // Remaining amount to allocate
            const available = totalBank - otherAllocated;

            // Remaining amount to pay (positive for invoice, negative for credit note)
            const remain = getAmount($(this).data("remain"));
            let toAllocate = 0;

            if (remain > 0) {
                // It's an invoice, allocate the maximum available without exceeding the remainder
                toAllocate = (available > 0) ? Math.min(available, remain) : 0;
            } else if (remain < 0) {
                // It's a credit note (negative), allocate it systematically in full 
                // to "dig" the gap and increase the available amount for other invoices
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

});