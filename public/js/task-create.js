/*
 * BROMS task form (resources/views/tasks/create.blade.php).
 *
 *   - "What kind of task?": General hides the PAP and activity fields (the
 *     server clears them too); PAP-based makes the PAP required.
 *   - Activities follow the chosen PAP.
 *   - Choosing a task type shows its review workflow, step by step, with
 *     reviewer names and roles. A type without a workflow shows the
 *     "choose a workflow" box instead, and the chosen workflow is previewed.
 *   - "Refresh the list" reloads the workflows (tasks.workflow-options)
 *     after one was built in another tab.
 *
 * Data comes from <script type="application/json" id="taskFormData">.
 * Everything is drawn with textContent (never HTML strings). Without this
 * script every section stays visible and the server still validates.
 */
(function () {
    'use strict';

    function ready(fn) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn);
        } else {
            fn();
        }
    }

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null && text !== '') node.textContent = String(text);
        return node;
    }

    ready(function () {
        var form = document.getElementById('task-create-form');
        var dataNode = document.getElementById('taskFormData');
        if (!form || !dataNode) return;

        var data;
        try {
            data = JSON.parse(dataNode.textContent || '{}');
        } catch (e) {
            return;
        }

        var activitiesByPap = data.activitiesByPap || {};
        var typeWorkflowIds = data.typeWorkflowIds || {};
        var typeTitles = data.typeTitles || {};
        var workflows = data.workflows || {};
        var selectedActivityId = String(data.selectedActivityId || '');

        var papSection = form.querySelector('[data-kind-section="pap"]');
        var papSelect = document.getElementById('pap_id');
        var activitySelect = document.getElementById('pap_activity_id');
        var typeSelect = document.getElementById('task_type_id');
        var workflowSelect = document.getElementById('workflow_template_id');
        var preview = document.getElementById('task-workflow-preview');
        var chooseBox = form.querySelector('[data-workflow-choose]');
        var chooseIntro = form.querySelector('[data-choose-intro] span');
        var saveForType = form.querySelector('[data-save-for-type]');
        var typeTitleNode = form.querySelector('[data-type-title]');
        var builderLink = form.querySelector('[data-builder-link]');
        var refreshButton = form.querySelector('[data-refresh-workflows]');
        var refreshStatus = form.querySelector('[data-refresh-status]');

        /* ---------- Kind: General / PAP-based ---------- */

        function currentKind() {
            var checked = form.querySelector('input[name="kind"]:checked');
            return checked ? checked.value : 'pap';
        }

        function applyKind() {
            var isPap = currentKind() === 'pap';

            if (papSection) papSection.hidden = !isPap;

            // Hidden fields must not block the browser's required check, and
            // are not sent (the server clears them for General tasks anyway).
            if (papSelect) {
                papSelect.required = isPap;
                papSelect.disabled = !isPap;
            }
            if (activitySelect) activitySelect.disabled = !isPap;
        }

        form.querySelectorAll('input[name="kind"]').forEach(function (radio) {
            radio.addEventListener('change', applyKind);
        });

        /* ---------- Activities follow the PAP ---------- */

        function loadActivities() {
            if (!papSelect || !activitySelect) return;

            var activities = activitiesByPap[papSelect.value] || [];

            while (activitySelect.firstChild) activitySelect.removeChild(activitySelect.firstChild);

            var none = el('option', null, 'No activity (the whole PAP)');
            none.value = '';
            activitySelect.appendChild(none);

            activities.forEach(function (activity) {
                var option = el('option', null, activity.title);
                option.value = activity.id;
                option.selected = String(activity.id) === selectedActivityId;
                activitySelect.appendChild(option);
            });
        }

        if (papSelect) {
            papSelect.addEventListener('change', function () {
                selectedActivityId = '';
                loadActivities();
            });
        }

        /* ---------- Workflow preview ---------- */

        function renderPreview(workflow, caption) {
            if (!preview) return;

            var nameNode = preview.querySelector('[data-preview-name]');
            var list = preview.querySelector('[data-preview-steps]');

            while (list.firstChild) list.removeChild(list.firstChild);

            if (!workflow) {
                preview.hidden = true;
                nameNode.textContent = '';
                return;
            }

            nameNode.textContent = caption + workflow.name;

            (workflow.steps || []).forEach(function (step) {
                var item = el('li', 'wf-preview__step');
                var head = el('span', 'wf-preview__step-name', step.name);
                item.appendChild(head);
                item.appendChild(el('span', 'wf-preview__step-meta', step.action + ' · ' + step.rule));

                var reviewers = el('ul', 'wf-preview__reviewers');
                if (!step.reviewers || step.reviewers.length === 0) {
                    reviewers.appendChild(el('li', 'wf-preview__reviewer wf-preview__reviewer--none', 'No reviewer set'));
                } else {
                    step.reviewers.forEach(function (reviewer) {
                        var li = el('li', 'wf-preview__reviewer');
                        li.appendChild(el('span', null, reviewer.name));
                        li.appendChild(el('span', 'tag', reviewer.kind));
                        reviewers.appendChild(li);
                    });
                }
                item.appendChild(reviewers);
                list.appendChild(item);
            });

            preview.hidden = false;
        }

        function applyType() {
            var typeId = typeSelect ? typeSelect.value : '';
            var ownWorkflowId = typeId ? typeWorkflowIds[typeId] : null;
            var title = typeId ? (typeTitles[typeId] || '') : '';

            if (typeTitleNode) typeTitleNode.textContent = title || 'tasks of this type';

            if (builderLink) {
                var base = builderLink.getAttribute('data-builder-base');
                try {
                    var url = new URL(base, window.location.href);
                    if (typeId) url.searchParams.set('for_type', typeId);
                    builderLink.href = url.toString();
                } catch (e) { /* keep the server-rendered link */ }
            }

            if (!typeId) {
                // Nothing chosen yet: no preview, no chooser.
                if (chooseBox) chooseBox.hidden = true;
                if (workflowSelect) workflowSelect.disabled = true;
                renderPreview(null);
                return;
            }

            if (ownWorkflowId && workflows[ownWorkflowId]) {
                if (chooseBox) chooseBox.hidden = true;
                if (workflowSelect) workflowSelect.disabled = true;
                renderPreview(workflows[ownWorkflowId], 'This task type uses: ');
                return;
            }

            // The type has no workflow: choose one.
            if (chooseBox) chooseBox.hidden = false;
            if (workflowSelect) {
                workflowSelect.disabled = false;
                workflowSelect.required = true;
            }
            if (chooseIntro) {
                chooseIntro.textContent = (title || 'This task type') + ' has no review workflow yet. Choose an existing workflow'
                    + (builderLink ? ', or create a custom one.' : '.');
            }
            applyChosenWorkflow();
        }

        function applyChosenWorkflow() {
            var id = workflowSelect ? workflowSelect.value : '';
            renderPreview(id && workflows[id] ? workflows[id] : null, 'Chosen workflow: ');
            if (saveForType) saveForType.hidden = !id;
        }

        if (typeSelect) typeSelect.addEventListener('change', applyType);
        if (workflowSelect) workflowSelect.addEventListener('change', applyChosenWorkflow);

        /* ---------- Refresh the workflow list ---------- */

        // A toast when the dialog script is there (it announces itself),
        // else the hidden status line.
        function announce(message, tone) {
            if (window.BroDialog && window.BroDialog.toast) {
                window.BroDialog.toast(message, tone);
            } else if (refreshStatus) {
                refreshStatus.textContent = message;
            }
        }

        if (refreshButton && workflowSelect) {
            refreshButton.addEventListener('click', function () {
                var url = refreshButton.getAttribute('data-url');
                if (!url || !window.fetch) return;

                refreshButton.disabled = true;
                refreshButton.setAttribute('aria-busy', 'true');

                window.fetch(url, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin'
                }).then(function (response) {
                    if (!response.ok) throw new Error('HTTP ' + response.status);
                    return response.json();
                }).then(function (json) {
                    var list = json.workflows || [];
                    var current = workflowSelect.value;

                    list.forEach(function (workflow) {
                        workflows[workflow.id] = workflow;
                    });

                    while (workflowSelect.options.length > 1) workflowSelect.remove(1);

                    list.forEach(function (workflow) {
                        var option = el('option', null, workflow.name);
                        option.value = workflow.id;
                        option.selected = String(workflow.id) === current;
                        workflowSelect.appendChild(option);
                    });

                    announce('Workflow list updated: ' + list.length + (list.length === 1 ? ' workflow.' : ' workflows.'), 'success');
                    applyChosenWorkflow();
                }).catch(function () {
                    announce('The workflow list could not be loaded. Try again.', 'error');
                }).then(function () {
                    refreshButton.disabled = false;
                    refreshButton.removeAttribute('aria-busy');
                });
            });
        }

        applyKind();
        loadActivities();
        applyType();

        // After a failed submit, put the cursor on the first field with an error.
        var invalid = form.querySelector('[aria-invalid="true"]:not(fieldset)');
        // (A searchable dropdown hides its <select>: focus its search box.)
        if (invalid) {
            window.setTimeout(function () {
                if (invalid.tomselect) {
                    invalid.tomselect.focus();
                } else {
                    invalid.focus();
                }
            }, 0);
        }
    });
})();
