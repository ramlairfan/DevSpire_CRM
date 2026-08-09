/**
 * assets/js/tasks.js
 *
 * Sprint 06, Module 2, Part 1 — Follow-up Task Management: Task
 * Foundation & CRUD.
 *
 * Vanilla JS, same conventions as assets/js/leads.js: fetch() against
 * routes/tasks.php, CSRF token read from #csrf_token. Relies on
 * csrfToken(), showAlert(), hideAlert(), showErrors(), clearErrors(),
 * escapeHtml(), debounce(), renderPaginationBar() — debounce() and
 * renderPaginationBar() are copied here in the same self-contained
 * style leads.js uses for them (no shared "list page" module exists
 * yet in this project to import them from). Self-contained — does
 * not depend on deals.js/leads.js.
 */

document.addEventListener('DOMContentLoaded', function () {
    initTasksList();
    initTaskForm();
    initTaskDeleteModal();
    initTeamTasksList();
});

function debounce(fn, wait) {
    let timer = null;
    return function () {
        const args = arguments;
        clearTimeout(timer);
        timer = setTimeout(function () { fn.apply(null, args); }, wait);
    };
}

function renderPaginationBar(controlsEl, summaryEl, total, page, perPage, onPage) {
    const totalPages = Math.max(1, Math.ceil(total / perPage));
    page = Math.min(Math.max(1, page), totalPages);

    const startRecord = total === 0 ? 0 : (page - 1) * perPage + 1;
    const endRecord = Math.min(total, page * perPage);
    summaryEl.textContent = total === 0 ? 'No records found.' : 'Showing ' + startRecord + '-' + endRecord + ' of ' + total + ' records';

    controlsEl.innerHTML = '';

    function makeButton(label, targetPage, opts) {
        opts = opts || {};
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.textContent = label;
        if (opts.active) btn.classList.add('active');
        if (opts.disabled) btn.disabled = true;
        btn.addEventListener('click', function () { if (!opts.disabled && !opts.active) onPage(targetPage); });
        return btn;
    }

    controlsEl.appendChild(makeButton('Prev', page - 1, { disabled: page <= 1 }));

    const windowSize = 2;
    const pages = new Set([1, totalPages]);
    for (let p = page - windowSize; p <= page + windowSize; p++) { if (p >= 1 && p <= totalPages) pages.add(p); }
    const sorted = Array.from(pages).sort(function (a, b) { return a - b; });

    let lastRendered = 0;
    sorted.forEach(function (p) {
        if (p - lastRendered > 1) {
            const ellipsis = document.createElement('span');
            ellipsis.textContent = '\u2026';
            ellipsis.style.padding = '0 4px';
            controlsEl.appendChild(ellipsis);
        }
        controlsEl.appendChild(makeButton(String(p), p, { active: p === page }));
        lastRendered = p;
    });

    controlsEl.appendChild(makeButton('Next', page + 1, { disabled: page >= totalPages }));
}

/** Reuses the existing .status-badge shape (status-active = green, status-pending = amber) rather than adding new CSS just for two task statuses. */
function taskStatusBadge(status) {
    const cls = status === 'completed' ? 'active' : 'pending';
    const label = status === 'completed' ? 'Completed' : 'Open';
    return '<span class="status-badge status-' + cls + '">' + escapeHtml(label) + '</span>';
}

/**
 * Sprint 06, Module 2, Part 2 — reuses .status-badge's red
 * "status-suspended" shape (see the Billing module's cancelled/failed
 * badges in style.css) for the Overdue indicator, rather than adding
 * new badge CSS. Only shown when TaskService::isOverdue() (surfaced
 * as task.is_overdue by the API) says so — completed tasks never
 * qualify.
 */
function taskOverdueBadge(task) {
    return task.is_overdue ? '<span class="status-badge status-suspended">Overdue</span>' : '';
}

function taskDueDateLabel(task) {
    const due = escapeHtml(task.due_date || '\u2014');
    const badge = taskOverdueBadge(task);
    return badge ? due + ' ' + badge : due;
}

/** reminder_at is stored 'YYYY-MM-DD HH:MM:SS' — trim the seconds for a compact list display. */
function taskReminderLabel(task) {
    if (!task.reminder_at) return '\u2014';
    return escapeHtml(task.reminder_at.length >= 16 ? task.reminder_at.slice(0, 16) : task.reminder_at);
}

function taskPriorityBadge(priority) {
    return '<span class="priority-badge priority-' + escapeHtml(priority) + '">' + escapeHtml(priority) + '</span>';
}

