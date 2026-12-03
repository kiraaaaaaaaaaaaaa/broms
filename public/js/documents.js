/* BROMS document tracking: register-form field toggles and the
   routing-slip print button. Dialogs are <x-modal> and the delete step is
   <x-confirm>; both bring their own script. No dependencies. */
(function () {
    'use strict';

    // Routing slip: <button data-print>.
    document.addEventListener('click', function (event) {
        var printer = event.target.closest('[data-print]');
        if (printer) {
            window.print();
        }
    });

    // Register form: show From for Incoming, To for Outgoing. Hidden fields
    // are disabled so they are not submitted or validated.
    function bindClassification(select) {
        var form = select.form;
        if (!form) return;

        function sync() {
            form.querySelectorAll('[data-show-for]').forEach(function (field) {
                var show = field.getAttribute('data-show-for') === select.value;
                field.hidden = !show;
                field.querySelectorAll('input, select, textarea').forEach(function (input) {
                    input.disabled = !show;
                    if (input.name === 'sender' || input.name === 'recipient') {
                        input.required = show;
                    }
                });
            });
        }

        select.addEventListener('change', sync);
        sync();
    }

    function init() {
        document.querySelectorAll('[data-classification-select]').forEach(bindClassification);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
