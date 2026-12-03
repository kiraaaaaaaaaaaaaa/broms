/*
 * Settings > System settings > Numbering (system/partials/numbering).
 *
 * Live preview of each number format, a picker that inserts parts such as
 * {YYYY} at the cursor, and "Fill in the default". The rules mirror
 * App\Services\IdGenerator::validate() / render(); the server checks again
 * on save, so this is only a convenience. All text is set with
 * textContent (never innerHTML).
 */
(function () {
    'use strict';

    var TOKEN = /\{(PREFIX|YYYY|YY|MM|FY|DIV|SEQ(?::(\d+))?)\}/g;
    var ALLOWED = /^[A-Z0-9\-\/_.]*$/;
    var MAX_TEMPLATE = 40;
    var MAX_PREFIX = 10;

    function readValues() {
        var node = document.getElementById('numberingValues');
        try {
            return node ? JSON.parse(node.textContent) : {};
        } catch (e) {
            return {};
        }
    }

    function normalise(template) {
        return String(template || '').trim().toUpperCase().replace(/\{SEQ\}/g, '{SEQ:4}');
    }

    function pad(number, digits) {
        var text = String(number);
        while (text.length < digits) text = '0' + text;
        return text;
    }

    function render(template, prefix, values, seq) {
        return template.replace(TOKEN, function (whole, name, digits) {
            if (name === 'PREFIX') return prefix;
            if (name.indexOf('SEQ') === 0) return pad(seq, parseInt(digits || '4', 10));
            return values[name] || '';
        });
    }

    function longest(template, prefix) {
        return template.replace(TOKEN, function (whole, name, digits) {
            if (name === 'PREFIX') return prefix;
            if (name === 'YYYY' || name === 'FY') return '0000';
            if (name === 'YY' || name === 'MM') return '00';
            if (name === 'DIV') return 'XXXXXX';
            // One digit more than the set width: {SEQ:4} prints 10000 after 9999.
            return pad(0, parseInt(digits || '4', 10) + 1);
        }).length;
    }

    /** The first problem with the format, in plain language, or ''. */
    function problem(template, prefix, reset, max) {
        if (prefix.length > MAX_PREFIX) return 'The prefix can be at most ' + MAX_PREFIX + ' characters.';
        if (!ALLOWED.test(prefix)) return 'Use only letters A to Z, digits and - / _ . in the prefix (no spaces).';
        if (template === '') return 'Enter a number format.';
        if (template.length > MAX_TEMPLATE) return 'The format can be at most ' + MAX_TEMPLATE + ' characters.';

        var names = [];
        var seqDigitsOk = true;
        template.replace(TOKEN, function (whole, name, digits) {
            names.push(name.indexOf('SEQ') === 0 ? 'SEQ' : name);
            if (name.indexOf('SEQ') === 0) {
                var n = parseInt(digits || '4', 10);
                if (n < 3 || n > 6) seqDigitsOk = false;
            }
            return whole;
        });
        var literal = template.replace(TOKEN, '');

        if (literal.indexOf('{') !== -1 || literal.indexOf('}') !== -1) return 'The format has a part BROMS does not know. Use the buttons to add parts.';
        if (!ALLOWED.test(literal)) return 'Between the parts, use only letters A to Z, digits and - / _ . (no spaces).';
        if (names.indexOf('SEQ') === -1) return 'Add the running number {SEQ:4}, so every record gets its own number.';
        if (names.some(function (n, i) { return names.indexOf(n) !== i; })) return 'Use each part only once.';
        if (!seqDigitsOk) return 'The running number needs 3 to 6 digits, for example {SEQ:4}.';
        if (names.indexOf('PREFIX') !== -1 && prefix === '') return 'Enter a prefix, or take {PREFIX} out of the format.';

        var hasYear = names.indexOf('YYYY') !== -1 || names.indexOf('YY') !== -1 || names.indexOf('FY') !== -1;
        if (reset === 'yearly' && !hasYear) return 'To start again at 1 every year, add the year: {YYYY}, {YY} or {FY}.';
        if (reset === 'monthly' && (!hasYear || names.indexOf('MM') === -1)) return 'To start again at 1 every month, add the year and the month: {YYYY} and {MM}.';

        var length = longest(template, prefix);
        if (max && length > max) return 'Numbers in this format can be up to ' + length + ' characters long (with room for the running number to grow by one digit); at most ' + max + ' fit.';

        return '';
    }

    function insertAtCursor(input, text) {
        var start = typeof input.selectionStart === 'number' ? input.selectionStart : input.value.length;
        var end = typeof input.selectionEnd === 'number' ? input.selectionEnd : input.value.length;
        input.focus();
        if (typeof input.setRangeText === 'function') {
            input.setRangeText(text, start, end, 'end');
        } else {
            input.value = input.value.slice(0, start) + text + input.value.slice(end);
        }
        input.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function setup(form, values) {
        var prefixInput = form.querySelector('[data-numbering-prefix]');
        var templateInput = form.querySelector('[data-numbering-template]');
        var resetSelect = form.querySelector('[data-numbering-reset]');
        var label = form.querySelector('[data-numbering-preview-label]');
        var output = form.querySelector('[data-numbering-preview]');
        var problemNode = form.querySelector('[data-numbering-problem]');
        var picker = form.querySelector('[data-numbering-picker]');
        var defaultButton = form.querySelector('[data-numbering-default]');

        if (!prefixInput || !templateInput || !resetSelect || !output) return;

        var nextNumber = parseInt(form.getAttribute('data-next-number') || '1', 10) || 1;
        var max = parseInt(form.getAttribute('data-max') || '0', 10);
        var saved = {
            prefix: form.getAttribute('data-saved-prefix') || '',
            template: normalise(form.getAttribute('data-saved-template')),
            reset: form.getAttribute('data-saved-reset') || ''
        };

        function update() {
            var prefix = prefixInput.value.trim().toUpperCase();
            var template = normalise(templateInput.value);
            var reset = resetSelect.value;
            var issue = problem(template, prefix, reset, max);
            var unchanged = prefix === saved.prefix && template === saved.template && reset === saved.reset;

            if (issue) {
                label.textContent = 'Preview:';
                output.textContent = '—';
                problemNode.textContent = issue;
                problemNode.hidden = false;
                return;
            }

            problemNode.textContent = '';
            problemNode.hidden = true;
            label.textContent = unchanged ? 'Next number will be:' : 'New numbers will look like:';
            // A changed format may start a new counter; the running number
            // shown is the current one, as an example.
            output.textContent = render(template, prefix, values, nextNumber);
        }

        if (picker) {
            picker.hidden = false;
            picker.addEventListener('click', function (event) {
                var button = event.target.closest('[data-token]');
                if (!button) return;
                insertAtCursor(templateInput, button.getAttribute('data-token'));
            });
        }

        if (defaultButton) {
            defaultButton.hidden = false;
            defaultButton.addEventListener('click', function () {
                prefixInput.value = form.getAttribute('data-default-prefix') || '';
                templateInput.value = form.getAttribute('data-default-template') || '';
                resetSelect.value = form.getAttribute('data-default-reset') || 'yearly';
                update();
                templateInput.focus();
            });
        }

        prefixInput.addEventListener('input', update);
        templateInput.addEventListener('input', update);
        resetSelect.addEventListener('change', update);
        update();
    }

    function init() {
        var values = readValues();
        Array.prototype.forEach.call(document.querySelectorAll('[data-numbering-form]'), function (form) {
            setup(form, values);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