function taskLinkedLabel(task) {
    if (task.contact_id) return 'Contact: ' + (task.contact_name || '#' + task.contact_id);
    if (task.deal_id) return 'Deal: ' + (task.deal_title || '#' + task.deal_id);
    if (task.ticket_id) return 'Ticket: ' + (task.ticket_subject || '#' + task.ticket_id);
    return '\u2014';
}

/* -----------------------------------------------------------------------
   Shared: populate the "Assigned To" dropdown (create/edit forms) and
   the list page's assignee filter, both from the same tenant user list
   already exposed for Deals' Owner dropdown — no new endpoint needed.
   ----------------------------------------------------------------------- */
function loadUsersInto(selectEl, placeholderLabel) {
    if (!selectEl) return;
    fetch('routes/deals.php?action=list-users')
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.success) return;
            const selected = selectEl.getAttribute('data-selected');
            selectEl.innerHTML = '<option value="">' + placeholderLabel + '</option>' + data.users.map(function (u) {
                return '<option value="' + u.id + '"' + (String(u.id) === selected ? ' selected' : '') + '>' + escapeHtml(u.name) + '</option>';
            }).join('');
        })
        .catch(function () { /* Non-fatal: the page still works without the assignee list. */ });
}

/* -----------------------------------------------------------------------
   Task List page
   ----------------------------------------------------------------------- */
