/**
 * assets/js/tickets.js
 *
 * Sprint 04 — Inbound Email-to-Ticket Engine & Ticket Categorization/
 * Priority System.
 *
 * Vanilla JS, same conventions as the rest of this project: fetch()
 * against routes/tickets.php, CSRF token read from #csrf_token.
 * Relies on csrfToken(), showAlert(), hideAlert(), showErrors(),
 * clearErrors(), escapeHtml() from assets/js/app.js. Self-contained.
 */

document.addEventListener('DOMContentLoaded', function () {
    initTicketsList();
    initTicketForm();
    initTicketViewPage();
    initTicketDeleteModal();
    initTicketReassignModal();
    initTicketEscalateModal();
    initTicketReopenModal();
    initTicketRoutingSettings();
    initTicketReportsPage();
    initSlaDashboardPage();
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

function priorityBadge(priority) {
    return '<span class="priority-badge priority-' + escapeHtml(priority) + '">' + escapeHtml(priority) + '</span>';
}

/**
 * Sprint 05, Module 2, Part 5 — SLA Dashboard. Same .status-badge /
 * .status-sla-* shape views/tickets/view.php's $slaStateBadge already
 * renders for a single ticket's detail page — reused here for the
 * dashboard's monitoring table rows instead of inventing a new style.
 */
function slaStatusBadge(state) {
    if (!state) return '\u2014';
    const labels = { healthy: 'Healthy', warning: 'Warning', breached: 'Breached' };
    const label = labels[state] || (state.charAt(0).toUpperCase() + state.slice(1));
    return '<span class="status-badge status-sla-' + escapeHtml(state) + '">' + escapeHtml(label) + '</span>';
}

/** Same overdue/remaining phrasing as views/tickets/view.php's $formatRemaining, in JS for the dashboard's client-rendered tables. */
function formatRemainingTime(minutes) {
    if (minutes === null || minutes === undefined) return '\u2014';
    const overdue = minutes < 0;
    const abs = Math.abs(minutes);
    const hours = Math.floor(abs / 60);
    const mins = abs % 60;
    const label = (hours > 0 ? hours + 'h ' : '') + mins + 'm';
    return overdue ? 'Overdue by ' + label : label + ' remaining';
}

/* -----------------------------------------------------------------------
   Ticket List page
   ----------------------------------------------------------------------- */
function initTicketsList() {
    const tbody = document.getElementById('ticketsTableBody');
    if (!tbody) return;

    const searchInput = document.getElementById('ticketSearchInput');
    const statusFilter = document.getElementById('ticketStatusFilter');
    const priorityFilter = document.getElementById('ticketPriorityFilter');
    const controlsEl = document.getElementById('ticketsPaginationControls');
    const summaryEl = document.getElementById('ticketsPaginationSummary');
    const countsEl = document.getElementById('ticketStatusCounts');

    let currentPage = 1;
    const perPage = 25;

    function load(page) {
        currentPage = page || 1;
        tbody.innerHTML = '<tr><td colspan="7" class="empty-state">Loading tickets&hellip;</td></tr>';

        const params = new URLSearchParams({ page: String(currentPage), per_page: String(perPage) });
        if (searchInput.value.trim()) params.set('search', searchInput.value.trim());
        if (statusFilter.value) params.set('status', statusFilter.value);
        if (priorityFilter.value) params.set('priority', priorityFilter.value);

        fetch('routes/tickets.php?action=list-tickets&' + params.toString())
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    tbody.innerHTML = '<tr><td colspan="7" class="empty-state">Unable to load tickets.</td></tr>';
                    return;
                }
                renderRows(data.tickets);
                renderPaginationBar(controlsEl, summaryEl, data.total, data.page, data.per_page, load);
                if (data.status_counts) {
                    const c = data.status_counts;
                    countsEl.textContent = 'Open: ' + c.open + '  \u00b7  Pending: ' + c.pending + '  \u00b7  Resolved: ' + c.resolved + '  \u00b7  Closed: ' + c.closed;
                }
            })
            .catch(function () { tbody.innerHTML = '<tr><td colspan="7" class="empty-state">Network error while loading tickets.</td></tr>'; });
    }

    function renderRows(tickets) {
        if (!tickets || tickets.length === 0) {
            tbody.innerHTML = '<tr><td colspan="7" class="empty-state">No tickets found.</td></tr>';
            return;
        }
        tbody.innerHTML = tickets.map(function (t) {
            return '<tr>'
                + '<td><a href="index.php?route=tickets/view&id=' + t.id + '">#' + t.id + ' ' + escapeHtml(t.subject) + '</a></td>'
                + '<td>' + escapeHtml(t.requester_name || t.requester_email || '\u2014') + '</td>'
                + '<td>' + (t.category_name ? '<span class="category-pill">' + escapeHtml(t.category_name) + '</span>' : '\u2014') + '</td>'
                + '<td>' + priorityBadge(t.priority) + '</td>'
                + '<td>' + escapeHtml(t.status) + '</td>'
                + '<td>' + escapeHtml(t.assigned_to_name || 'Unassigned') + '</td>'
                + '<td class="action-links"><a href="index.php?route=tickets/view&id=' + t.id + '">View</a></td>'
                + '</tr>';
        }).join('');
    }

    searchInput.addEventListener('input', debounce(function () { load(1); }, 350));
    statusFilter.addEventListener('change', function () { load(1); });
    priorityFilter.addEventListener('change', function () { load(1); });

    load(1);
}

/* -----------------------------------------------------------------------
   Ticket Create / Edit form
   ----------------------------------------------------------------------- */
function initTicketForm() {
    const form = document.getElementById('ticketForm');
    if (!form) return;

    const alertBox = document.getElementById('formAlert');
    const submitBtn = document.getElementById('ticketSubmitBtn');
    const mode = form.getAttribute('data-mode');

    const categorySelect = document.getElementById('category_id');
    fetch('routes/tickets.php?action=list-categories')
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.success) return;
            const selected = categorySelect.getAttribute('data-selected');
            const placeholder = categorySelect.options[0].outerHTML;
            categorySelect.innerHTML = placeholder + data.categories.map(function (c) {
                return '<option value="' + c.id + '"' + (String(c.id) === selected ? ' selected' : '') + '>' + escapeHtml(c.category_name) + '</option>';
            }).join('');
        });

    const assignedSelect = document.getElementById('assigned_to');
    if (assignedSelect) {
        fetch('routes/tickets.php?action=list-users')
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) return;
                const selected = assignedSelect.getAttribute('data-selected');
                assignedSelect.innerHTML = '<option value="">Unassigned</option>' + data.users.map(function (u) {
                    return '<option value="' + u.id + '"' + (String(u.id) === selected ? ' selected' : '') + '>' + escapeHtml(u.name) + '</option>';
                }).join('');
            });
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        clearErrors(form);
        hideAlert(alertBox);

        const values = {
            subject: document.getElementById('subject').value.trim(),
            requester_name: document.getElementById('requester_name').value.trim(),
            requester_email: document.getElementById('requester_email').value.trim(),
            category_id: categorySelect.value || null,
            description: document.getElementById('description').value.trim(),
        };

        const isEdit = mode === 'edit';
        let action;

        if (isEdit) {
            values.id = form.getAttribute('data-ticket-id');
            values.status = document.getElementById('status').value;
            values.priority = document.getElementById('priority').value;
            values.assigned_to = document.getElementById('assigned_to').value || null;
            action = 'update-ticket';
        } else {
            const priorityVal = document.getElementById('priority').value;
            if (priorityVal) values.priority = priorityVal;
            action = 'create-ticket';
        }

        if (!values.subject || values.subject.length < 2) {
            showErrors({ subject: 'Subject is required (min 2 characters).' });
            return;
        }

        submitBtn.disabled = true;
        submitBtn.textContent = isEdit ? 'Saving...' : 'Creating...';

        fetch('routes/tickets.php?action=' + action, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify(values),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    if (data.errors) showErrors(data.errors);
                    showAlert(alertBox, data.message || 'Unable to save this ticket.', 'error');
                    return;
                }
                window.location.href = 'index.php?route=tickets/view&id=' + encodeURIComponent(data.ticket.id);
            })
            .catch(function () { showAlert(alertBox, 'Network error. Please try again.', 'error'); })
            .finally(function () {
                submitBtn.disabled = false;
                submitBtn.textContent = isEdit ? 'Save Changes' : 'Create Ticket';
            });
    });
}

