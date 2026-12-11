/*
 * QontoSync dolibarr module
 * @file       js/reconciliation/advanced/rows.js
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

// Display of the document rows of the advanced modal, and nothing else: a click on a row checks it, a checked row
// gets the signed amount of its document and greys out the rows that cannot be paid with it, an unchecked row is
// emptied, typing an amount checks the row and emptying it unchecks it, leaving the field shows the amount with its
// cents, and the search field hides the rows that do not match.
// The amounts are read and totalled by advanced/imputation.js, told by a "change" on the amount field.
$(document).ready(function () {

    // Grey out the rows that cannot be paid with the checked ones (another type or third party, or any other row for
    // a one-to-one type), checkbox and amount field disabled so that they cannot be checked; release them all when
    // none is checked.
    function lockRows(modalForm) {
        const checkedBoxes = modalForm.find(".check_link_doc:checked");

        if (checkedBoxes.length === 0) {
            modalForm.find(".check_link_doc, .amount_input").prop("disabled", false);
            modalForm.find(".doc_row").removeClass("opacitymedium");
            return;
        }

        const firstChecked = checkedBoxes.first();
        const docType = firstChecked.data("doctype");
        const thirdParty = firstChecked.data("thirdparty");

        // Definition of strictly "1 to 1" document types: the types with 'single' => true in QontoUpdater::DOC_TYPES
        // (class/reconciliation/qontoupdater.class.php), whose update() refuses more than one document. Keep both in sync.
        const isStrictlyOneToOne = ['vat', 'social', 'salary', 'expense'].includes(docType);

        modalForm.find(".check_link_doc").not(":checked").each(function () {
            const row = $(this).closest("tr");
            const locked = isStrictlyOneToOne || $(this).data("doctype") !== docType || $(this).data("thirdparty") !== thirdParty;
            $(this).prop("disabled", locked);
            row.find(".amount_input").prop("disabled", locked);
            row.toggleClass("opacitymedium", locked);
        });
    }

    // Event delegation is required because the modal content is loaded via AJAX

    // Checked: the signed amount of the document (+ invoice, - credit note), unless an amount was typed, which
    // checked the row. Unchecked: emptied.
    // val() fires no event: "change" tells the listeners of the amount it has changed.
    $(document).on("change", ".check_link_doc", function () {
        const amountInput = $(this).closest("tr").find(".amount_input");

        if (!$(this).is(":checked")) {
            amountInput.val("").trigger("change");
        } else if (amountInput.val() === "") {
            // Machine-formatted by PHP ("-150.71"), not typed: read as is
            const remain = parseFloat($(this).attr("data-remain")) || 0;
            amountInput.val(remain.toFixed(2)).trigger("change");
        }

        lockRows($(this).closest("form"));
    });

    // Typing an amount checks the row, emptying the field unchecks it
    $(document).on("input", ".amount_input", function () {
        const checkbox = $(this).closest("tr").find(".check_link_doc");
        const filled = $(this).val() !== "";
        if (filled !== checkbox.is(":checked") && !checkbox.prop("disabled")) {
            checkbox.prop("checked", filled).trigger("change");
        }
    });

    // Leaving the field shows the amount typed with its cents (e.g. "-50,5" becomes -50.50); "change" again only
    // when the value has changed, so the listeners of the amount read it reformatted
    $(document).on("change", ".amount_input", function () {
        const rawVal = $(this).val();
        if (rawVal === "" || rawVal === "-") return;

        const formatted = QontoSync.parseAmount(rawVal).toFixed(2);
        if (formatted !== rawVal) {
            $(this).val(formatted).trigger("change");
        }
    });

    // Click anywhere on the line to check/uncheck
    $(document).on("click", ".doc_row", function (e) {
        // The event is ignored if the user clicked directly on the checkbox, in the input field or on the link of the document
        if ($(e.target).closest("input, a").length > 0) return;

        const checkbox = $(this).find(".check_link_doc");

        // If the line is not grayed out or disabled, a click on the checkbox is simulated
        if (!checkbox.prop("disabled")) {
            checkbox.prop("checked", !checkbox.prop("checked")).trigger("change");
        }
    });

    // Live Search
    $(document).on("keyup", "#advanced_search_input", function() {
        const value = $(this).val().toLowerCase().replace(/\./g, ',').replace(/\s+/g, '');
        const modalContainer = $(this).closest("#qontosync_advanced_wrapper");

        let visibleCount = 0;

        modalContainer.find(".doc_row").each(function() {
            const rowText = $(this).text().toLowerCase().replace(/\s+/g, '');

            if (rowText.indexOf(value) > -1) {
                $(this).show();
                visibleCount++;
            } else {
                $(this).hide();
            }
        });

        // No result
        if (visibleCount === 0 && value !== "") {
            modalContainer.find("#no_search_result_row").show();
        } else {
            modalContainer.find("#no_search_result_row").hide();
        }
    });

});