function initTasksList() {
    const tbody = document.getElementById('tasksTableBody');
    if (!tbody) return;

    const searchInput = document.getElementById('taskSearchInput');
    const statusFilter = document.getElementById('taskStatusFilter');
    const priorityFilter = document.getElementById('taskPriorityFilter');
    const assigneeFilter = document.getElementById('taskAssigneeFilter');
    const controlsEl = document.getElementById('tasksPaginationControls');
    const summaryEl = document.getElementById('tasksPaginationSummary');
    const alertBox = document.getElementById('formAlert');

    loadUsersInto(assigneeFilter, 'Everyone');

    let currentPage = 1;
    const perPage = 25;

    function load(page) {
        currentPage = page || 1;
        tbody.innerHTML = '<tr><td colspan="8" class="empty-state">Loading tasks&hellip;</td></tr>';

        const params = new URLSearchParams({ page: String(currentPage), per_page: String(perPage) });
        if (searchInput.value.trim()) params.set('search', searchInput.value.trim());
        if (statusFilter.value) params.set('status', statusFilter.value);
        if (priorityFilter.value) params.set('priority', priorityFilter.value);
        if (assigneeFilter.value) params.set('assigned_to', assigneeFilter.value);

        fetch('routes/tasks.php?action=list-tasks&' + params.toString())
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    tbody.innerHTML = '<tr><td colspan="8" class="empty-state">Unable to load tasks.</td></tr>';
                    return;
                }
                renderRows(data.tasks);
                renderPaginationBar(controlsEl, summaryEl, data.total, data.page, data.per_page, load);
            })
            .catch(function () { tbody.innerHTML = '<tr><td colspan="8" class="empty-state">Network error while loading tasks.</td></tr>'; });
    }

    function renderRows(tasks) {
        if (!tasks || tasks.length === 0) {
            tbody.innerHTML = '<tr><td colspan="8" class="empty-state">No tasks found.</td></tr>';
            return;
        }
        tbody.innerHTML = tasks.map(function (t) {
            const toggleLabel = t.status === 'completed' ? 'Reopen' : 'Complete';
            const toggleAction = t.status === 'completed' ? 'reopen' : 'complete';
            return '<tr>'
                + '<td><a href="index.php?route=tasks/edit&id=' + t.id + '">' + escapeHtml(t.title) + '</a></td>'
                + '<td>' + taskStatusBadge(t.status) + '</td>'
                + '<td>' + taskPriorityBadge(t.priority) + '</td>'
                + '<td>' + taskDueDateLabel(t) + '</td>'
                + '<td>' + taskReminderLabel(t) + '</td>'
                + '<td>' + escapeHtml(t.assigned_to_name || 'Unassigned') + '</td>'
                + '<td>' + escapeHtml(taskLinkedLabel(t)) + '</td>'
                + '<td class="action-links">'
                +   '<a href="#" data-toggle="' + toggleAction + '" data-id="' + t.id + '">' + toggleLabel + '</a> '
                +   '<a href="index.php?route=tasks/edit&id=' + t.id + '">Edit</a> '
                +   '<a href="#" data-delete="' + t.id + '" data-name="' + escapeHtml(t.title) + '">Delete</a>'
                + '</td>'
                + '</tr>';
        }).join('');
    }

    tbody.addEventListener('click', function (event) {
        const toggleLink = event.target.closest('a[data-toggle]');
        if (toggleLink) {
            event.preventDefault();
            const action = toggleLink.getAttribute('data-toggle') === 'reopen' ? 'reopen-task' : 'complete-task';
            fetch('routes/tasks.php?action=' + action, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
                body: JSON.stringify({ id: toggleLink.getAttribute('data-id') }),
            })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (!data.success) {
                        showAlert(alertBox, data.message || 'Unable to update this task.', 'error');
                        return;
                    }
                    load(currentPage);
                })
                .catch(function () { showAlert(alertBox, 'Network error. Please try again.', 'error'); });
            return;
        }

        const deleteLink = event.target.closest('a[data-delete]');
        if (deleteLink) {
            event.preventDefault();
            const modal = document.getElementById('deleteConfirmModal');
            const body = document.getElementById('deleteModalBody');
            const confirmBtn = document.getElementById('deleteModalConfirmBtn');
            body.innerHTML = '<p>Are you sure you want to delete "' + escapeHtml(deleteLink.getAttribute('data-name')) + '"? This action cannot be undone.</p>';
            confirmBtn.setAttribute('data-pending-id', deleteLink.getAttribute('data-delete'));
            modal.style.display = 'flex';
        }
    });

    searchInput.addEventListener('input', debounce(function () { load(1); }, 350));
    statusFilter.addEventListener('change', function () { load(1); });
    priorityFilter.addEventListener('change', function () { load(1); });
    assigneeFilter.addEventListener('change', function () { load(1); });

    // The list page's delete-confirm modal deletes whichever row's
    // "Delete" link was clicked (see the click handler above setting
    // data-pending-id), then reloads the current page — this modal
    // instance is shared with the Edit page's single-task delete
    // button in initTaskDeleteModal() below, which sets its own fixed
    // target instead of relying on data-pending-id.
    const modal = document.getElementById('deleteConfirmModal');
    if (modal && !document.getElementById('deleteTaskBtn')) {
        const cancelBtn = document.getElementById('deleteModalCancelBtn');
        const confirmBtn = document.getElementById('deleteModalConfirmBtn');
        cancelBtn.addEventListener('click', function () { modal.style.display = 'none'; });
        confirmBtn.addEventListener('click', function () {
            const id = confirmBtn.getAttribute('data-pending-id');
            fetch('routes/tasks.php?action=delete-task', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
                body: JSON.stringify({ id: id }),
            })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    modal.style.display = 'none';
                    if (data.success) {
                        load(currentPage);
                    } else {
                        showAlert(alertBox, data.message || 'Unable to delete this task.', 'error');
                    }
                })
                .catch(function () {
                    modal.style.display = 'none';
                    showAlert(alertBox, 'Network error while deleting.', 'error');
                });
        });
    }

    load(1);
}

/* -----------------------------------------------------------------------
   Sprint 06, Module 2, Part 3 — Team Task View (Tenant Admin/Manager).
   Same fetch/render/pagination conventions as initTasksList() above,
   against routes/tasks.php?action=list-team-tasks (RoleMiddleware-
   gated server-side). Reuses loadUsersInto()/debounce()/
   renderPaginationBar()/the status/priority/overdue badge helpers —
   no duplicate list-page logic.
   ----------------------------------------------------------------------- */

/** Same shape as taskLinkedLabel() but with a real link to the existing Contact/Deal/Ticket detail page, for the team view's "Linked To" column. */
function taskLinkedLinkHtml(task) {
    if (task.contact_id) {
        return '<a href="index.php?route=contacts/view&id=' + task.contact_id + '">Contact: ' + escapeHtml(task.contact_name || ('#' + task.contact_id)) + '</a>';
    }
    if (task.deal_id) {
        return '<a href="index.php?route=deals/view&id=' + task.deal_id + '">Deal: ' + escapeHtml(task.deal_title || ('#' + task.deal_id)) + '</a>';
    }
    if (task.ticket_id) {
        return '<a href="index.php?route=tickets/view&id=' + task.ticket_id + '">Ticket: ' + escapeHtml(task.ticket_subject || ('#' + task.ticket_id)) + '</a>';
    }
    return '\u2014';
}

