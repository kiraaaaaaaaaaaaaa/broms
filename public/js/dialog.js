/*
 * BROMS dialogs and toasts (loaded on every page by layouts/app; styles in
 * public/css/dialog.css). Self-hosted, vanilla, built on <dialog>.
 *
 * API
 *   BroDialog.confirm({ title, text, details, tone, confirmText, cancelText, typeToConfirm })
 *       -> Promise<boolean>
 *   BroDialog.alert({ title, text, details, tone, confirmText }) -> Promise<void>
 *   BroDialog.toast(message, tone)      tone: success | info | warning | error
 *
 *   tone: warning | danger | info | success | question (default question)
 *
 * Declarative (no script needed on the page):
 *   <form data-confirm ...>                 asks before the form submits
 *   <button type="submit" data-confirm ...> asks before that button submits
 *                                           (formaction buttons included)
 *   <a href="…" data-confirm ...>           asks before following the link
 *   <button type="button" data-confirm ...> asks before its click goes on
 *
 *   data-confirm="Text"         the message (or use data-confirm-text)
 *   data-confirm-title          heading (default "Are you sure?")
 *   data-confirm-text           plain-language message
 *   data-confirm-tone           danger | warning | info | success | question
 *   data-confirm-button         confirm button text (default "Yes, continue")
 *   data-confirm-cancel         cancel button text (default "Cancel")
 *   data-confirm-type="RESET"   the person must type this word first
 *   data-confirm-details        JSON array of short lines shown as a list
 *
 * Text is always set with textContent, never as HTML. After a confirmed
 * submit the button shows a spinner and further submits are blocked, so a
 * double click cannot send the form twice. Without JavaScript (or without
 * <dialog> support) forms and links work as before; the server still checks
 * every permission.
 *
 * Flash messages (<x-flash>) are also shown as toasts. Those toasts are
 * hidden from screen readers, which already hear the inline message.
 */