/* -----------------------------------------------------------------------
   Ticket View page: Reply + Timeline
   ----------------------------------------------------------------------- */
function initTicketViewPage() {
    const replyForm = document.getElementById('replyForm');
    if (replyForm) {
        const alertBox = document.getElementById('formAlert');
        const submitBtn = document.getElementById('replySubmitBtn');
        const bodyInput = document.getElementById('reply_body');
        const internalCheckbox = document.getElementById('reply_is_internal');
        const messagesEl = document.getElementById('ticketMessages');

        replyForm.addEventListener('submit', function (event) {
            event.preventDefault();
            hideAlert(alertBox);

            const body = bodyInput.value.trim();
            if (!body) {
                showAlert(alertBox, 'Reply cannot be empty.', 'error');
                return;
            }

            submitBtn.disabled = true;
            submitBtn.textContent = 'Sending...';

            fetch('routes/tickets.php?action=reply-ticket', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
                body: JSON.stringify({ id: replyForm.getAttribute('data-ticket-id'), body: body, is_internal: internalCheckbox.checked }),
            })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (!data.success) {
                        showAlert(alertBox, data.message || 'Unable to send reply.', 'error');
                        return;
                    }
                    window.location.reload();
                })
                .catch(function () { showAlert(alertBox, 'Network error while sending.', 'error'); })
                .finally(function () {
                    submitBtn.disabled = false;
                    submitBtn.textContent = 'Send';
                });
        });
    }

    const container = document.getElementById('ticketActivityTimeline');
    if (container) {
        const ticketId = container.getAttribute('data-ticket-id');
        const list = document.getElementById('ticketTimelineList');

        const ACTION_ICONS = {
            'Ticket Created': '\u2735',
            'Ticket Auto-Categorized': '\u2192',
            'Ticket Updated': '\u270E',
            'Reply Sent': '\u2709',
            'Internal Note Added': '\u{1F512}',
            'Ticket Reply Received': '\u2709',
            'Ticket Deleted': '\u2716',
            // Sprint 05, Module 3, Part 1 — Ticket Reassignment Foundation.
            'Ticket Reassigned': '\u21C4',
            // Sprint 05, Module 3, Part 2 — Ticket Escalation Foundation.
            'Ticket Escalated': '\u26A0',
            // Sprint 05, Module 3, Part 3 — Ticket Resolution Workflow.
            'Ticket Reopened': '\u21BA',
            'Ticket Auto-Closed': '\u2611',
            'Ticket Reopen Blocked': '\u26D4',
        };
        function iconFor(a) { return ACTION_ICONS[a] || '\u2022'; }
        function formatDate(value) {
            const d = new Date(value.replace(' ', 'T'));
            if (isNaN(d.getTime())) return escapeHtml(value);
            return d.toLocaleDateString(undefined, { day: '2-digit', month: 'short', year: 'numeric' })
                + ' at ' + d.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });
        }

        fetch('routes/tickets.php?action=get-ticket-timeline&id=' + encodeURIComponent(ticketId))
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success || !data.timeline || data.timeline.length === 0) {
                    list.innerHTML = '<li class="empty-state">No activity recorded for this ticket yet.</li>';
                    return;
                }
                list.innerHTML = data.timeline.map(function (e) {
                    return '<li class="timeline-item">'
                        + '<span class="timeline-icon">' + iconFor(e.action) + '</span>'
                        + '<div class="timeline-body">'
                        +   '<div class="timeline-action">' + escapeHtml(e.action) + '</div>'
                        +   (e.description ? '<div class="timeline-description">' + escapeHtml(e.description) + '</div>' : '')
                        +   '<div class="timeline-meta">' + escapeHtml(e.actor_name) + ' &middot; ' + formatDate(e.created_at) + '</div>'
                        + '</div>'
                        + '</li>';
                }).join('');
            })
            .catch(function () { list.innerHTML = '<li class="empty-state">Network error while loading activity.</li>'; });
    }
}

function initTicketDeleteModal() {
    const deleteBtn = document.getElementById('deleteTicketBtn');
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
        fetch('routes/tickets.php?action=delete-ticket', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({ id: deleteBtn.getAttribute('data-id') }),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                modal.style.display = 'none';
                if (data.success) {
                    window.location.href = 'index.php?route=tickets';
                } else {
                    showAlert(alertBox, data.message || 'Unable to delete this ticket.', 'error');
                }
            })
            .catch(function () {
                modal.style.display = 'none';
                showAlert(alertBox, 'Network error while deleting.', 'error');
            });
    });
}

/* -----------------------------------------------------------------------
   Sprint 05, Module 3, Part 1 — Ticket Reassignment Foundation.
   Same modal-driven pattern as initTicketDeleteModal() above: populate
   the assignee select from list-users (same source every other
   Assigned To dropdown in this app already uses), require a reason,
   POST to reassign-ticket, then reload so the updated "Assigned To"
   value and the new Ticket Timeline entry both show immediately.
   ----------------------------------------------------------------------- */
function initTicketReassignModal() {
    const openBtn = document.getElementById('reassignTicketBtn');
    if (!openBtn) return;

    const modal = document.getElementById('reassignModal');
    const select = document.getElementById('reassign_assigned_to');
    const reasonInput = document.getElementById('reassign_reason');
    const cancelBtn = document.getElementById('reassignModalCancelBtn');
    const submitBtn = document.getElementById('reassignModalSubmitBtn');
    const alertBox = document.getElementById('formAlert');

    let usersLoaded = false;
    function loadUsers() {
        if (usersLoaded) return;
        select.innerHTML = '<option value="">Loading agents&hellip;</option>';
        fetch('routes/tickets.php?action=list-users')
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    select.innerHTML = '<option value="">Unable to load agents</option>';
                    showAlert(alertBox, data.message || 'Unable to load the agent list.', 'error');
                    return;
                }
                usersLoaded = true;
                const currentAssignee = openBtn.getAttribute('data-current-assignee');
                const eligible = data.users.filter(function (u) { return String(u.id) !== currentAssignee; });
                select.innerHTML = eligible.length
                    ? '<option value="">Select an agent&hellip;</option>' + eligible.map(function (u) {
                        return '<option value="' + u.id + '">' + escapeHtml(u.name) + '</option>';
                    }).join('')
                    : '<option value="">No other eligible agents</option>';
            })
            .catch(function () {
                select.innerHTML = '<option value="">Unable to load agents</option>';
                showAlert(alertBox, 'Network error while loading the agent list.', 'error');
            });
    }

    openBtn.addEventListener('click', function () {
        hideAlert(alertBox);
        reasonInput.value = '';
        loadUsers();
        modal.style.display = 'flex';
    });
    cancelBtn.addEventListener('click', function () { modal.style.display = 'none'; });

    submitBtn.addEventListener('click', function () {
        hideAlert(alertBox);

        const assignedTo = select.value;
        const reason = reasonInput.value.trim();
        if (!assignedTo) {
            showAlert(alertBox, 'Please select a new assignee.', 'error');
            return;
        }
        if (!reason) {
            showAlert(alertBox, 'A reassignment reason is required.', 'error');
            return;
        }

        submitBtn.disabled = true;
        submitBtn.textContent = 'Reassigning...';

        fetch('routes/tickets.php?action=reassign-ticket', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({ id: openBtn.getAttribute('data-id'), assigned_to: assignedTo, reason: reason }),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    showAlert(alertBox, data.message || 'Unable to reassign this ticket.', 'error');
                    return;
                }
                window.location.reload();
            })
            .catch(function () { showAlert(alertBox, 'Network error while reassigning.', 'error'); })
            .finally(function () {
                submitBtn.disabled = false;
                submitBtn.textContent = 'Reassign';
            });
    });
}