function initTeamTasksList() {
    const tbody = document.getElementById('teamTasksTableBody');
    if (!tbody) return;

    const searchInput = document.getElementById('teamTaskSearchInput');
    const agentFilter = document.getElementById('teamTaskAgentFilter');
    const statusFilter = document.getElementById('teamTaskStatusFilter');
    const priorityFilter = document.getElementById('teamTaskPriorityFilter');
    const dueFilter = document.getElementById('teamTaskDueFilter');
    const controlsEl = document.getElementById('teamTasksPaginationControls');
    const summaryEl = document.getElementById('teamTasksPaginationSummary');
    const alertBox = document.getElementById('formAlert');

    loadUsersInto(agentFilter, 'All agents');

    let currentPage = 1;
    const perPage = 25;

    function renderSummary(summary) {
        if (!summary) return;
        document.getElementById('teamSummaryTotal').textContent = summary.total;
        document.getElementById('teamSummaryOpen').textContent = summary.open;
        document.getElementById('teamSummaryCompleted').textContent = summary.completed;
        document.getElementById('teamSummaryOverdue').textContent = summary.overdue;
    }

    function load(page) {
        currentPage = page || 1;
        tbody.innerHTML = '<tr><td colspan="9" class="empty-state">Loading tasks&hellip;</td></tr>';

        const params = new URLSearchParams({ page: String(currentPage), per_page: String(perPage) });
        if (searchInput.value.trim()) params.set('search', searchInput.value.trim());
        if (agentFilter.value) params.set('assigned_to', agentFilter.value);
        if (statusFilter.value) params.set('status', statusFilter.value);
        if (priorityFilter.value) params.set('priority', priorityFilter.value);
        if (dueFilter.value) params.set('due', dueFilter.value);

        fetch('routes/tasks.php?action=list-team-tasks&' + params.toString())
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    tbody.innerHTML = '<tr><td colspan="9" class="empty-state">Unable to load team tasks.</td></tr>';
                    return;
                }
                renderRows(data.tasks);
                renderSummary(data.summary);
                renderPaginationBar(controlsEl, summaryEl, data.total, data.page, data.per_page, load);
            })
            .catch(function () { tbody.innerHTML = '<tr><td colspan="9" class="empty-state">Network error while loading team tasks.</td></tr>'; });
    }

    function renderRows(tasks) {
        if (!tasks || tasks.length === 0) {
            tbody.innerHTML = '<tr><td colspan="9" class="empty-state">No tasks found.</td></tr>';
            return;
        }
        tbody.innerHTML = tasks.map(function (t) {
            const toggleLabel = t.status === 'completed' ? 'Reopen' : 'Complete';
            const toggleAction = t.status === 'completed' ? 'reopen' : 'complete';
            const titleAttr = t.description ? ' title="' + escapeHtml(t.description) + '"' : '';
            return '<tr>'
                + '<td><a href="index.php?route=tasks/edit&id=' + t.id + '"' + titleAttr + '>' + escapeHtml(t.title) + '</a></td>'
                + '<td>' + taskStatusBadge(t.status) + '</td>'
                + '<td>' + taskPriorityBadge(t.priority) + '</td>'
                + '<td>' + taskDueDateLabel(t) + '</td>'
                + '<td>' + taskReminderLabel(t) + '</td>'
                + '<td>' + escapeHtml(t.assigned_to_name || 'Unassigned') + '</td>'
                + '<td>' + taskLinkedLinkHtml(t) + '</td>'
                + '<td>' + escapeHtml(t.created_at ? t.created_at.slice(0, 10) : '\u2014') + '</td>'
                + '<td class="action-links">'
                +   '<a href="#" data-team-toggle="' + toggleAction + '" data-id="' + t.id + '">' + toggleLabel + '</a> '
                +   '<a href="index.php?route=tasks/edit&id=' + t.id + '">Edit</a> '
                +   '<a href="#" data-team-delete="' + t.id + '" data-name="' + escapeHtml(t.title) + '">Delete</a>'
                + '</td>'
                + '</tr>';
        }).join('');
    }

    tbody.addEventListener('click', function (event) {
        const toggleLink = event.target.closest('a[data-team-toggle]');
        if (toggleLink) {
            event.preventDefault();
            const action = toggleLink.getAttribute('data-team-toggle') === 'reopen' ? 'reopen-task' : 'complete-task';
            fetch('routes/tasks.php?action=' + action, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
                body: JSON.stringify({ id: toggleLink.getAttribute('data-id') }),
            })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (!data.success) {
                        showAlert(alertBox, data.message || 'Unable to update this task.', 'error');
                        return;
                    }
                    load(currentPage);
                })
                .catch(function () { showAlert(alertBox, 'Network error. Please try again.', 'error'); });
            return;
        }

        const deleteLink = event.target.closest('a[data-team-delete]');
        if (deleteLink) {
            event.preventDefault();
            const modal = document.getElementById('deleteConfirmModal');
            const body = document.getElementById('deleteModalBody');
            const confirmBtn = document.getElementById('deleteModalConfirmBtn');
            body.innerHTML = '<p>Are you sure you want to delete "' + escapeHtml(deleteLink.getAttribute('data-name')) + '"? This action cannot be undone.</p>';
            confirmBtn.setAttribute('data-team-pending-id', deleteLink.getAttribute('data-team-delete'));
            modal.style.display = 'flex';
        }
    });

    searchInput.addEventListener('input', debounce(function () { load(1); }, 350));
    agentFilter.addEventListener('change', function () { load(1); });
    statusFilter.addEventListener('change', function () { load(1); });
    priorityFilter.addEventListener('change', function () { load(1); });
    dueFilter.addEventListener('change', function () { load(1); });

    // Same shared delete-confirm modal the individual Task list uses
    // (initTasksList() above) and the Edit page (initTaskDeleteModal()).
    // Its confirm handler already exists if the list page's modal was
    // wired up; the Team Tasks page never renders that modal's twin,
    // so wire the confirm button here too, dispatching on whichever of
    // data-pending-id / data-team-pending-id is present.
    const modal = document.getElementById('deleteConfirmModal');
    if (modal) {
        const cancelBtn = document.getElementById('deleteModalCancelBtn');
        const confirmBtn = document.getElementById('deleteModalConfirmBtn');
        if (!confirmBtn.hasAttribute('data-team-wired')) {
            confirmBtn.setAttribute('data-team-wired', '1');
            cancelBtn.addEventListener('click', function () { modal.style.display = 'none'; });
            confirmBtn.addEventListener('click', function () {
                const id = confirmBtn.getAttribute('data-team-pending-id') || confirmBtn.getAttribute('data-pending-id');
                if (!id) return;
                fetch('routes/tasks.php?action=delete-task', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
                    body: JSON.stringify({ id: id }),
                })
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        modal.style.display = 'none';
                        if (data.success) {
                            load(currentPage);
                        } else {
                            showAlert(alertBox, data.message || 'Unable to delete this task.', 'error');
                        }
                    })
                    .catch(function () {
                        modal.style.display = 'none';
                        showAlert(alertBox, 'Network error while deleting.', 'error');
                    });
            });
        }
    }

    load(1);
}

