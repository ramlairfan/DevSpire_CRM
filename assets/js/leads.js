/**
 * assets/js/leads.js
 *
 * Sprint 03, Module 4 — Lead Capture & Auto-Routing Engine.
 *
 * Vanilla JS, same conventions as assets/js/crm.js: fetch() against
 * routes/leads.php, CSRF token read from #csrf_token. Relies on
 * csrfToken(), showAlert(), hideAlert(), showErrors(), clearErrors(),
 * escapeHtml() from assets/js/app.js. Self-contained — does not
 * depend on crm.js.
 */

document.addEventListener('DOMContentLoaded', function () {
    initLeadsList();
    initLeadForm();
    initLeadViewPage();
    initLeadDeleteModal();
    initRoutingSettings();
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

function leadStatusBadge(status) {
    const map = { new: 'pending', contacted: 'pending', qualified: 'active', disqualified: 'suspended', converted: 'active' };
    const cls = map[status] || 'pending';
    return '<span class="status-badge status-' + cls + '">' + escapeHtml(status) + '</span>';
}

/* -----------------------------------------------------------------------
   Lead List page
   ----------------------------------------------------------------------- */
function initLeadsList() {
    const tbody = document.getElementById('leadsTableBody');
    if (!tbody) return;

    const searchInput = document.getElementById('leadSearchInput');
    const statusFilter = document.getElementById('leadStatusFilter');
    const controlsEl = document.getElementById('leadsPaginationControls');
    const summaryEl = document.getElementById('leadsPaginationSummary');

    let currentPage = 1;
    const perPage = 25;

    function load(page) {
        currentPage = page || 1;
        tbody.innerHTML = '<tr><td colspan="8" class="empty-state">Loading leads&hellip;</td></tr>';

        const params = new URLSearchParams({ page: String(currentPage), per_page: String(perPage) });
        if (searchInput.value.trim()) params.set('search', searchInput.value.trim());
        if (statusFilter.value) params.set('status', statusFilter.value);

        fetch('routes/leads.php?action=list-leads&' + params.toString())
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    tbody.innerHTML = '<tr><td colspan="8" class="empty-state">Unable to load leads.</td></tr>';
                    return;
                }
                renderRows(data.leads);
                renderPaginationBar(controlsEl, summaryEl, data.total, data.page, data.per_page, load);
            })
            .catch(function () { tbody.innerHTML = '<tr><td colspan="8" class="empty-state">Network error while loading leads.</td></tr>'; });
    }

    function renderRows(leads) {
        if (!leads || leads.length === 0) {
            tbody.innerHTML = '<tr><td colspan="8" class="empty-state">No leads found.</td></tr>';
            return;
        }
        tbody.innerHTML = leads.map(function (l) {
            const name = (l.first_name + ' ' + (l.last_name || '')).trim();
            return '<tr>'
                + '<td><a href="index.php?route=leads/view&id=' + l.id + '">' + escapeHtml(name) + '</a></td>'
                + '<td>' + escapeHtml(l.company || '\u2014') + '</td>'
                + '<td>' + escapeHtml(l.email || '\u2014') + '</td>'
                + '<td>' + escapeHtml(l.phone || '\u2014') + '</td>'
                + '<td>' + escapeHtml(l.source) + '</td>'
                + '<td>' + leadStatusBadge(l.status) + '</td>'
                + '<td>' + escapeHtml(l.assigned_to_name || 'Unassigned') + '</td>'
                + '<td class="action-links"><a href="index.php?route=leads/view&id=' + l.id + '">View</a></td>'
                + '</tr>';
        }).join('');
    }

    searchInput.addEventListener('input', debounce(function () { load(1); }, 350));
    statusFilter.addEventListener('change', function () { load(1); });

    load(1);
}

/* -----------------------------------------------------------------------
   Lead Create / Edit form
   ----------------------------------------------------------------------- */