/* -----------------------------------------------------------------------
   Sprint 05, Module 3, Part 2 — Ticket Escalation Foundation.
   Same modal-driven pattern as initTicketReassignModal() above: a
   mandatory reason, an optional "escalate to" agent (reuses the same
   list-users source, reassignment stays optional), POST to
   escalate-ticket, then reload so the updated priority/assignee and
   the new Ticket Timeline entry both show immediately.
   ----------------------------------------------------------------------- */
function initTicketEscalateModal() {
    const openBtn = document.getElementById('escalateTicketBtn');
    if (!openBtn) return;

    const modal = document.getElementById('escalateModal');
    const select = document.getElementById('escalate_assigned_to');
    const reasonInput = document.getElementById('escalate_reason');
    const cancelBtn = document.getElementById('escalateModalCancelBtn');
    const submitBtn = document.getElementById('escalateModalSubmitBtn');
    const alertBox = document.getElementById('formAlert');

    let usersLoaded = false;
    function loadUsers() {
        if (usersLoaded) return;
        select.innerHTML = '<option value="">Loading agents&hellip;</option>';
        fetch('routes/tickets.php?action=list-users')
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    select.innerHTML = '<option value="">Keep current assignee</option>';
                    showAlert(alertBox, data.message || 'Unable to load the agent list.', 'error');
                    return;
                }
                usersLoaded = true;
                const currentAssignee = openBtn.getAttribute('data-current-assignee');
                const eligible = data.users.filter(function (u) { return String(u.id) !== currentAssignee; });
                select.innerHTML = '<option value="">Keep current assignee</option>' + eligible.map(function (u) {
                    return '<option value="' + u.id + '">' + escapeHtml(u.name) + '</option>';
                }).join('');
            })
            .catch(function () {
                select.innerHTML = '<option value="">Keep current assignee</option>';
                showAlert(alertBox, 'Network error while loading the agent list.', 'error');
            });
    }

    openBtn.addEventListener('click', function () {
        hideAlert(alertBox);
        reasonInput.value = '';
        loadUsers();
        modal.style.display = 'flex';
    });
    cancelBtn.addEventListener('click', function () { modal.style.display = 'none'; });

    submitBtn.addEventListener('click', function () {
        hideAlert(alertBox);

        const reason = reasonInput.value.trim();
        if (!reason) {
            showAlert(alertBox, 'An escalation reason is required.', 'error');
            return;
        }

        submitBtn.disabled = true;
        submitBtn.textContent = 'Escalating...';

        fetch('routes/tickets.php?action=escalate-ticket', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({ id: openBtn.getAttribute('data-id'), reason: reason, assigned_to: select.value || null }),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    showAlert(alertBox, data.message || 'Unable to escalate this ticket.', 'error');
                    return;
                }
                window.location.reload();
            })
            .catch(function () { showAlert(alertBox, 'Network error while escalating.', 'error'); })
            .finally(function () {
                submitBtn.disabled = false;
                submitBtn.textContent = 'Escalate';
            });
    });
}

/* -----------------------------------------------------------------------
   Sprint 05, Module 3, Part 3 — Customer Reopen Window (in-app entry
   point for an agent reopening on a customer's behalf). Same
   modal-driven pattern as the two functions above, but with no fields
   to validate — just confirm, POST to reopen-ticket, reload.
   ----------------------------------------------------------------------- */
function initTicketReopenModal() {
    const openBtn = document.getElementById('reopenTicketBtn');
    if (!openBtn) return;

    const modal = document.getElementById('reopenModal');
    const cancelBtn = document.getElementById('reopenModalCancelBtn');
    const submitBtn = document.getElementById('reopenModalSubmitBtn');
    const alertBox = document.getElementById('formAlert');

    openBtn.addEventListener('click', function () {
        hideAlert(alertBox);
        modal.style.display = 'flex';
    });
    cancelBtn.addEventListener('click', function () { modal.style.display = 'none'; });

    submitBtn.addEventListener('click', function () {
        hideAlert(alertBox);
        submitBtn.disabled = true;
        submitBtn.textContent = 'Reopening...';

        fetch('routes/tickets.php?action=reopen-ticket', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({ id: openBtn.getAttribute('data-id') }),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    modal.style.display = 'none';
                    showAlert(alertBox, data.message || 'Unable to reopen this ticket.', 'error');
                    return;
                }
                window.location.reload();
            })
            .catch(function () {
                modal.style.display = 'none';
                showAlert(alertBox, 'Network error while reopening.', 'error');
            })
            .finally(function () {
                submitBtn.disabled = false;
                submitBtn.textContent = 'Reopen';
            });
    });
}

/* -----------------------------------------------------------------------
   Routing Settings page: Webhook key + Categories CRUD + Rules CRUD
   ----------------------------------------------------------------------- */