/* -----------------------------------------------------------------------
   Task Create / Edit form, including the Link To (Contact/Deal/Ticket)
   type + record selector.
   ----------------------------------------------------------------------- */
const TASK_LINK_ENDPOINTS = {
    contact: { url: 'routes/crm.php?action=list-contacts', dataKey: 'contacts', label: function (c) { return (c.first_name + ' ' + c.last_name).trim(); } },
    deal: { url: 'routes/deals.php?action=list-deals', dataKey: 'deals', label: function (d) { return d.title; } },
    ticket: { url: 'routes/tickets.php?action=list-tickets', dataKey: 'tickets', label: function (t) { return t.subject || ('Ticket #' + t.id); } },
};

function initTaskForm() {
    const form = document.getElementById('taskForm');
    if (!form) return;

    const alertBox = document.getElementById('formAlert');
    const submitBtn = document.getElementById('taskSubmitBtn');
    const mode = form.getAttribute('data-mode');

    loadUsersInto(document.getElementById('assigned_to'), 'Unassigned');

    const linkType = document.getElementById('link_type');
    const linkRecordGroup = document.getElementById('linkRecordGroup');
    const linkRecordSelect = document.getElementById('link_record_id');

    function loadLinkOptions(type, selectedId) {
        const endpoint = TASK_LINK_ENDPOINTS[type];
        if (!endpoint) {
            linkRecordGroup.style.display = 'none';
            linkRecordSelect.innerHTML = '';
            return;
        }
        linkRecordGroup.style.display = 'block';
        linkRecordSelect.innerHTML = '<option value="">Loading&hellip;</option>';

        fetch(endpoint.url + '&page=1&per_page=100')
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    linkRecordSelect.innerHTML = '<option value="">Unable to load records</option>';
                    return;
                }
                const records = data[endpoint.dataKey] || [];
                linkRecordSelect.innerHTML = '<option value="">\u2014 Select \u2014</option>' + records.map(function (r) {
                    const selected = selectedId && String(r.id) === String(selectedId) ? ' selected' : '';
                    return '<option value="' + r.id + '"' + selected + '>' + escapeHtml(endpoint.label(r)) + '</option>';
                }).join('');
            })
            .catch(function () { linkRecordSelect.innerHTML = '<option value="">Network error</option>'; });
    }

    if (linkType) {
        // Edit mode: pre-select the record matching whichever
        // contact/deal/ticket this task is already linked to (only one
        // is ever set — enforced server-side in TaskService).
        const initialType = linkType.value;
        const initialId = initialType === 'contact' ? form.getAttribute('data-linked-contact-id')
            : initialType === 'deal' ? form.getAttribute('data-linked-deal-id')
            : initialType === 'ticket' ? form.getAttribute('data-linked-ticket-id')
            : null;

        if (initialType) {
            loadLinkOptions(initialType, initialId);
        }

        linkType.addEventListener('change', function () { loadLinkOptions(linkType.value, null); });
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        clearErrors(form);
        hideAlert(alertBox);

        const values = {
            title: document.getElementById('title').value.trim(),
            description: document.getElementById('description').value.trim(),
            priority: document.getElementById('priority').value,
            due_date: document.getElementById('due_date').value,
            reminder_at: document.getElementById('reminder_at') ? (document.getElementById('reminder_at').value || null) : null,
            assigned_to: document.getElementById('assigned_to').value || null,
            contact_id: null,
            deal_id: null,
            ticket_id: null,
        };

        const selectedType = linkType ? linkType.value : '';
        const selectedRecordId = linkRecordSelect ? linkRecordSelect.value : '';
        if (selectedType && selectedRecordId) {
            values[selectedType + '_id'] = selectedRecordId;
        }

        if (!values.title || values.title.length < 2) {
            showErrors({ title: 'Title is required (min 2 characters).' });
            return;
        }

        const isEdit = mode === 'edit';
        let action;

        if (isEdit) {
            values.id = form.getAttribute('data-task-id');
            values.status = document.getElementById('status').value;
            action = 'update-task';
        } else {
            action = 'create-task';
        }

        submitBtn.disabled = true;
        submitBtn.textContent = isEdit ? 'Saving...' : 'Creating...';

        fetch('routes/tasks.php?action=' + action, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify(values),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    if (data.errors) showErrors(data.errors);
                    showAlert(alertBox, data.message || 'Unable to save this task.', 'error');
                    return;
                }
                window.location.href = 'index.php?route=tasks';
            })
            .catch(function () { showAlert(alertBox, 'Network error. Please try again.', 'error'); })
            .finally(function () {
                submitBtn.disabled = false;
                submitBtn.textContent = isEdit ? 'Save Changes' : 'Create Task';
            });
    });
}