function initLeadForm() {
    const form = document.getElementById('leadForm');
    if (!form) return;

    const alertBox = document.getElementById('formAlert');
    const submitBtn = document.getElementById('leadSubmitBtn');
    const mode = form.getAttribute('data-mode');

    const assignedSelect = document.getElementById('assigned_to');
    if (assignedSelect) {
        fetch('routes/leads.php?action=list-users')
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
            first_name: document.getElementById('first_name').value.trim(),
            last_name: document.getElementById('last_name').value.trim(),
            email: document.getElementById('email').value.trim(),
            phone: document.getElementById('phone').value.trim(),
            company: document.getElementById('company').value.trim(),
            message: document.getElementById('message').value.trim(),
        };

        const isEdit = mode === 'edit';
        let action;

        if (isEdit) {
            values.id = form.getAttribute('data-lead-id');
            values.status = document.getElementById('status').value;
            values.assigned_to = document.getElementById('assigned_to').value || null;
            action = 'update-lead';
        } else {
            values.source = document.getElementById('source').value;
            action = 'create-lead';
        }

        if (!values.first_name || values.first_name.length < 2) {
            showErrors({ first_name: 'First name is required (min 2 characters).' });
            return;
        }
        if (!isEdit && !values.email && !values.phone) {
            showErrors({ email: 'Either an email or a phone number is required.' });
            return;
        }

        submitBtn.disabled = true;
        submitBtn.textContent = isEdit ? 'Saving...' : 'Creating...';

        fetch('routes/leads.php?action=' + action, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify(values),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    if (data.errors) showErrors(data.errors);
                    showAlert(alertBox, data.message || 'Unable to save this lead.', 'error');
                    return;
                }
                window.location.href = 'index.php?route=leads/view&id=' + encodeURIComponent(data.lead.id);
            })
            .catch(function () { showAlert(alertBox, 'Network error. Please try again.', 'error'); })
            .finally(function () {
                submitBtn.disabled = false;
                submitBtn.textContent = isEdit ? 'Save Changes' : 'Create Lead';
            });
    });
}

/* -----------------------------------------------------------------------
   Lead View page: Convert + Timeline
   ----------------------------------------------------------------------- */
function initLeadViewPage() {
    const container = document.getElementById('leadActivityTimeline');
    const convertBtn = document.getElementById('convertLeadBtn');

    if (container) {
        const leadId = container.getAttribute('data-lead-id');
        const list = document.getElementById('leadTimelineList');

        const ACTION_ICONS = {
            'Lead Captured': '\u2735',
            'Lead Auto-Routed': '\u2192',
            'Lead Reassigned': '\u2192',
            'Lead Updated': '\u270E',
            'Lead Converted': '\u2713',
            'Lead Deleted': '\u2716',
        };
        function iconFor(a) { return ACTION_ICONS[a] || '\u2022'; }
        function formatDate(value) {
            const d = new Date(value.replace(' ', 'T'));
            if (isNaN(d.getTime())) return escapeHtml(value);
            return d.toLocaleDateString(undefined, { day: '2-digit', month: 'short', year: 'numeric' })
                + ' at ' + d.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });
        }

        fetch('routes/leads.php?action=get-lead-timeline&id=' + encodeURIComponent(leadId))
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success || !data.timeline || data.timeline.length === 0) {
                    list.innerHTML = '<li class="empty-state">No activity recorded for this lead yet.</li>';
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

    if (convertBtn) {
        const modal = document.getElementById('convertLeadModal');
        const createDealCheckbox = document.getElementById('convert_create_deal');
        const dealFields = document.getElementById('convertDealFields');
        const dealValueInput = document.getElementById('convert_deal_value');
        const cancelBtn = document.getElementById('convertCancelBtn');
        const confirmBtn = document.getElementById('convertConfirmBtn');
        const alertBox = document.getElementById('formAlert');

        convertBtn.addEventListener('click', function () { modal.style.display = 'flex'; });
        cancelBtn.addEventListener('click', function () { modal.style.display = 'none'; });
        createDealCheckbox.addEventListener('change', function () {
            dealFields.style.display = createDealCheckbox.checked ? 'block' : 'none';
        });

        confirmBtn.addEventListener('click', function () {
            const payload = {
                id: convertBtn.getAttribute('data-lead-id'),
                create_deal: createDealCheckbox.checked,
                deal_value: createDealCheckbox.checked ? dealValueInput.value : null,
            };

            fetch('routes/leads.php?action=convert-lead', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
                body: JSON.stringify(payload),
            })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    modal.style.display = 'none';
                    if (data.success) {
                        window.location.reload();
                    } else {
                        showAlert(alertBox, data.message || 'Unable to convert this lead.', 'error');
                    }
                })
                .catch(function () {
                    modal.style.display = 'none';
                    showAlert(alertBox, 'Network error while converting.', 'error');
                });
        });
    }
}