function initTicketRoutingSettings() {
    const keyInput = document.getElementById('ticket_api_key');
    if (!keyInput) return;

    const alertBox = document.getElementById('formAlert');
    const regenerateBtn = document.getElementById('regenerateKeyBtn');
    const exampleEl = document.getElementById('webhookUrlExample');

    function renderExample(key) {
        const base = window.location.origin + window.location.pathname.replace(/index\.php$/, '');
        exampleEl.textContent = base + 'routes/tickets.php?action=inbound-email&tenant_key=' + key
            + '\n\nConfigure this as the inbound-parse webhook target in Postmark, Mailgun, or SendGrid.';
    }

    function loadKey() {
        fetch('routes/tickets.php?action=get-ticket-api-key')
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.success) {
                    keyInput.value = data.ticket_api_key || '';
                    renderExample(data.ticket_api_key || '');
                }
            });
    }

    regenerateBtn.addEventListener('click', function () {
        fetch('routes/tickets.php?action=regenerate-ticket-api-key', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({}),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.success) {
                    keyInput.value = data.ticket_api_key;
                    renderExample(data.ticket_api_key);
                    showAlert(alertBox, 'Key regenerated. Update your webhook provider with the new URL.', 'success');
                } else {
                    showAlert(alertBox, data.message || 'Unable to regenerate the key.', 'error');
                }
            })
            .catch(function () { showAlert(alertBox, 'Network error while regenerating the key.', 'error'); });
    });

    loadKey();

    // ---- Categories ----
    const catTbody = document.getElementById('categoriesTableBody');
    const catForm = document.getElementById('categoryForm');
    const catSubmitBtn = document.getElementById('categorySubmitBtn');
    const catCancelBtn = document.getElementById('categoryCancelEditBtn');
    let categories = [];

    function loadCategories() {
        catTbody.innerHTML = '<tr><td colspan="3" class="empty-state">Loading categories&hellip;</td></tr>';
        fetch('routes/tickets.php?action=list-categories')
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) { catTbody.innerHTML = '<tr><td colspan="3" class="empty-state">Unable to load categories.</td></tr>'; return; }
                categories = data.categories;
                renderCategories();
                populateRuleCategoryDropdown();
                populateSlaCategoryDropdown();
            })
            .catch(function () { catTbody.innerHTML = '<tr><td colspan="3" class="empty-state">Network error.</td></tr>'; });
    }

    function renderCategories() {
        if (categories.length === 0) {
            catTbody.innerHTML = '<tr><td colspan="3" class="empty-state">No categories yet.</td></tr>';
            return;
        }
        catTbody.innerHTML = categories.map(function (c) {
            return '<tr>'
                + '<td>' + escapeHtml(c.category_name) + '</td>'
                + '<td><span style="display:inline-block;width:14px;height:14px;border-radius:3px;background:' + escapeHtml(c.color) + ';vertical-align:middle;"></span></td>'
                + '<td class="action-links"><a href="#" data-edit-cat="' + c.id + '">Edit</a> <a href="#" data-delete-cat="' + c.id + '">Delete</a></td>'
                + '</tr>';
        }).join('');
    }

    catTbody.addEventListener('click', function (event) {
        const editLink = event.target.closest('a[data-edit-cat]');
        if (editLink) {
            event.preventDefault();
            const cat = categories.find(function (c) { return c.id === parseInt(editLink.getAttribute('data-edit-cat'), 10); });
            if (!cat) return;
            document.getElementById('category_id').value = cat.id;
            document.getElementById('category_name').value = cat.category_name;
            document.getElementById('category_color').value = cat.color;
            catSubmitBtn.textContent = 'Save Changes';
            catCancelBtn.style.display = 'inline-block';
            return;
        }
        const deleteLink = event.target.closest('a[data-delete-cat]');
        if (deleteLink) {
            event.preventDefault();
            const id = parseInt(deleteLink.getAttribute('data-delete-cat'), 10);
            fetch('routes/tickets.php?action=delete-category', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
                body: JSON.stringify({ id: id }),
            })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (data.success) { showAlert(alertBox, 'Category deleted.', 'success'); loadCategories(); }
                    else showAlert(alertBox, data.message || 'Unable to delete category.', 'error');
                })
                .catch(function () { showAlert(alertBox, 'Network error while deleting.', 'error'); });
        }
    });

    catCancelBtn.addEventListener('click', function () {
        catForm.reset();
        document.getElementById('category_id').value = '';
        catSubmitBtn.textContent = 'Add Category';
        catCancelBtn.style.display = 'none';
    });

    catForm.addEventListener('submit', function (event) {
        event.preventDefault();
        hideAlert(alertBox);

        const categoryId = document.getElementById('category_id').value;
        const values = {
            category_name: document.getElementById('category_name').value.trim(),
            color: document.getElementById('category_color').value,
        };
        const isEdit = !!categoryId;
        if (isEdit) values.id = categoryId;

        fetch('routes/tickets.php?action=' + (isEdit ? 'update-category' : 'create-category'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify(values),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) { showAlert(alertBox, data.message || 'Unable to save category.', 'error'); return; }
                catForm.reset();
                document.getElementById('category_id').value = '';
                catSubmitBtn.textContent = 'Add Category';
                catCancelBtn.style.display = 'none';
                showAlert(alertBox, isEdit ? 'Category updated.' : 'Category added.', 'success');
                loadCategories();
            })
            .catch(function () { showAlert(alertBox, 'Network error while saving.', 'error'); });
    });

    function populateRuleCategoryDropdown() {
        const select = document.getElementById('set_category_id');
        if (!select) return;
        const placeholder = select.options[0].outerHTML;
        select.innerHTML = placeholder + categories.map(function (c) {
            return '<option value="' + c.id + '">' + escapeHtml(c.category_name) + '</option>';
        }).join('');
    }

    // ---- Rules ----
    const ruleTbody = document.getElementById('ticketRulesTableBody');
    const ruleForm = document.getElementById('ticketRuleForm');
    const ruleSubmitBtn = document.getElementById('ticketRuleSubmitBtn');
    const ruleCancelBtn = document.getElementById('ticketRuleCancelEditBtn');
    const assigneeSelect = document.getElementById('assign_to_user_id');
    let rules = [];

    // Shared delete-confirmation modal, used by both Routing Rules and
    // SLA Policies on this page. pendingDelete tracks which one (and
    // which action URL) the currently-open modal applies to, so a
    // single confirm button can safely serve both sections without
    // one section's stale id leaking into the other's delete call.
    let pendingDelete = null; // { type: 'rule'|'sla'|'holiday', id, actionUrl }

    const deleteModal = document.getElementById('deleteConfirmModal');
    const deleteModalBody = document.getElementById('deleteModalBody');
    const deleteCancelBtn = document.getElementById('deleteModalCancelBtn');
    const deleteConfirmBtn = document.getElementById('deleteModalConfirmBtn');

    function openDeleteModal(type, id, label, actionUrl) {
        pendingDelete = { type: type, id: id, actionUrl: actionUrl };
        deleteModalBody.innerHTML = '<p>Delete ' + label + '?</p>';
        deleteModal.style.display = 'flex';
    }

    fetch('routes/tickets.php?action=list-users')
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.success) return;
            const placeholder = assigneeSelect.options[0].outerHTML;
            assigneeSelect.innerHTML = placeholder + data.users.map(function (u) {
                return '<option value="' + u.id + '">' + escapeHtml(u.name) + '</option>';
            }).join('');
        });

    function loadRules() {
        ruleTbody.innerHTML = '<tr><td colspan="6" class="empty-state">Loading rules&hellip;</td></tr>';
        fetch('routes/tickets.php?action=list-ticket-routing-rules')
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) { ruleTbody.innerHTML = '<tr><td colspan="6" class="empty-state">Unable to load rules.</td></tr>'; return; }
                rules = data.rules;
                renderRules();
            })
            .catch(function () { ruleTbody.innerHTML = '<tr><td colspan="6" class="empty-state">Network error.</td></tr>'; });
    }

    function renderRules() {
        if (rules.length === 0) {
            ruleTbody.innerHTML = '<tr><td colspan="6" class="empty-state">No routing rules yet \u2014 unmatched tickets go to round-robin, uncategorized, medium priority.</td></tr>';
            return;
        }
        const fieldLabels = { sender_email: 'Sender =', sender_domain: 'Domain =', subject_keyword: 'Subject contains' };
        ruleTbody.innerHTML = rules.map(function (r) {
            const sets = [];
            if (r.set_category_name) sets.push('Category: ' + r.set_category_name);
            if (r.set_priority) sets.push('Priority: ' + r.set_priority);
            if (r.assign_to_user_name) sets.push('Assign: ' + r.assign_to_user_name);
            return '<tr>'
                + '<td>' + r.priority + '</td>'
                + '<td>' + escapeHtml(r.rule_name) + '</td>'
                + '<td>' + escapeHtml(fieldLabels[r.match_field] || r.match_field) + ' "' + escapeHtml(r.match_value) + '"</td>'
                + '<td>' + escapeHtml(sets.join(', ') || '\u2014') + '</td>'
                + '<td>' + (r.is_active == 1 ? 'Yes' : 'No') + '</td>'
                + '<td class="action-links"><a href="#" data-edit-rule="' + r.id + '">Edit</a> <a href="#" data-delete-rule="' + r.id + '">Delete</a></td>'
                + '</tr>';
        }).join('');
    }

    ruleTbody.addEventListener('click', function (event) {
        const editLink = event.target.closest('a[data-edit-rule]');
        if (editLink) {
            event.preventDefault();
            const rule = rules.find(function (r) { return r.id === parseInt(editLink.getAttribute('data-edit-rule'), 10); });
            if (!rule) return;
            document.getElementById('rule_id').value = rule.id;
            document.getElementById('rule_name').value = rule.rule_name;
            document.getElementById('match_field').value = rule.match_field;
            document.getElementById('match_value').value = rule.match_value;
            document.getElementById('set_category_id').value = rule.set_category_id || '';
            document.getElementById('set_priority').value = rule.set_priority || '';
            assigneeSelect.value = rule.assign_to_user_id || '';
            document.getElementById('rule_priority').value = rule.priority;
            document.getElementById('rule_is_active').checked = rule.is_active == 1;
            ruleSubmitBtn.textContent = 'Save Changes';
            ruleCancelBtn.style.display = 'inline-block';
            ruleForm.scrollIntoView({ behavior: 'smooth' });
            return;
        }
        const deleteLink = event.target.closest('a[data-delete-rule]');
        if (deleteLink) {
            event.preventDefault();
            const id = parseInt(deleteLink.getAttribute('data-delete-rule'), 10);
            const rule = rules.find(function (r) { return r.id === id; });
            openDeleteModal('rule', id, 'rule "' + escapeHtml(rule ? rule.rule_name : '') + '"', 'delete-ticket-routing-rule');
        }
    });

    ruleCancelBtn.addEventListener('click', function () {
        ruleForm.reset();
        document.getElementById('rule_id').value = '';
        ruleSubmitBtn.textContent = 'Add Rule';
        ruleCancelBtn.style.display = 'none';
    });

    ruleForm.addEventListener('submit', function (event) {
        event.preventDefault();
        hideAlert(alertBox);
        document.getElementById('err_rule_general').textContent = '';

        const ruleId = document.getElementById('rule_id').value;
        const values = {
            rule_name: document.getElementById('rule_name').value.trim(),
            match_field: document.getElementById('match_field').value,
            match_value: document.getElementById('match_value').value.trim(),
            set_category_id: document.getElementById('set_category_id').value || null,
            set_priority: document.getElementById('set_priority').value || null,
            assign_to_user_id: assigneeSelect.value || null,
            priority: document.getElementById('rule_priority').value,
            is_active: document.getElementById('rule_is_active').checked,
        };

        const isEdit = !!ruleId;
        if (isEdit) values.id = ruleId;

        ruleSubmitBtn.disabled = true;
        ruleSubmitBtn.textContent = isEdit ? 'Saving...' : 'Adding...';

        fetch('routes/tickets.php?action=' + (isEdit ? 'update-ticket-routing-rule' : 'create-ticket-routing-rule'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify(values),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    document.getElementById('err_rule_general').textContent = data.message || 'Unable to save this rule.';
                    return;
                }
                ruleForm.reset();
                document.getElementById('rule_id').value = '';
                ruleSubmitBtn.textContent = 'Add Rule';
                ruleCancelBtn.style.display = 'none';
                showAlert(alertBox, isEdit ? 'Rule updated.' : 'Rule added.', 'success');
                loadRules();
            })
            .catch(function () { showAlert(alertBox, 'Network error while saving.', 'error'); })
            .finally(function () {
                ruleSubmitBtn.disabled = false;
                ruleSubmitBtn.textContent = isEdit ? 'Save Changes' : 'Add Rule';
            });
    });

    deleteCancelBtn.addEventListener('click', function () { deleteModal.style.display = 'none'; pendingDelete = null; });
    deleteConfirmBtn.addEventListener('click', function () {
        if (!pendingDelete) return;
        const current = pendingDelete;
        fetch('routes/tickets.php?action=' + current.actionUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({ id: current.id }),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                deleteModal.style.display = 'none';
                if (data.success) {
                    if (current.type === 'rule') { showAlert(alertBox, 'Rule deleted.', 'success'); loadRules(); }
                    else if (current.type === 'holiday') { showAlert(alertBox, 'Holiday deleted.', 'success'); loadHolidays(); }
                    else { showAlert(alertBox, 'SLA policy deleted.', 'success'); loadSlaPolicies(); }
                } else {
                    showAlert(alertBox, data.message || 'Unable to delete.', 'error');
                }
            })
            .catch(function () {
                deleteModal.style.display = 'none';
                showAlert(alertBox, 'Network error while deleting.', 'error');
            })
            .finally(function () { pendingDelete = null; });
    });

    // ---- SLA Policies ----
    const slaTbody = document.getElementById('slaPoliciesTableBody');
    const slaForm = document.getElementById('slaPolicyForm');
    const slaSubmitBtn = document.getElementById('slaPolicySubmitBtn');
    const slaCancelBtn = document.getElementById('slaPolicyCancelEditBtn');
    const slaCategorySelect = document.getElementById('sla_category_id');
    let slaPolicies = [];

    function populateSlaCategoryDropdown() {
        const placeholder = slaCategorySelect.options[0].outerHTML;
        slaCategorySelect.innerHTML = placeholder + categories.map(function (c) {
            return '<option value="' + c.id + '">' + escapeHtml(c.category_name) + '</option>';
        }).join('');
    }

    function loadSlaPolicies() {
        slaTbody.innerHTML = '<tr><td colspan="6" class="empty-state">Loading SLA policies&hellip;</td></tr>';
        fetch('routes/tickets.php?action=list-sla-policies')
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) { slaTbody.innerHTML = '<tr><td colspan="6" class="empty-state">Unable to load SLA policies.</td></tr>'; return; }
                slaPolicies = data.policies;
                renderSlaPolicies();
            })
            .catch(function () { slaTbody.innerHTML = '<tr><td colspan="6" class="empty-state">Network error.</td></tr>'; });
    }

    function renderSlaPolicies() {
        if (slaPolicies.length === 0) {
            slaTbody.innerHTML = '<tr><td colspan="6" class="empty-state">No SLA policies yet.</td></tr>';
            return;
        }
        slaTbody.innerHTML = slaPolicies.map(function (p) {
            return '<tr>'
                + '<td>' + priorityBadge(p.priority) + '</td>'
                + '<td>' + (p.category_name ? escapeHtml(p.category_name) : '&mdash; all &mdash;') + '</td>'
                + '<td>' + escapeHtml(String(p.first_response_time_minutes)) + '</td>'
                + '<td>' + escapeHtml(String(p.resolution_time_minutes)) + '</td>'
                + '<td>' + (p.is_active == 1 ? 'Yes' : 'No') + '</td>'
                + '<td class="action-links">'
                +   '<a href="#" data-edit-sla="' + p.id + '">Edit</a> '
                +   '<a href="#" data-toggle-sla="' + p.id + '">' + (p.is_active == 1 ? 'Deactivate' : 'Activate') + '</a> '
                +   '<a href="#" data-delete-sla="' + p.id + '">Delete</a>'
                + '</td>'
                + '</tr>';
        }).join('');
    }

    slaTbody.addEventListener('click', function (event) {
        const editLink = event.target.closest('a[data-edit-sla]');
        if (editLink) {
            event.preventDefault();
            const policy = slaPolicies.find(function (p) { return p.id === parseInt(editLink.getAttribute('data-edit-sla'), 10); });
            if (!policy) return;
            document.getElementById('sla_policy_id').value = policy.id;
            document.getElementById('sla_priority').value = policy.priority;
            slaCategorySelect.value = policy.category_id || '';
            document.getElementById('sla_first_response_time_minutes').value = policy.first_response_time_minutes;
            document.getElementById('sla_resolution_time_minutes').value = policy.resolution_time_minutes;
            document.getElementById('sla_is_active').checked = policy.is_active == 1;
            slaSubmitBtn.textContent = 'Save Changes';
            slaCancelBtn.style.display = 'inline-block';
            slaForm.scrollIntoView({ behavior: 'smooth' });
            return;
        }

        const toggleLink = event.target.closest('a[data-toggle-sla]');
        if (toggleLink) {
            event.preventDefault();
            const id = parseInt(toggleLink.getAttribute('data-toggle-sla'), 10);
            const policy = slaPolicies.find(function (p) { return p.id === id; });
            if (!policy) return;
            fetch('routes/tickets.php?action=update-sla-policy', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
                body: JSON.stringify({ id: id, is_active: !(policy.is_active == 1) }),
            })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (data.success) { showAlert(alertBox, 'SLA policy updated.', 'success'); loadSlaPolicies(); }
                    else showAlert(alertBox, data.message || 'Unable to update SLA policy.', 'error');
                })
                .catch(function () { showAlert(alertBox, 'Network error while updating.', 'error'); });
            return;
        }

        const deleteLink = event.target.closest('a[data-delete-sla]');
        if (deleteLink) {
            event.preventDefault();
            const id = parseInt(deleteLink.getAttribute('data-delete-sla'), 10);
            const policy = slaPolicies.find(function (p) { return p.id === id; });
            const label = policy ? ('the "' + escapeHtml(policy.priority) + '" SLA policy') : 'this SLA policy';
            openDeleteModal('sla', id, label, 'delete-sla-policy');
        }
    });

    slaCancelBtn.addEventListener('click', function () {
        slaForm.reset();
        document.getElementById('sla_policy_id').value = '';
        document.getElementById('sla_is_active').checked = true;
        slaSubmitBtn.textContent = 'Add SLA Policy';
        slaCancelBtn.style.display = 'none';
        ['sla_priority', 'sla_category_id', 'sla_first_response_time_minutes', 'sla_resolution_time_minutes', 'sla_general'].forEach(function (f) {
            const el = document.getElementById('err_' + f);
            if (el) el.textContent = '';
        });
    });

    slaForm.addEventListener('submit', function (event) {
        event.preventDefault();
        hideAlert(alertBox);
        ['sla_priority', 'sla_category_id', 'sla_first_response_time_minutes', 'sla_resolution_time_minutes', 'sla_general'].forEach(function (f) {
            const el = document.getElementById('err_' + f);
            if (el) el.textContent = '';
        });

        const policyId = document.getElementById('sla_policy_id').value;
        const values = {
            priority: document.getElementById('sla_priority').value,
            category_id: slaCategorySelect.value || null,
            first_response_time_minutes: document.getElementById('sla_first_response_time_minutes').value,
            resolution_time_minutes: document.getElementById('sla_resolution_time_minutes').value,
            is_active: document.getElementById('sla_is_active').checked,
        };

        const isEdit = !!policyId;
        if (isEdit) values.id = policyId;

        slaSubmitBtn.disabled = true;
        slaSubmitBtn.textContent = isEdit ? 'Saving...' : 'Adding...';

        fetch('routes/tickets.php?action=' + (isEdit ? 'update-sla-policy' : 'create-sla-policy'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify(values),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    if (data.errors) {
                        Object.keys(data.errors).forEach(function (field) {
                            const errorEl = document.getElementById('err_sla_' + field);
                            if (errorEl) errorEl.textContent = data.errors[field];
                        });
                    } else {
                        document.getElementById('err_sla_general').textContent = data.message || 'Unable to save this SLA policy.';
                    }
                    return;
                }
                slaForm.reset();
                document.getElementById('sla_policy_id').value = '';
                document.getElementById('sla_is_active').checked = true;
                slaSubmitBtn.textContent = 'Add SLA Policy';
                slaCancelBtn.style.display = 'none';
                showAlert(alertBox, isEdit ? 'SLA policy updated.' : 'SLA policy added.', 'success');
                loadSlaPolicies();
            })
            .catch(function () { showAlert(alertBox, 'Network error while saving.', 'error'); })
            .finally(function () {
                slaSubmitBtn.disabled = false;
                slaSubmitBtn.textContent = isEdit ? 'Save Changes' : 'Add SLA Policy';
            });
    });

    // ---- Business Hours (Sprint 05, Module 2, Part 2) ----
    const bhAlertBox = document.getElementById('businessHoursAlert');
    const bhForm = document.getElementById('businessHoursForm');
    const bhSubmitBtn = document.getElementById('businessHoursSubmitBtn');
    const bhLunchEnabled = document.getElementById('bh_lunch_break_enabled');
    const bhLunchFields = document.getElementById('bh_lunch_fields');
    const bhWorkingDayBoxes = document.querySelectorAll('#bh_working_days input[type="checkbox"]');

    function toggleLunchFields() {
        bhLunchFields.style.display = bhLunchEnabled.checked ? 'grid' : 'none';
    }
    bhLunchEnabled.addEventListener('change', toggleLunchFields);

    function loadBusinessHours() {
        fetch('routes/tickets.php?action=get-business-hours')
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) return;
                const s = data.settings;
                document.getElementById('bh_is_enabled').checked = s.is_enabled == 1;
                document.getElementById('bh_opening_time').value = (s.opening_time || '09:00:00').slice(0, 5);
                document.getElementById('bh_closing_time').value = (s.closing_time || '18:00:00').slice(0, 5);
                bhLunchEnabled.checked = s.lunch_break_enabled == 1;
                if (s.lunch_start_time) document.getElementById('bh_lunch_start_time').value = s.lunch_start_time.slice(0, 5);
                if (s.lunch_end_time) document.getElementById('bh_lunch_end_time').value = s.lunch_end_time.slice(0, 5);
                toggleLunchFields();

                const workingDays = (data.working_days || []).map(String);
                bhWorkingDayBoxes.forEach(function (box) {
                    box.checked = workingDays.indexOf(box.value) !== -1;
                });
            })
            .catch(function () { showAlert(bhAlertBox, 'Network error while loading business hours.', 'error'); });
    }

    bhForm.addEventListener('submit', function (event) {
        event.preventDefault();
        hideAlert(bhAlertBox);
        ['bh_opening_time', 'bh_closing_time', 'bh_working_days', 'bh_lunch_start_time', 'bh_lunch_end_time', 'bh_general'].forEach(function (f) {
            document.getElementById('err_' + f).textContent = '';
        });

        const workingDays = Array.prototype.filter.call(bhWorkingDayBoxes, function (box) { return box.checked; })
            .map(function (box) { return parseInt(box.value, 10); });

        const values = {
            is_enabled: document.getElementById('bh_is_enabled').checked,
            opening_time: document.getElementById('bh_opening_time').value,
            closing_time: document.getElementById('bh_closing_time').value,
            lunch_break_enabled: bhLunchEnabled.checked,
            lunch_start_time: bhLunchEnabled.checked ? document.getElementById('bh_lunch_start_time').value : '',
            lunch_end_time: bhLunchEnabled.checked ? document.getElementById('bh_lunch_end_time').value : '',
            working_days: workingDays,
        };

        bhSubmitBtn.disabled = true;
        bhSubmitBtn.textContent = 'Saving...';

        fetch('routes/tickets.php?action=save-business-hours', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify(values),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    if (data.errors) {
                        Object.keys(data.errors).forEach(function (field) {
                            const errorEl = document.getElementById('err_bh_' + field);
                            if (errorEl) errorEl.textContent = data.errors[field];
                        });
                    }
                    document.getElementById('err_bh_general').textContent = data.message || 'Unable to save business hours.';
                    return;
                }
                showAlert(bhAlertBox, 'Business hours saved.', 'success');
            })
            .catch(function () { showAlert(bhAlertBox, 'Network error while saving.', 'error'); })
            .finally(function () {
                bhSubmitBtn.disabled = false;
                bhSubmitBtn.textContent = 'Save Business Hours';
            });
    });

    // ---- Holidays (Sprint 05, Module 2, Part 2) ----
    const holidayTbody = document.getElementById('holidaysTableBody');
    const holidayForm = document.getElementById('holidayForm');
    const holidaySubmitBtn = document.getElementById('holidaySubmitBtn');
    const holidayCancelBtn = document.getElementById('holidayCancelEditBtn');
    let holidays = [];

    function loadHolidays() {
        holidayTbody.innerHTML = '<tr><td colspan="4" class="empty-state">Loading holidays&hellip;</td></tr>';
        fetch('routes/tickets.php?action=list-holidays')
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) { holidayTbody.innerHTML = '<tr><td colspan="4" class="empty-state">Unable to load holidays.</td></tr>'; return; }
                holidays = data.holidays;
                renderHolidays();
            })
            .catch(function () { holidayTbody.innerHTML = '<tr><td colspan="4" class="empty-state">Network error.</td></tr>'; });
    }

    function renderHolidays() {
        if (holidays.length === 0) {
            holidayTbody.innerHTML = '<tr><td colspan="4" class="empty-state">No holidays yet.</td></tr>';
            return;
        }
        holidayTbody.innerHTML = holidays.map(function (h) {
            return '<tr>'
                + '<td>' + escapeHtml(h.holiday_name) + '</td>'
                + '<td>' + escapeHtml(h.holiday_date) + '</td>'
                + '<td>' + escapeHtml(h.description || '\u2014') + '</td>'
                + '<td class="action-links"><a href="#" data-edit-holiday="' + h.id + '">Edit</a> <a href="#" data-delete-holiday="' + h.id + '">Delete</a></td>'
                + '</tr>';
        }).join('');
    }

    holidayTbody.addEventListener('click', function (event) {
        const editLink = event.target.closest('a[data-edit-holiday]');
        if (editLink) {
            event.preventDefault();
            const holiday = holidays.find(function (h) { return h.id === parseInt(editLink.getAttribute('data-edit-holiday'), 10); });
            if (!holiday) return;
            document.getElementById('holiday_id').value = holiday.id;
            document.getElementById('holiday_name').value = holiday.holiday_name;
            document.getElementById('holiday_date').value = holiday.holiday_date;
            document.getElementById('holiday_description').value = holiday.description || '';
            holidaySubmitBtn.textContent = 'Save Changes';
            holidayCancelBtn.style.display = 'inline-block';
            holidayForm.scrollIntoView({ behavior: 'smooth' });
            return;
        }
        const deleteLink = event.target.closest('a[data-delete-holiday]');
        if (deleteLink) {
            event.preventDefault();
            const id = parseInt(deleteLink.getAttribute('data-delete-holiday'), 10);
            const holiday = holidays.find(function (h) { return h.id === id; });
            openDeleteModal('holiday', id, 'holiday "' + escapeHtml(holiday ? holiday.holiday_name : '') + '"', 'delete-holiday');
        }
    });

    holidayCancelBtn.addEventListener('click', function () {
        holidayForm.reset();
        document.getElementById('holiday_id').value = '';
        holidaySubmitBtn.textContent = 'Add Holiday';
        holidayCancelBtn.style.display = 'none';
    });

    holidayForm.addEventListener('submit', function (event) {
        event.preventDefault();
        hideAlert(alertBox);
        ['holiday_name', 'holiday_date', 'holiday_general'].forEach(function (f) {
            document.getElementById('err_' + f).textContent = '';
        });

        const holidayId = document.getElementById('holiday_id').value;
        const values = {
            holiday_name: document.getElementById('holiday_name').value.trim(),
            holiday_date: document.getElementById('holiday_date').value,
            description: document.getElementById('holiday_description').value.trim(),
        };

        const isEdit = !!holidayId;
        if (isEdit) values.id = holidayId;

        holidaySubmitBtn.disabled = true;
        holidaySubmitBtn.textContent = isEdit ? 'Saving...' : 'Adding...';

        fetch('routes/tickets.php?action=' + (isEdit ? 'update-holiday' : 'create-holiday'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify(values),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    if (data.errors) {
                        Object.keys(data.errors).forEach(function (field) {
                            const errorEl = document.getElementById('err_' + field);
                            if (errorEl) errorEl.textContent = data.errors[field];
                        });
                    }
                    document.getElementById('err_holiday_general').textContent = data.message || 'Unable to save this holiday.';
                    return;
                }
                holidayForm.reset();
                document.getElementById('holiday_id').value = '';
                holidaySubmitBtn.textContent = 'Add Holiday';
                holidayCancelBtn.style.display = 'none';
                showAlert(alertBox, isEdit ? 'Holiday updated.' : 'Holiday added.', 'success');
                loadHolidays();
            })
            .catch(function () { showAlert(alertBox, 'Network error while saving.', 'error'); })
            .finally(function () {
                holidaySubmitBtn.disabled = false;
                holidaySubmitBtn.textContent = isEdit ? 'Save Changes' : 'Add Holiday';
            });
    });

    // ---- Resolution Workflow (Sprint 05, Module 3, Part 3) ----
    const rsAlertBox = document.getElementById('resolutionSettingsAlert');
    const rsForm = document.getElementById('resolutionSettingsForm');
    const rsSubmitBtn = document.getElementById('resolutionSettingsSubmitBtn');

    function loadResolutionSettings() {
        if (!rsForm) return;
        fetch('routes/tickets.php?action=get-resolution-settings')
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) return;
                const s = data.settings;
                document.getElementById('rs_auto_close_enabled').checked = s.auto_close_enabled == 1;
                document.getElementById('rs_auto_close_days').value = s.auto_close_days;
                document.getElementById('rs_reopen_window_days').value = s.reopen_window_days;
            })
            .catch(function () { showAlert(rsAlertBox, 'Network error while loading resolution settings.', 'error'); });
    }

    if (rsForm) {
        rsForm.addEventListener('submit', function (event) {
            event.preventDefault();
            hideAlert(rsAlertBox);
            ['rs_auto_close_days', 'rs_reopen_window_days', 'rs_general'].forEach(function (f) {
                document.getElementById('err_' + f).textContent = '';
            });

            const values = {
                auto_close_enabled: document.getElementById('rs_auto_close_enabled').checked,
                auto_close_days: document.getElementById('rs_auto_close_days').value,
                reopen_window_days: document.getElementById('rs_reopen_window_days').value,
            };

            rsSubmitBtn.disabled = true;
            rsSubmitBtn.textContent = 'Saving...';

            fetch('routes/tickets.php?action=save-resolution-settings', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
                body: JSON.stringify(values),
            })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (!data.success) {
                        document.getElementById('err_rs_general').textContent = data.message || 'Unable to save resolution settings.';
                        return;
                    }
                    showAlert(rsAlertBox, 'Resolution settings saved.', 'success');
                })
                .catch(function () { showAlert(rsAlertBox, 'Network error while saving.', 'error'); })
                .finally(function () {
                    rsSubmitBtn.disabled = false;
                    rsSubmitBtn.textContent = 'Save Resolution Settings';
                });
        });
    }

    loadCategories();
    loadRules();
    loadSlaPolicies();
    loadBusinessHours();
    loadHolidays();
    loadResolutionSettings();
}