(function () {
    'use strict';

    if (window.BroDialog) return;

    var TONES = {
        danger: 'fa-triangle-exclamation',
        warning: 'fa-circle-exclamation',
        info: 'fa-circle-info',
        success: 'fa-circle-check',
        question: 'fa-circle-question',
        error: 'fa-circle-xmark'
    };

    var supported = typeof window.HTMLDialogElement === 'function';
    var counter = 0;

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = String(text);
        return node;
    }

    function icon(tone) {
        var i = el('i', 'fa-solid fa-fw ' + (TONES[tone] || TONES.question));
        i.setAttribute('aria-hidden', 'true');
        return i;
    }

    function normaliseTone(tone) {
        return Object.prototype.hasOwnProperty.call(TONES, tone) && tone !== 'error' ? tone : 'question';
    }

    /* ---------------- Modal dialog ---------------- */

    function open(options, withCancel) {
        options = options || {};
        var tone = normaliseTone(options.tone);
        var opener = document.activeElement;
        var id = 'bro-dialog-' + (++counter);

        return new Promise(function (resolve) {
            if (!supported) {
                // Very old browsers: fall back to the native prompt.
                var message = [options.title, options.text].filter(Boolean).join('\n\n');
                if (!withCancel) {
                    window.alert(message);
                    resolve(true);
                    return;
                }
                if (options.typeToConfirm) {
                    resolve(window.prompt(message + '\n\nType ' + options.typeToConfirm + ' to confirm.') === options.typeToConfirm);
                    return;
                }
                resolve(window.confirm(message));
                return;
            }

            var dialog = el('dialog', 'bro-dialog bro-dialog--' + tone);
            dialog.setAttribute('aria-labelledby', id + '-title');
            dialog.setAttribute('aria-describedby', id + '-text');
            if (withCancel) dialog.setAttribute('role', 'alertdialog');

            var body = el('div', 'bro-dialog__body');
            var badge = el('div', 'bro-dialog__icon');
            badge.appendChild(icon(tone));
            body.appendChild(badge);

            var title = el('h2', 'bro-dialog__title', options.title || (withCancel ? 'Are you sure?' : 'Notice'));
            title.id = id + '-title';
            body.appendChild(title);

            var text = el('p', 'bro-dialog__text', options.text || '');
            text.id = id + '-text';
            if (!options.text) text.hidden = true;
            body.appendChild(text);

            if (Array.isArray(options.details) && options.details.length) {
                var list = el('ul', 'bro-dialog__details');
                options.details.forEach(function (line) {
                    list.appendChild(el('li', null, line));
                });
                body.appendChild(list);
            }

            var typed = null;
            if (withCancel && options.typeToConfirm) {
                var field = el('div', 'bro-dialog__type');
                var label = el('label', null, 'To confirm, type ' + options.typeToConfirm + ' below');
                label.setAttribute('for', id + '-type');
                typed = el('input');
                typed.type = 'text';
                typed.id = id + '-type';
                typed.autocomplete = 'off';
                typed.spellcheck = false;
                typed.setAttribute('autocapitalize', 'characters');
                field.appendChild(label);
                field.appendChild(typed);
                body.appendChild(field);
            }

            var footer = el('div', 'bro-dialog__footer');
            var cancel = null;
            if (withCancel) {
                cancel = el('button', 'btn btn--secondary', options.cancelText || 'Cancel');
                cancel.type = 'button';
                footer.appendChild(cancel);
            }
            var confirmClass = tone === 'danger' ? 'btn btn--danger-solid' : 'btn btn--primary';
            var ok = el('button', confirmClass + ' bro-dialog__confirm', options.confirmText || (withCancel ? 'Yes, continue' : 'OK'));
            ok.type = 'button';
            footer.appendChild(ok);

            dialog.appendChild(body);
            dialog.appendChild(footer);
            document.body.appendChild(dialog);

            var done = false;
            function finish(result) {
                if (done) return;
                done = true;
                if (dialog.open) dialog.close();
                dialog.remove();
                if (opener && typeof opener.focus === 'function' && document.contains(opener)) {
                    opener.focus();
                }
                resolve(result);
            }

            if (typed) {
                ok.disabled = true;
                typed.addEventListener('input', function () {
                    ok.disabled = typed.value.trim() !== options.typeToConfirm;
                });
                typed.addEventListener('keydown', function (event) {
                    if (event.key === 'Enter') {
                        event.preventDefault();
                        if (!ok.disabled) finish(true);
                    }
                });
            }

            ok.addEventListener('click', function () { finish(true); });
            if (cancel) cancel.addEventListener('click', function () { finish(false); });

            // Esc (the dialog's cancel event) and a click on the backdrop cancel.
            dialog.addEventListener('cancel', function (event) {
                event.preventDefault();
                finish(withCancel ? false : true);
            });
            dialog.addEventListener('click', function (event) {
                if (event.target === dialog) finish(withCancel ? false : true);
            });

            dialog.showModal();

            // Destructive: start on Cancel, so Enter does not delete by accident.
            if (typed) {
                typed.focus();
            } else if (cancel && tone === 'danger') {
                cancel.focus();
            } else {
                ok.focus();
            }
        });
    }

    function confirmDialog(options) {
        return open(options, true);
    }

    function alertDialog(options) {
        return open(options, false).then(function () {});
    }

    /* ---------------- Toasts ---------------- */

    var stack = null;
    var announcer = null;

    function toastStack() {
        if (!stack) {
            stack = el('div', 'bro-toasts');
            document.body.appendChild(stack);
        }
        return stack;
    }

    // One persistent live region: text put into it is read out once.
    function announce(message) {
        if (!announcer) {
            announcer = el('div', 'visually-hidden');
            announcer.setAttribute('role', 'status');
            announcer.setAttribute('aria-live', 'polite');
            document.body.appendChild(announcer);
        }
        announcer.textContent = '';
        window.setTimeout(function () { announcer.textContent = message; }, 50);
    }

    function toast(message, tone, options) {
        options = options || {};
        if (!message) return null;
        tone = ['success', 'info', 'warning', 'error'].indexOf(tone) !== -1 ? tone : 'info';

        // quiet: a copy of a message screen readers already get (flash).
        var quiet = !!options.quiet;
        var box = toastStack();
        if (!quiet) announce(message);
        var item = el('div', 'bro-toast bro-toast--' + tone);
        if (quiet) item.setAttribute('aria-hidden', 'true');
        var ico = el('span', 'bro-toast__icon');
        ico.appendChild(icon(tone === 'error' ? 'error' : tone));
        item.appendChild(ico);
        item.appendChild(el('p', 'bro-toast__text', message));

        var close = el('button', 'bro-toast__close');
        close.type = 'button';
        close.setAttribute('aria-label', 'Dismiss');
        if (quiet) close.tabIndex = -1;
        var x = el('i', 'fa-solid fa-xmark fa-fw');
        x.setAttribute('aria-hidden', 'true');
        close.appendChild(x);
        item.appendChild(close);

        box.appendChild(item);

        var timer = null;
        var delay = tone === 'error' || tone === 'warning' ? 9000 : 5000;
        function remove() {
            window.clearTimeout(timer);
            item.classList.add('is-leaving');
            window.setTimeout(function () { item.remove(); }, 200);
        }
        function start() { timer = window.setTimeout(remove, delay); }
        function stop() { window.clearTimeout(timer); }

        close.addEventListener('click', remove);
        item.addEventListener('mouseenter', stop);
        item.addEventListener('mouseleave', start);
        item.addEventListener('focusin', stop);
        item.addEventListener('focusout', start);
        start();

        return item;
    }

    /* ---------------- Declarative data-confirm ---------------- */

    function optionsFrom(node) {
        var attr = function (name) {
            var value = node.getAttribute(name);
            return value === null || value.trim() === '' ? null : value.trim();
        };
        var details = null;
        var raw = attr('data-confirm-details');
        if (raw) {
            try {
                var parsed = JSON.parse(raw);
                if (Array.isArray(parsed)) details = parsed.map(String);
            } catch (e) { details = [raw]; }
        }
        return {
            title: attr('data-confirm-title'),
            text: attr('data-confirm-text') || attr('data-confirm'),
            tone: attr('data-confirm-tone') || 'question',
            confirmText: attr('data-confirm-button'),
            cancelText: attr('data-confirm-cancel'),
            typeToConfirm: attr('data-confirm-type'),
            details: details
        };
    }

    function busy(button) {
        if (!button || button.classList.contains('is-busy')) return;
        button.classList.add('is-busy');
        button.setAttribute('aria-disabled', 'true');
        var spin = el('i', 'fa-solid fa-spinner fa-spin-pulse fa-fw bro-busy-icon');
        spin.setAttribute('aria-hidden', 'true');
        button.insertBefore(spin, button.firstChild);
    }

    function idle(button) {
        if (!button) return;
        button.classList.remove('is-busy');
        button.removeAttribute('aria-disabled');
        var spin = button.querySelector('.bro-busy-icon');
        if (spin) spin.remove();
    }

    function submitForm(form, submitter) {
        form.setAttribute('data-confirmed', '');
        if (form.requestSubmit) {
            if (submitter && submitter.form === form) {
                form.requestSubmit(submitter);
            } else {
                form.requestSubmit();
            }
            return;
        }
        // Older browsers: carry the submitter's name/value by hand.
        if (submitter && submitter.name) {
            var hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = submitter.name;
            hidden.value = submitter.value;
            form.appendChild(hidden);
        }
        if (submitter && submitter.getAttribute('formaction')) {
            form.action = submitter.getAttribute('formaction');
        }
        form.submit();
    }

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement)) return;

        // A confirmed (or plain) form already on its way: block repeats.
        if (form.hasAttribute('data-submitting')) {
            event.preventDefault();
            return;
        }

        var submitter = event.submitter || null;
        var source = submitter && submitter.hasAttribute('data-confirm')
            ? submitter
            : (form.hasAttribute('data-confirm') ? form : null);

        if (source && !form.hasAttribute('data-confirmed')) {
            event.preventDefault();
            event.stopImmediatePropagation();
            confirmDialog(optionsFrom(source)).then(function (yes) {
                if (yes) submitForm(form, submitter);
            });
            return;
        }

        if (source) {
            // Confirmed: let it through once, show progress, stop repeats.
            var button = submitter || form.querySelector('[type="submit"]');
            form.removeAttribute('data-confirmed');
            form.setAttribute('data-submitting', '');
            busy(button);

            // A page script that sends the form itself (fetch) cancels the
            // native submit: then the form must stay usable.
            window.setTimeout(function () {
                if (event.defaultPrevented) {
                    form.removeAttribute('data-submitting');
                    idle(button);
                }
            }, 0);

            // Sent to another tab or window: this page stays, so it must
            // become usable again once the request has gone out.
            var target = (submitter && submitter.getAttribute('formtarget')) || form.getAttribute('target') || '';
            if (target && target !== '_self') {
                window.setTimeout(function () {
                    form.removeAttribute('data-submitting');
                    idle(button);
                }, 1500);
            }
        }
    }, true);

    // Leaving with Back keeps the page in the bfcache: clear the busy state.
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) return;
        document.querySelectorAll('form[data-submitting]').forEach(function (form) {
            form.removeAttribute('data-submitting');
        });
        document.querySelectorAll('.is-busy').forEach(idle);
    });

    document.addEventListener('click', function (event) {
        var target = event.target instanceof Element ? event.target.closest('a[data-confirm], button[data-confirm]') : null;
        if (!target) return;

        // Submit buttons are handled by the submit listener (so Enter works too).
        if (target.tagName === 'BUTTON' && target.form && (target.type || 'submit') === 'submit') return;

        if (target.hasAttribute('data-confirm-passed')) {
            target.removeAttribute('data-confirm-passed');
            return;
        }

        if (target.tagName === 'A' && (event.ctrlKey || event.metaKey || event.shiftKey || event.button === 1)) return;

        event.preventDefault();
        event.stopImmediatePropagation();

        confirmDialog(optionsFrom(target)).then(function (yes) {
            if (!yes) return;
            if (target.tagName === 'A') {
                if (target.target && target.target !== '_self') {
                    window.open(target.href, target.target, 'noopener');
                } else {
                    window.location.assign(target.href);
                }
                return;
            }
            target.setAttribute('data-confirm-passed', '');
            target.click();
        });
    }, true);

    /* ---------------- Flash messages as toasts ---------------- */

    function flashToToasts() {
        document.querySelectorAll('[data-x-flash] [data-toast]:not([data-toasted])').forEach(function (flash) {
            flash.setAttribute('data-toasted', '');
            var body = flash.querySelector('.x-flash__body');
            var read = function () {
                return ((body ? body.textContent : '') || '').replace(/\s+/g, ' ').trim();
            };
            // Normally runs before <x-flash> blanks its text for the
            // screen-reader re-announce (deferred scripts run before
            // DOMContentLoaded); if it was blanked already, wait for the
            // text to come back (100 ms).
            var text = read();
            if (text) {
                toast(text, flash.getAttribute('data-toast'), { quiet: true });
            } else {
                window.setTimeout(function () {
                    var later = read();
                    if (later) toast(later, flash.getAttribute('data-toast'), { quiet: true });
                }, 250);
            }
        });
    }

    window.BroDialog = {
        confirm: confirmDialog,
        alert: alertDialog,
        toast: function (message, tone) { return toast(message, tone, {}); }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', flashToToasts);
    } else {
        flashToToasts();
    }
})();