function initLeadDeleteModal() {
    const deleteBtn = document.getElementById('deleteLeadBtn');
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
        fetch('routes/leads.php?action=delete-lead', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({ id: deleteBtn.getAttribute('data-id') }),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                modal.style.display = 'none';
                if (data.success) {
                    window.location.href = 'index.php?route=leads';
                } else {
                    showAlert(alertBox, data.message || 'Unable to delete this lead.', 'error');
                }
            })
            .catch(function () {
                modal.style.display = 'none';
                showAlert(alertBox, 'Network error while deleting.', 'error');
            });
    });
}

/* -----------------------------------------------------------------------
   Routing Settings page: API key + Rules CRUD
   ----------------------------------------------------------------------- */
function initRoutingSettings() {
    const keyInput = document.getElementById('lead_api_key');
    if (!keyInput) return;

    const alertBox = document.getElementById('formAlert');
    const regenerateBtn = document.getElementById('regenerateKeyBtn');
    const exampleEl = document.getElementById('captureExample');

    function renderExample(key) {
        exampleEl.textContent = 'POST routes/leads.php?action=capture-lead\nContent-Type: application/json\n\n{\n  "tenant_key": "' + key + '",\n  "first_name": "Jane",\n  "email": "jane@example.com",\n  "source": "website"\n}';
    }

    function loadKey() {
        fetch('routes/leads.php?action=get-api-key')
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.success) {
                    keyInput.value = data.lead_api_key || '';
                    renderExample(data.lead_api_key || '');
                }
            });
    }

    regenerateBtn.addEventListener('click', function () {
        fetch('routes/leads.php?action=regenerate-api-key', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({}),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.success) {
                    keyInput.value = data.lead_api_key;
                    renderExample(data.lead_api_key);
                    showAlert(alertBox, 'Key regenerated. The old key no longer works.', 'success');
                } else {
                    showAlert(alertBox, data.message || 'Unable to regenerate the key.', 'error');
                }
            })
            .catch(function () { showAlert(alertBox, 'Network error while regenerating the key.', 'error'); });
    });

    loadKey();

    // Rules table
    const tbody = document.getElementById('rulesTableBody');
    const form = document.getElementById('ruleForm');
    const submitBtn = document.getElementById('ruleSubmitBtn');
    const cancelEditBtn = document.getElementById('ruleCancelEditBtn');
    const assigneeSelect = document.getElementById('assign_to_user_id');

    const deleteModal = document.getElementById('deleteConfirmModal');
    const deleteModalBody = document.getElementById('deleteModalBody');
    const deleteCancelBtn = document.getElementById('deleteModalCancelBtn');
    const deleteConfirmBtn = document.getElementById('deleteModalConfirmBtn');

    let rules = [];
    let deleteTargetId = null;

    fetch('routes/leads.php?action=list-users')
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.success) return;
            assigneeSelect.innerHTML = data.users.map(function (u) {
                return '<option value="' + u.id + '">' + escapeHtml(u.name) + '</option>';
            }).join('');
        });

    function loadRules() {
        tbody.innerHTML = '<tr><td colspan="6" class="empty-state">Loading rules&hellip;</td></tr>';
        fetch('routes/leads.php?action=list-routing-rules')
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    tbody.innerHTML = '<tr><td colspan="6" class="empty-state">Unable to load rules.</td></tr>';
                    return;
                }
                rules = data.rules;
                renderRules();
            })
            .catch(function () { tbody.innerHTML = '<tr><td colspan="6" class="empty-state">Network error while loading rules.</td></tr>'; });
    }

    function renderRules() {
        if (rules.length === 0) {
            tbody.innerHTML = '<tr><td colspan="6" class="empty-state">No routing rules yet — unmatched leads go to round-robin.</td></tr>';
            return;
        }
        const fieldLabels = { source: 'Source =', company: 'Company contains', email_domain: 'Email domain =' };
        tbody.innerHTML = rules.map(function (r) {
            return '<tr>'
                + '<td>' + r.priority + '</td>'
                + '<td>' + escapeHtml(r.rule_name) + '</td>'
                + '<td>' + escapeHtml(fieldLabels[r.match_field] || r.match_field) + ' "' + escapeHtml(r.match_value) + '"</td>'
                + '<td>' + escapeHtml(r.assign_to_user_name) + '</td>'
                + '<td>' + (r.is_active == 1 ? 'Yes' : 'No') + '</td>'
                + '<td class="action-links"><a href="#" data-edit="' + r.id + '">Edit</a> <a href="#" data-delete="' + r.id + '">Delete</a></td>'
                + '</tr>';
        }).join('');
    }

    tbody.addEventListener('click', function (event) {
        const editLink = event.target.closest('a[data-edit]');
        if (editLink) {
            event.preventDefault();
            startEdit(parseInt(editLink.getAttribute('data-edit'), 10));
            return;
        }
        const deleteLink = event.target.closest('a[data-delete]');
        if (deleteLink) {
            event.preventDefault();
            deleteTargetId = parseInt(deleteLink.getAttribute('data-delete'), 10);
            const rule = rules.find(function (r) { return r.id === deleteTargetId; });
            deleteModalBody.innerHTML = '<p>Delete rule "' + escapeHtml(rule ? rule.rule_name : '') + '"?</p>';
            deleteModal.style.display = 'flex';
        }
    });

    function startEdit(ruleId) {
        const rule = rules.find(function (r) { return r.id === ruleId; });
        if (!rule) return;
        document.getElementById('rule_id').value = rule.id;
        document.getElementById('rule_name').value = rule.rule_name;
        document.getElementById('match_field').value = rule.match_field;
        document.getElementById('match_value').value = rule.match_value;
        assigneeSelect.value = rule.assign_to_user_id;
        document.getElementById('priority').value = rule.priority;
        document.getElementById('is_active').checked = rule.is_active == 1;
        submitBtn.textContent = 'Save Changes';
        cancelEditBtn.style.display = 'inline-block';
        form.scrollIntoView({ behavior: 'smooth' });
    }

    cancelEditBtn.addEventListener('click', function () {
        form.reset();
        document.getElementById('rule_id').value = '';
        submitBtn.textContent = 'Add Rule';
        cancelEditBtn.style.display = 'none';
        clearErrors(form);
    });

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        clearErrors(form);
        hideAlert(alertBox);

        const ruleId = document.getElementById('rule_id').value;
        const values = {
            rule_name: document.getElementById('rule_name').value.trim(),
            match_field: document.getElementById('match_field').value,
            match_value: document.getElementById('match_value').value.trim(),
            assign_to_user_id: assigneeSelect.value,
            priority: document.getElementById('priority').value,
            is_active: document.getElementById('is_active').checked,
        };

        const isEdit = !!ruleId;
        if (isEdit) values.id = ruleId;

        submitBtn.disabled = true;
        submitBtn.textContent = isEdit ? 'Saving...' : 'Adding...';

        fetch('routes/leads.php?action=' + (isEdit ? 'update-routing-rule' : 'create-routing-rule'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify(values),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    showAlert(alertBox, data.message || 'Unable to save this rule.', 'error');
                    return;
                }
                form.reset();
                document.getElementById('rule_id').value = '';
                submitBtn.textContent = 'Add Rule';
                cancelEditBtn.style.display = 'none';
                showAlert(alertBox, isEdit ? 'Rule updated.' : 'Rule added.', 'success');
                loadRules();
            })
            .catch(function () { showAlert(alertBox, 'Network error while saving.', 'error'); })
            .finally(function () {
                submitBtn.disabled = false;
                submitBtn.textContent = isEdit ? 'Save Changes' : 'Add Rule';
            });
    });

    deleteCancelBtn.addEventListener('click', function () { deleteModal.style.display = 'none'; });
    deleteConfirmBtn.addEventListener('click', function () {
        fetch('routes/leads.php?action=delete-routing-rule', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({ id: deleteTargetId }),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                deleteModal.style.display = 'none';
                if (data.success) {
                    showAlert(alertBox, 'Rule deleted.', 'success');
                    loadRules();
                } else {
                    showAlert(alertBox, data.message || 'Unable to delete this rule.', 'error');
                }
            })
            .catch(function () {
                deleteModal.style.display = 'none';
                showAlert(alertBox, 'Network error while deleting.', 'error');
            });
    });

    loadRules();
}