/* -----------------------------------------------------------------------
   Sprint 05, Module 2, Part 4 — SLA Compliance Reports page
   ----------------------------------------------------------------------- */
function formatReportMinutes(minutes) {
    if (minutes === null || minutes === undefined) return '\u2014';
    const abs = Math.abs(minutes);
    const hours = Math.floor(abs / 60);
    const mins = abs % 60;
    return (hours > 0 ? hours + 'h ' : '') + mins + 'm';
}

function formatReportPercent(value) {
    return (value === null || value === undefined) ? '\u2014' : value + '%';
}

function initTicketReportsPage() {
    const grid = document.getElementById('reportSummaryGrid');
    if (!grid) return;

    const periodFilter = document.getElementById('reportPeriodFilter');
    const fromInput = document.getElementById('reportFromDate');
    const toInput = document.getElementById('reportToDate');
    const exportBtn = document.getElementById('reportExportBtn');
    const complianceBody = document.getElementById('complianceTableBody');
    const agentBody = document.getElementById('agentPerformanceTableBody');

    function currentParams() {
        const params = new URLSearchParams({ period: periodFilter.value });
        if (periodFilter.value === 'custom') {
            if (fromInput.value) params.set('from', fromInput.value);
            if (toInput.value) params.set('to', toInput.value);
        }
        return params;
    }

    function renderCompliance(report) {
        document.getElementById('statTotalTickets').textContent = String(report.total_tickets);
        document.getElementById('statCompliance').textContent = formatReportPercent(report.compliance_percent);
        document.getElementById('statBreach').textContent = formatReportPercent(report.breach_percent);
        document.getElementById('statAvgResponse').textContent = formatReportMinutes(report.avg_first_response_minutes);
        document.getElementById('statAvgResolution').textContent = formatReportMinutes(report.avg_resolution_minutes);

        complianceBody.innerHTML = '<tr>'
            + '<td>' + report.total_tickets + '</td>'
            + '<td>' + report.evaluated_tickets + '</td>'
            + '<td>' + report.tickets_within_sla + '</td>'
            + '<td>' + report.tickets_outside_sla + '</td>'
            + '<td>' + formatReportPercent(report.compliance_percent) + '</td>'
            + '<td>' + formatReportPercent(report.breach_percent) + '</td>'
            + '</tr>';
    }

    function renderAgents(agents) {
        if (!agents || agents.length === 0) {
            agentBody.innerHTML = '<tr><td colspan="7" class="empty-state">No tickets in this range.</td></tr>';
            return;
        }
        agentBody.innerHTML = agents.map(function (a) {
            return '<tr>'
                + '<td>' + escapeHtml(a.agent_name) + '</td>'
                + '<td>' + a.tickets_assigned + '</td>'
                + '<td>' + a.tickets_resolved + '</td>'
                + '<td>' + a.sla_met + '</td>'
                + '<td>' + a.sla_breached + '</td>'
                + '<td>' + formatReportMinutes(a.avg_first_response_minutes) + '</td>'
                + '<td>' + formatReportMinutes(a.avg_resolution_minutes) + '</td>'
                + '</tr>';
        }).join('');
    }

    function load() {
        complianceBody.innerHTML = '<tr><td colspan="6" class="empty-state">Loading&hellip;</td></tr>';
        agentBody.innerHTML = '<tr><td colspan="7" class="empty-state">Loading&hellip;</td></tr>';

        const params = currentParams();

        fetch('routes/tickets.php?action=get-sla-compliance-report&' + params.toString())
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    complianceBody.innerHTML = '<tr><td colspan="6" class="empty-state">Unable to load report.</td></tr>';
                    return;
                }
                renderCompliance(data.report);
            })
            .catch(function () { complianceBody.innerHTML = '<tr><td colspan="6" class="empty-state">Network error while loading report.</td></tr>'; });

        fetch('routes/tickets.php?action=get-agent-performance-report&' + params.toString())
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    agentBody.innerHTML = '<tr><td colspan="7" class="empty-state">Unable to load report.</td></tr>';
                    return;
                }
                renderAgents(data.agents);
            })
            .catch(function () { agentBody.innerHTML = '<tr><td colspan="7" class="empty-state">Network error while loading report.</td></tr>'; });
    }

    periodFilter.addEventListener('change', function () {
        const isCustom = periodFilter.value === 'custom';
        fromInput.style.display = isCustom ? '' : 'none';
        toInput.style.display = isCustom ? '' : 'none';
        if (!isCustom || (fromInput.value && toInput.value)) load();
    });
    fromInput.addEventListener('change', function () { if (fromInput.value && toInput.value) load(); });
    toInput.addEventListener('change', function () { if (fromInput.value && toInput.value) load(); });

    exportBtn.addEventListener('click', function (event) {
        event.preventDefault();
        window.location.href = 'routes/tickets.php?action=export-sla-report&' + currentParams().toString();
    });

    load();
}

