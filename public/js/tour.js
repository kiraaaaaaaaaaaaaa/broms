/*
 * BROMS quick tour (loaded by layouts/app for signed-in users; styles in
 * public/css/tour.css). Self-hosted, vanilla, built on <dialog>.
 *
 * Steps come from <script type="application/json" id="tourConfig">
 * (App\Support\TourSteps):
 *   { autoStart, completeUrl, guideUrl,
 *     steps: [{ id, title, text, targets: [selector…], media: all|desktop|mobile }] }
 *
 * Pages add steps with markup; they run, in page order, after the
 * "page-header" step:
 *   <div data-tour-step data-tour-title="Your tabs" data-tour-text="…">
 *
 * Behaviour
 *   - A dimmed page with a spotlight on the step's target, and a popover with
 *     "Step 3 of 9", Back / Next (Done on the last step) and Skip tour.
 *   - Steps whose target is hidden (e.g. the sidebar on phones) are skipped;
 *     a step without targets is a centred message.
 *   - Keyboard: the popover is a modal <dialog>, so Tab stays inside it; Esc
 *     skips the tour; arrow keys move between steps. Focus returns to where it
 *     was when the tour ends.
 *   - Finishing or skipping marks the tour as done for the account
 *     (POST completeUrl), so it starts by itself only once.
 *   - Starts by itself when autoStart is true; any [data-tour-start] link or
 *     button starts it on demand (e.g. "Take the tour" in the account menu).
 *   - Honours prefers-reduced-motion (no smooth scrolling or animation).
 *
 * Text is set with textContent only.
 */