/* -----------------------------------------------------------------------
   Edit page: single-task Delete button + shared confirm modal.
   ----------------------------------------------------------------------- */
function initTaskDeleteModal() {
    const deleteBtn = document.getElementById('deleteTaskBtn');
    if (!deleteBtn) return;

    const modal = document.getElementById('deleteConfirmModal');
    const body = document.getElementById('deleteModalBody');
    const cancelBtn = document.getElementById('deleteModalCancelBtn');
    const confirmBtn = document.getElementById('deleteModalConfirmBtn');
    const alertBox = document.getElementById('formAlert');

    deleteBtn.addEventListener('click', function () {
        body.innerHTML = '<p>Are you sure you want to delete "' + escapeHtml(deleteBtn.getAttribute('data-name')) + '"? This action cannot be undone.</p>';
        modal.style.display = 'flex';
    });
    cancelBtn.addEventListener('click', function () { modal.style.display = 'none'; });

    confirmBtn.addEventListener('click', function () {
        fetch('routes/tasks.php?action=delete-task', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({ id: deleteBtn.getAttribute('data-id') }),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                modal.style.display = 'none';
                if (data.success) {
                    window.location.href = 'index.php?route=tasks';
                } else {
                    showAlert(alertBox, data.message || 'Unable to delete this task.', 'error');
                }
            })
            .catch(function () {
                modal.style.display = 'none';
                showAlert(alertBox, 'Network error while deleting.', 'error');
            });
    });
}