/* -----------------------------------------------------------------------
   Sprint 05, Module 2, Part 5 — SLA Dashboard & Monitoring page.
   Same fetch/render/filter conventions as initTicketReportsPage() above:
   reads filters, calls the three dashboard endpoints, re-renders on
   filter change or Refresh click. No polling/WebSocket — a manual
   refresh (or page reload) is the "live" mechanism, per spec.
   ----------------------------------------------------------------------- */
function initSlaDashboardPage() {
    const grid = document.getElementById('dashSummaryGrid');
    if (!grid) return;

    const agentFilter = document.getElementById('dashAgentFilter');
    const priorityFilter = document.getElementById('dashPriorityFilter');
    const categoryFilter = document.getElementById('dashCategoryFilter');
    const fromInput = document.getElementById('dashFromDate');
    const toInput = document.getElementById('dashToDate');
    const refreshBtn = document.getElementById('dashRefreshBtn');
    const lastUpdatedEl = document.getElementById('dashLastUpdated');
    const nearBreachBody = document.getElementById('nearBreachTableBody');
    const breachedBody = document.getElementById('breachedTableBody');

    // Agent dropdown, same source/shape as the ticket form's Assigned To select.
    fetch('routes/tickets.php?action=list-users')
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.success) return;
            agentFilter.innerHTML = '<option value="">All agents</option>' + data.users.map(function (u) {
                return '<option value="' + u.id + '">' + escapeHtml(u.name) + '</option>';
            }).join('');
        });

    // Category dropdown, same source/shape as the ticket form's Category select.
    fetch('routes/tickets.php?action=list-categories')
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.success) return;
            categoryFilter.innerHTML = '<option value="">All categories</option>' + data.categories.map(function (c) {
                return '<option value="' + c.id + '">' + escapeHtml(c.category_name) + '</option>';
            }).join('');
        });

    function currentParams() {
        const params = new URLSearchParams();
        if (agentFilter.value) params.set('agent', agentFilter.value);
        if (priorityFilter.value) params.set('priority', priorityFilter.value);
        if (categoryFilter.value) params.set('category_id', categoryFilter.value);
        if (fromInput.value) params.set('from', fromInput.value);
        if (toInput.value) params.set('to', toInput.value);
        return params;
    }

    function renderSummary(summary) {
        document.getElementById('statOpenTickets').textContent = String(summary.total_open_tickets);
        document.getElementById('statActivePolicies').textContent = String(summary.active_sla_policies);
        document.getElementById('statHealthy').textContent = String(summary.healthy_tickets);
        document.getElementById('statWarning').textContent = String(summary.warning_tickets);
        document.getElementById('statBreached').textContent = String(summary.breached_tickets);
        document.getElementById('statTodayCompliance').textContent = formatReportPercent(summary.today_compliance_percent);
        document.getElementById('statAvgResponse').textContent = formatReportMinutes(summary.avg_first_response_minutes);
        document.getElementById('statAvgResolution').textContent = formatReportMinutes(summary.avg_resolution_minutes);
    }

    function renderNearBreach(tickets) {
        if (!tickets || tickets.length === 0) {
            nearBreachBody.innerHTML = '<tr><td colspan="7" class="empty-state">No tickets approaching SLA breach.</td></tr>';
            return;
        }
        nearBreachBody.innerHTML = tickets.map(function (t) {
            return '<tr>'
                + '<td><a href="index.php?route=tickets/view&id=' + t.id + '">#' + t.id + '</a></td>'
                + '<td>' + escapeHtml(t.subject) + '</td>'
                + '<td>' + priorityBadge(t.priority) + '</td>'
                + '<td>' + escapeHtml(t.assigned_to_name || 'Unassigned') + '</td>'
                + '<td>' + formatRemainingTime(t.remaining_response_minutes) + '</td>'
                + '<td>' + formatRemainingTime(t.remaining_resolution_minutes) + '</td>'
                + '<td>' + slaStatusBadge(t.sla_status) + '</td>'
                + '</tr>';
        }).join('');
    }

    function renderBreached(tickets) {
        if (!tickets || tickets.length === 0) {
            breachedBody.innerHTML = '<tr><td colspan="7" class="empty-state">No breached tickets right now.</td></tr>';
            return;
        }
        breachedBody.innerHTML = tickets.map(function (t) {
            return '<tr>'
                + '<td><a href="index.php?route=tickets/view&id=' + t.id + '">#' + t.id + '</a></td>'
                + '<td>' + escapeHtml(t.subject) + '</td>'
                + '<td>' + (t.response_breached ? 'Yes' : 'No') + '</td>'
                + '<td>' + (t.resolution_breached ? 'Yes' : 'No') + '</td>'
                + '<td>' + escapeHtml(t.assigned_to_name || 'Unassigned') + '</td>'
                + '<td>' + priorityBadge(t.priority) + '</td>'
                + '<td>' + formatReportMinutes(t.time_since_breach_minutes) + '</td>'
                + '</tr>';
        }).join('');
    }

    function load() {
        grid.querySelectorAll('.report-stat').forEach(function (el) { el.textContent = '\u2026'; });
        nearBreachBody.innerHTML = '<tr><td colspan="7" class="empty-state">Loading&hellip;</td></tr>';
        breachedBody.innerHTML = '<tr><td colspan="7" class="empty-state">Loading&hellip;</td></tr>';

        const params = currentParams().toString();
        const qs = params ? '&' + params : '';

        fetch('routes/tickets.php?action=get-sla-dashboard-summary' + qs)
            .then(function (r) { return r.json(); })
            .then(function (data) { if (data.success) renderSummary(data.summary); })
            .catch(function () {});

        fetch('routes/tickets.php?action=get-near-breach-tickets' + qs)
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) { nearBreachBody.innerHTML = '<tr><td colspan="7" class="empty-state">Unable to load data.</td></tr>'; return; }
                renderNearBreach(data.tickets);
            })
            .catch(function () { nearBreachBody.innerHTML = '<tr><td colspan="7" class="empty-state">Network error.</td></tr>'; });

        fetch('routes/tickets.php?action=get-breached-tickets' + qs)
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) { breachedBody.innerHTML = '<tr><td colspan="7" class="empty-state">Unable to load data.</td></tr>'; return; }
                renderBreached(data.tickets);
            })
            .catch(function () { breachedBody.innerHTML = '<tr><td colspan="7" class="empty-state">Network error.</td></tr>'; });

        lastUpdatedEl.textContent = 'Last updated: ' + new Date().toLocaleTimeString();
    }

    agentFilter.addEventListener('change', load);
    priorityFilter.addEventListener('change', load);
    categoryFilter.addEventListener('change', load);
    fromInput.addEventListener('change', load);
    toInput.addEventListener('change', load);
    refreshBtn.addEventListener('click', function (event) {
        event.preventDefault();
        load();
    });

    load();
}