(function () {
    'use strict';

    if (window.BroTour) return;

    var configNode = document.getElementById('tourConfig');
    if (!configNode) return;

    var config;
    try {
        config = JSON.parse(configNode.textContent || '{}');
    } catch (e) {
        return;
    }

    var supported = typeof window.HTMLDialogElement === 'function';
    var mobileQuery = window.matchMedia('(max-width: 900px)');
    var reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    var GAP = 12;

    var state = null; // { steps, index, opener, dialog, spotlight, ... }

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = String(text);
        return node;
    }

    function icon(name) {
        var i = el('i', 'fa-solid fa-fw fa-' + name);
        i.setAttribute('aria-hidden', 'true');
        return i;
    }

    function isVisible(node) {
        if (!node || !node.getClientRects().length) return false;

        var style = window.getComputedStyle(node);
        if (style.visibility === 'hidden' || style.display === 'none') return false;

        var rect = node.getBoundingClientRect();
        if (rect.width < 1 || rect.height < 1) return false;

        // Off-canvas (the closed sidebar on phones is moved off screen).
        var docWidth = document.documentElement.clientWidth;
        if (rect.right <= 0 || rect.left >= docWidth) return false;

        return !node.closest('[hidden], [inert]');
    }

    function findTarget(step) {
        if (step.element) return isVisible(step.element) ? step.element : null;

        for (var i = 0; i < (step.targets || []).length; i++) {
            var node = null;
            try {
                node = document.querySelector(step.targets[i]);
            } catch (e) {
                node = null;
            }
            if (isVisible(node)) return node;
        }

        return null;
    }

    /* ---------------- Steps ---------------- */

    function pageSteps() {
        return Array.prototype.map.call(document.querySelectorAll('[data-tour-step]'), function (node, i) {
            return {
                id: 'page-' + i,
                title: node.getAttribute('data-tour-title') || '',
                text: node.getAttribute('data-tour-text') || '',
                element: node,
                targets: [],
                media: 'all'
            };
        }).filter(function (step) { return step.title || step.text; });
    }

    function buildSteps() {
        var mobile = mobileQuery.matches;
        var extra = pageSteps();
        var list = [];

        (config.steps || []).forEach(function (step) {
            if (step.media === 'desktop' && mobile) return;
            if (step.media === 'mobile' && !mobile) return;

            list.push(step);

            if (step.id === 'page-header') {
                list = list.concat(extra);
                extra = [];
            }
        });

        // No page-header step: page steps go before the last ("done") step.
        if (extra.length) {
            list = list.slice(0, -1).concat(extra, list.slice(-1));
        }

        // Keep messages without a target and steps whose target is shown.
        return list.filter(function (step) {
            var hasTargets = step.element || (step.targets && step.targets.length);
            return !hasTargets || findTarget(step);
        });
    }

    /* ---------------- UI ---------------- */

    function buildUi() {
        var dialog = el('dialog', 'tour-popover');
        dialog.setAttribute('aria-labelledby', 'tourTitle');
        dialog.setAttribute('aria-describedby', 'tourCounter tourText');

        var counter = el('p', 'tour-popover__counter');
        counter.id = 'tourCounter';

        var title = el('h2', 'tour-popover__title');
        title.id = 'tourTitle';

        var text = el('p', 'tour-popover__text');
        text.id = 'tourText';

        var guide = null;
        if (config.guideUrl) {
            guide = el('a', 'tour-popover__guide');
            guide.href = config.guideUrl;
            guide.appendChild(icon('book-open'));
            guide.appendChild(el('span', null, "Open the User's Guide"));
            guide.hidden = true;
        }

        var actions = el('div', 'tour-popover__actions');
        var skip = el('button', 'btn btn--ghost tour-popover__skip', 'Skip tour');
        skip.type = 'button';

        var nav = el('div', 'tour-popover__nav');
        var back = el('button', 'btn btn--secondary', null);
        back.type = 'button';
        back.appendChild(icon('arrow-left'));
        back.appendChild(el('span', null, 'Back'));

        var next = el('button', 'btn btn--primary', null);
        next.type = 'button';
        var nextLabel = el('span', null, 'Next');
        var nextIcon = icon('arrow-right');
        next.appendChild(nextLabel);
        next.appendChild(nextIcon);

        nav.appendChild(back);
        nav.appendChild(next);
        actions.appendChild(skip);
        actions.appendChild(nav);

        dialog.appendChild(counter);
        dialog.appendChild(title);
        dialog.appendChild(text);
        if (guide) dialog.appendChild(guide);
        dialog.appendChild(actions);

        var spotlight = el('div', 'tour-spotlight');
        spotlight.setAttribute('aria-hidden', 'true');

        document.body.appendChild(spotlight);
        document.body.appendChild(dialog);

        skip.addEventListener('click', function () { finish(); });
        back.addEventListener('click', function () { go(-1); });
        next.addEventListener('click', function () {
            if (state.index >= state.steps.length - 1) {
                finish();
            } else {
                go(1);
            }
        });

        // Esc: skip the tour (the dialog's own cancel).
        dialog.addEventListener('cancel', function (event) {
            event.preventDefault();
            finish();
        });

        dialog.addEventListener('keydown', function (event) {
            if (event.target && /^(INPUT|TEXTAREA|SELECT)$/.test(event.target.tagName)) return;

            if (event.key === 'ArrowRight' && state.index < state.steps.length - 1) {
                event.preventDefault();
                go(1);
            } else if (event.key === 'ArrowLeft' && state.index > 0) {
                event.preventDefault();
                go(-1);
            }
        });

        return {
            dialog: dialog, spotlight: spotlight, counter: counter, title: title, text: text,
            guide: guide, skip: skip, back: back, next: next, nextLabel: nextLabel, nextIcon: nextIcon
        };
    }

    function placeSpotlight(target) {
        var spot = state.ui.spotlight;

        if (!target) {
            spot.classList.add('tour-spotlight--none');
            spot.style.cssText = '';
            return null;
        }

        var rect = target.getBoundingClientRect();
        var pad = 6;
        var vw = document.documentElement.clientWidth;
        var vh = window.innerHeight;
        var left = Math.max(2, rect.left - pad);
        var top = Math.max(2, rect.top - pad);
        var right = Math.min(vw - 2, rect.right + pad);
        var bottom = Math.min(vh - 2, rect.bottom + pad);

        spot.classList.remove('tour-spotlight--none');
        spot.style.left = left + 'px';
        spot.style.top = top + 'px';
        spot.style.width = Math.max(0, right - left) + 'px';
        spot.style.height = Math.max(0, bottom - top) + 'px';

        return { left: left, top: top, right: right, bottom: bottom, width: right - left, height: bottom - top };
    }

    function placePopover(box) {
        var dialog = state.ui.dialog;
        var vw = document.documentElement.clientWidth;
        var vh = window.innerHeight;

        dialog.classList.remove('tour-popover--center', 'tour-popover--dock-top', 'tour-popover--dock-bottom');
        dialog.style.left = '';
        dialog.style.top = '';

        if (!box) {
            dialog.classList.add('tour-popover--center');
            return;
        }

        // Phones: dock to the bottom, or to the top when the target is low.
        if (vw <= 600) {
            dialog.classList.add(box.top + box.height / 2 > vh / 2 ? 'tour-popover--dock-top' : 'tour-popover--dock-bottom');
            return;
        }

        var width = dialog.offsetWidth;
        var height = dialog.offsetHeight;
        var left;
        var top;

        if (box.right + GAP + width <= vw - GAP) {
            // Right of the target (sidebar links).
            left = box.right + GAP;
            top = box.top + box.height / 2 - height / 2;
        } else if (box.bottom + GAP + height <= vh - GAP) {
            // Below (topbar controls, page header).
            top = box.bottom + GAP;
            left = box.left + box.width / 2 - width / 2;
        } else if (box.top - GAP - height >= GAP) {
            top = box.top - GAP - height;
            left = box.left + box.width / 2 - width / 2;
        } else if (box.left - GAP - width >= GAP) {
            left = box.left - GAP - width;
            top = box.top + box.height / 2 - height / 2;
        } else {
            dialog.classList.add('tour-popover--center');
            return;
        }

        left = Math.min(Math.max(GAP, left), vw - width - GAP);
        top = Math.min(Math.max(GAP, top), vh - height - GAP);

        dialog.style.left = Math.round(left) + 'px';
        dialog.style.top = Math.round(top) + 'px';
    }

    function layout() {
        if (!state) return;

        var step = state.steps[state.index];
        var target = findTarget(step);
        placePopover(placeSpotlight(target));
    }

    var layoutQueued = false;
    function queueLayout() {
        if (layoutQueued) return;
        layoutQueued = true;
        window.requestAnimationFrame(function () {
            layoutQueued = false;
            layout();
        });
    }

    function render() {
        var ui = state.ui;
        var step = state.steps[state.index];
        var last = state.index === state.steps.length - 1;
        var target = findTarget(step);

        ui.counter.textContent = 'Step ' + (state.index + 1) + ' of ' + state.steps.length;
        ui.title.textContent = step.title || '';
        ui.text.textContent = step.text || '';
        ui.back.hidden = state.index === 0;
        ui.skip.hidden = last;
        ui.nextLabel.textContent = last ? 'Done' : 'Next';
        ui.nextIcon.className = 'fa-solid fa-fw ' + (last ? 'fa-check' : 'fa-arrow-right');
        if (ui.guide) ui.guide.hidden = !last;

        if (target) {
            target.scrollIntoView({
                block: 'nearest',
                inline: 'nearest',
                behavior: reducedMotion.matches ? 'auto' : 'smooth'
            });
        }

        layout();
        // Again once a smooth scroll has settled.
        window.setTimeout(layout, reducedMotion.matches ? 0 : 350);

        ui.next.focus();
    }

    function go(delta) {
        if (!state) return;

        var index = state.index + delta;

        // Skip steps whose target disappeared since the tour started.
        while (index >= 0 && index < state.steps.length) {
            var step = state.steps[index];
            var hasTargets = step.element || (step.targets && step.targets.length);
            if (!hasTargets || findTarget(step)) break;
            index += delta;
        }

        if (index < 0 || index >= state.steps.length) {
            if (delta > 0) finish();
            return;
        }

        state.index = index;
        render();
    }

    /* ---------------- Start / finish ---------------- */

    function closeMenus() {
        // The layout closes an open topbar menu on Esc.
        var open = document.querySelector('[data-menu-panel]:not([hidden])');
        if (open) {
            document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        }
    }

    function start() {
        if (state || !supported) return false;
        if (document.querySelector('dialog[open]')) return false;

        closeMenus();

        var steps = buildSteps();
        if (!steps.length) return false;

        state = { steps: steps, index: 0, opener: document.activeElement };
        state.ui = buildUi();

        document.documentElement.classList.add('tour-active');
        window.addEventListener('resize', queueLayout);
        window.addEventListener('scroll', queueLayout, true);

        state.ui.dialog.showModal();
        render();

        return true;
    }

    function markDone() {
        if (!config.completeUrl || !window.fetch) return;

        var token = document.querySelector('meta[name="csrf-token"]');

        window.fetch(config.completeUrl, {
            method: 'POST',
            credentials: 'same-origin',
            keepalive: true,
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': token ? token.getAttribute('content') : ''
            }
        }).catch(function () { /* the tour may start again next time */ });
    }

    function dropTourParam() {
        if (!window.history.replaceState || !window.URL) return;

        try {
            var url = new URL(window.location.href);
            if (url.searchParams.get('tour') === null) return;
            url.searchParams.delete('tour');
            window.history.replaceState(window.history.state, '', url.pathname + url.search + url.hash);
        } catch (e) { /* keep the address as it is */ }
    }

    function finish() {
        if (!state) return;

        var ui = state.ui;
        var opener = state.opener;

        window.removeEventListener('resize', queueLayout);
        window.removeEventListener('scroll', queueLayout, true);

        if (ui.dialog.open) ui.dialog.close();
        ui.dialog.remove();
        ui.spotlight.remove();
        document.documentElement.classList.remove('tour-active');

        state = null;
        config.autoStart = false;

        markDone();
        dropTourParam();

        var focusTarget = opener && opener !== document.body && document.contains(opener) && isVisible(opener)
            ? opener
            : document.getElementById('mainContent');
        if (focusTarget) focusTarget.focus({ preventScroll: true });
    }

    /* ---------------- Wiring ---------------- */

    document.addEventListener('click', function (event) {
        var trigger = event.target.closest ? event.target.closest('[data-tour-start]') : null;
        if (!trigger) return;

        if (start()) event.preventDefault();
    });

    window.BroTour = { start: start, finish: finish };

    function autoStart() {
        if (!config.autoStart) return;
        // Let the page settle (fonts, dropdown enhancement) first.
        window.setTimeout(start, 400);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', autoStart);
    } else {
        autoStart();
    }
})();
