/*
 * QontoSync dolibarr module
 * @file       js/reconciliation/advanced/amounts.js
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

// Reading of the amounts typed in the advanced modal of the reconciliation page.
// Loaded before the other advanced/*.js files, after js/core.js (QontoSync).

// Reads an amount typed in the advanced modal, whatever the user's habits: "1 234,56", "1.234,56", "1,234.56", "1'234.56", "12,5 €"...
// Used by advanced/rows.js to show the amount typed with its cents, by advanced/imputation.js for the totals of the
// footer and by advanced/modal.js to send the amounts, so PHP gets the same numbers as the totals shown.
// - Everything but digits, ".", "," and "-" is ignored (spaces, apostrophes, currency).
// - With both "." and ",", the last one is the decimal separator.
// - A repeated separator ("1.234.567"), or a single one followed by exactly 3 digits after a 1 to 3 digit integer part
//   not starting with 0 ("1.234", "12,345"), separates thousands: an amount has 2 decimals at most.
// - Otherwise it is the decimal separator ("12,5", "0,285").
// - The amount is rounded to the cent, as toFixed() rounds ("0,015" is 0.01, "0,285" is 0.28): the only rounding of
//   the typed amounts, so the field, the footer and the amounts sent all use the same value, while typing too.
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
    const amount = Number((Number((intPart || '0') + '.' + (decPart || '0')) || 0).toFixed(2));
    return negative ? -amount : amount;
};

// Amounts typed on the checked documents of the advanced modal form, in the order of the rows: [{key, amount}], the
// amount read by QontoSync.parseAmount (0 for an empty field). A checked row without a document key is left out.
// The only reading of them, for the totals of the footer (advanced/imputation.js) and for the amounts sent
// (advanced/modal.js), so the server gets what the footer shows.
QontoSync.checkedAmounts = function (form) {
    return $(form).find(".check_link_doc:checked").map(function () {
        return { key: $(this).val(), amount: QontoSync.parseAmount($(this).closest("tr").find(".amount_input").val()) };
    }).get().filter((doc) => doc.key);
};
