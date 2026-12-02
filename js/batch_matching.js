/*
 * QontoSync dolibarr module 
 * @file       js/batch_matching.js
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

$(document).ready(function () {
    // PREVENT DUPLICATE SELECTION IN DROPDOWNS
    $(document).on('change', 'select[name^="target_val"]', function () {
        const allSelects = $('select[name^="target_val"]');
        const selectedValues = [];

        // Collect all selected values
        allSelects.each(function () {
            const val = $(this).val();
            if (val) {
                selectedValues.push(val);
            }
        });

        // Update the options of each dropdown
        allSelects.each(function () {
            const currentSelect = $(this);
            const currentVal = currentSelect.val();
            let hasChanged = false;

            currentSelect.find('option').each(function () {
                const optionVal = $(this).val();

                // Ignore empty options (placeholder)
                if (optionVal) {
                    // If the option is selected elsewhere, disable it
                    if (optionVal !== currentVal && selectedValues.includes(optionVal)) {
                        if (!$(this).prop('disabled')) {
                            $(this).prop('disabled', true);
                            hasChanged = true;
                        }
                    } else {
                        // Ensure it's active
                        if ($(this).prop('disabled')) {
                            $(this).prop('disabled', false);
                            hasChanged = true;
                        }
                    }
                }
            });

            // Refresh Select2 if options changed
            if (hasChanged && currentSelect.hasClass('select2-hidden-accessible')) {
                currentSelect.select2('destroy').select2({
                    width: 'resolve',
                    dropdownAutoWidth: false,
                    minimumResultsForSearch: 5
                });
            }
        });
    });
});