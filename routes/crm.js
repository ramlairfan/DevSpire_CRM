/**
 * assets/js/crm.js
 *
 * Sprint 02, Module 3 (CRM-2.1) Part 2 — Contact & Account Management UI.
 *
 * Vanilla JS, same conventions as assets/js/app.js and assets/js/billing.js:
 * fetch() against the existing JSON API in routes/crm.php, CSRF token read
 * from the page's #csrf_token field, PHP/services/* remain the real source
 * of truth for validation and business rules (this only drives the UI).
 *
 * Relies on csrfToken(), showAlert(), hideAlert(), showErrors(), clearErrors(),
 * and escapeHtml() already defined in app.js, which every CRM page loads
 * before this file.
 *
 * No client-side pagination: every list page always re-fetches
 * routes/crm.php?action=list-accounts / list-contacts for the requested
 * page/search/status from the server (Part 1's backend pagination), and
 * renders whatever total/page/per_page it returns.
 */

document.addEventListener('DOMContentLoaded', function () {
    initAccountsList();
    initContactsList();
    initAccountForm();
    initContactForm();
    initDeleteModal();
    initDuplicateModal();
    initAccountRelatedContacts();
    initContactTimeline();
});

/* -----------------------------------------------------------------------
   Shared: debounce helper for search inputs
   ----------------------------------------------------------------------- */
function debounce(fn, wait) {
    let timer = null;
    return function () {
        const args = arguments;
        clearTimeout(timer);
        timer = setTimeout(function () { fn.apply(null, args); }, wait);
    };
}

/* -----------------------------------------------------------------------
   Shared: pagination bar renderer
   ----------------------------------------------------------------------- */
function renderPagination(controlsEl, summaryEl, total, page, perPage, onPage) {
    const totalPages = Math.max(1, Math.ceil(total / perPage));
    page = Math.min(Math.max(1, page), totalPages);

    const startRecord = total === 0 ? 0 : (page - 1) * perPage + 1;
    const endRecord = Math.min(total, page * perPage);
    summaryEl.textContent = total === 0
        ? 'No records found.'
        : 'Showing ' + startRecord + '-' + endRecord + ' of ' + total + ' records';

    controlsEl.innerHTML = '';

    function makeButton(label, targetPage, opts) {
        opts = opts || {};
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.textContent = label;
        if (opts.active) btn.classList.add('active');
        if (opts.disabled) btn.disabled = true;
        btn.addEventListener('click', function () {
            if (!opts.disabled && !opts.active) onPage(targetPage);
        });
        return btn;
    }

    controlsEl.appendChild(makeButton('Prev', page - 1, { disabled: page <= 1 }));

    const windowSize = 2;
    const pages = new Set([1, totalPages]);
    for (let p = page - windowSize; p <= page + windowSize; p++) {
        if (p >= 1 && p <= totalPages) pages.add(p);
    }
    const sorted = Array.from(pages).sort(function (a, b) { return a - b; });

    let lastRendered = 0;
    sorted.forEach(function (p) {
        if (p - lastRendered > 1) {
            const ellipsis = document.createElement('span');
            ellipsis.textContent = '…';
            ellipsis.style.padding = '0 4px';
            controlsEl.appendChild(ellipsis);
        }
        controlsEl.appendChild(makeButton(String(p), p, { active: p === page }));
        lastRendered = p;
    });

    controlsEl.appendChild(makeButton('Next', page + 1, { disabled: page >= totalPages }));
}

/* -----------------------------------------------------------------------
   Account Profile: Related Contacts (searchable + paginated)
   Sprint 02, Module 3 (CRM-2.1) Part 3 — reuses the exact same
   list-contacts endpoint as the main Contact List page, just scoped
   to this account_id. No new backend endpoint; same tenant isolation
   and pagination the endpoint already enforces.
   ----------------------------------------------------------------------- */
function initAccountRelatedContacts() {
    const container = document.getElementById('accountRelatedContacts');
    if (!container) return;

    const accountId = container.getAttribute('data-account-id');
    const tbody = document.getElementById('accountContactsTableBody');
    const searchInput = document.getElementById('accountContactsSearchInput');
    const controlsEl = document.getElementById('accountContactsPaginationControls');
    const summaryEl = document.getElementById('accountContactsPaginationSummary');

    let currentPage = 1;
    const perPage = 10;

    function load(page) {
        currentPage = page || 1;
        tbody.innerHTML = '<tr><td colspan="6" class="empty-state">Loading contacts&hellip;</td></tr>';

        const params = new URLSearchParams({
            page: String(currentPage),
            per_page: String(perPage),
            account_id: accountId,
        });
        if (searchInput.value.trim()) params.set('search', searchInput.value.trim());

        fetch('routes/crm.php?action=list-contacts&' + params.toString())
            .then(function (response) { return response.json(); })
            .then(function (data) {
                if (!data.success) {
                    tbody.innerHTML = '<tr><td colspan="6" class="empty-state">Unable to load contacts.</td></tr>';
                    return;
                }
                renderRows(data.contacts);
                renderPagination(controlsEl, summaryEl, data.total, data.page, data.per_page, load);
            })
            .catch(function () {
                tbody.innerHTML = '<tr><td colspan="6" class="empty-state">Network error while loading contacts.</td></tr>';
            });
    }

    function renderRows(contacts) {
        if (!contacts || contacts.length === 0) {
            tbody.innerHTML = '<tr><td colspan="6" class="empty-state">No contacts linked to this account yet.</td></tr>';
            return;
        }

        tbody.innerHTML = contacts.map(function (c) {
            const fullName = (c.first_name + ' ' + c.last_name).trim();
            return '<tr>'
                + '<td><a href="index.php?route=contacts/view&id=' + encodeURIComponent(c.id) + '">' + escapeHtml(fullName) + '</a></td>'
                + '<td>' + escapeHtml(c.job_title || '—') + '</td>'
                + '<td>' + escapeHtml(c.email || '—') + '</td>'
                + '<td>' + escapeHtml(c.phone || '—') + '</td>'
                + '<td>' + statusBadge(c.status) + '</td>'
                + '<td class="action-links"><a href="index.php?route=contacts/view&id=' + encodeURIComponent(c.id) + '">View</a></td>'
                + '</tr>';
        }).join('');
    }

    searchInput.addEventListener('input', debounce(function () { load(1); }, 350));

    load(1);
}

/**
 * Sprint 03, Module 1 — Contact Activity Timeline.
 *
 * Same fetch/render shape as initAccountRelatedContacts(): reads the
 * contact id off the container's data attribute, hits the read-only
 * routes/crm.php?action=get-contact-timeline endpoint, and renders
 * whatever comes back. No pagination — a single contact's history is
 * expected to stay small; can be added later if that stops being true.
 */
function initContactTimeline() {
    const container = document.getElementById('contactActivityTimeline');
    if (!container) return;

    const contactId = container.getAttribute('data-contact-id');
    const list = document.getElementById('contactTimelineList');

    const ACTION_ICONS = {
        'Contact Created': '✚',
        'Contact Updated': '✎',
        'Contact Deleted': '✖',
        'Relationship Created': '🔗',
        'Relationship Updated': '🔗',
        'Relationship Removed': '⛓',
        'Duplicate Detected': '⚠',
        'Duplicate Override': '⚠',
    };

    function iconFor(action) {
        return ACTION_ICONS[action] || '•';
    }

    function formatDate(value) {
        const d = new Date(value.replace(' ', 'T'));
        if (isNaN(d.getTime())) return escapeHtml(value);
        return d.toLocaleDateString(undefined, { day: '2-digit', month: 'short', year: 'numeric' })
            + ' at ' + d.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });
    }

    fetch('routes/crm.php?action=get-contact-timeline&id=' + encodeURIComponent(contactId))
        .then(function (response) { return response.json(); })
        .then(function (data) {
            if (!data.success) {
                list.innerHTML = '<li class="empty-state">Unable to load activity for this contact.</li>';
                return;
            }
            renderTimeline(data.timeline);
        })
        .catch(function () {
            list.innerHTML = '<li class="empty-state">Network error while loading activity.</li>';
        });

    function renderTimeline(events) {
        if (!events || events.length === 0) {
            list.innerHTML = '<li class="empty-state">No activity recorded for this contact yet.</li>';
            return;
        }

        list.innerHTML = events.map(function (e) {
            return '<li class="timeline-item">'
                + '<span class="timeline-icon">' + iconFor(e.action) + '</span>'
                + '<div class="timeline-body">'
                +   '<div class="timeline-action">' + escapeHtml(e.action) + '</div>'
                +   (e.description ? '<div class="timeline-description">' + escapeHtml(e.description) + '</div>' : '')
                +   '<div class="timeline-meta">' + escapeHtml(e.actor_name) + ' &middot; ' + formatDate(e.created_at) + '</div>'
                + '</div>'
                + '</li>';
        }).join('');
    }
}

function statusBadge(status) {
    const safe = escapeHtml(status || 'active');
    return '<span class="status-badge status-' + safe + '">' + safe + '</span>';
}

/**
 * Sprint 02, Module 3 (CRM-2.1) Part 3 — shared create/update submit
 * flow for the Account and Contact forms. Handles the normal success/
 * validation-error path, and the "possible duplicate" path (HTTP 409,
 * body.duplicate === true): opens the shared duplicate-warning modal
 * with the matched record(s); if the user picks "Continue Anyway",
 * resubmits the exact same values with override_duplicate=true so the
 * service bypasses its own check and logs a "Duplicate Override"
 * event instead. "Cancel" just closes the dialog — the form and
 * everything the user typed stay exactly as they were.
 *
 * @param {Object} opts
 * @param {string} opts.action      routes/crm.php action name
 * @param {Object} opts.values      request body (mutated in place to
 *                                   add override_duplicate on retry)
 * @param {HTMLButtonElement} opts.submitBtn
 * @param {HTMLElement} opts.alertBox
 * @param {string} opts.busyText
 * @param {string} opts.idleText
 * @param {'account'|'contact'} opts.entityLabel
 * @param {(body: Object) => void} opts.onSuccess
 */
function submitEntityForm(opts) {
    opts.submitBtn.disabled = true;
    opts.submitBtn.textContent = opts.busyText;

    return fetch('routes/crm.php?action=' + opts.action, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
        body: JSON.stringify(opts.values),
    })
        .then(function (response) { return response.json().then(function (data) { return { status: response.status, body: data }; }); })
        .then(function (result) {
            if (result.body.success) {
                opts.onSuccess(result.body);
                return;
            }

            if (result.status === 409 && result.body.duplicate) {
                openDuplicateModal(opts.entityLabel, result.body.duplicates || [], function () {
                    opts.values.override_duplicate = true;
                    submitEntityForm(opts);
                });
                return;
            }

            if (result.body.errors) {
                showErrors(result.body.errors);
            }
            showAlert(opts.alertBox, result.body.message || 'Unable to save this record.', 'error');
        })
        .catch(function () {
            showAlert(opts.alertBox, 'Network error. Please try again.', 'error');
        })
        .finally(function () {
            opts.submitBtn.disabled = false;
            opts.submitBtn.textContent = opts.idleText;
        });
}

/* -----------------------------------------------------------------------
   Account List page
   ----------------------------------------------------------------------- */
function initAccountsList() {
    const tbody = document.getElementById('accountsTableBody');
    if (!tbody) return;

    const searchInput = document.getElementById('accountSearchInput');
    const statusFilter = document.getElementById('accountStatusFilter');
    const controlsEl = document.getElementById('accountsPaginationControls');
    const summaryEl = document.getElementById('accountsPaginationSummary');
    const alertBox = document.getElementById('formAlert');

    let currentPage = 1;
    const perPage = 10;

    function load(page) {
        currentPage = page || 1;
        tbody.innerHTML = '<tr><td colspan="9" class="empty-state">Loading accounts&hellip;</td></tr>';

        const params = new URLSearchParams({
            page: String(currentPage),
            per_page: String(perPage),
        });
        if (searchInput.value.trim()) params.set('search', searchInput.value.trim());
        if (statusFilter.value) params.set('status', statusFilter.value);

        fetch('routes/crm.php?action=list-accounts&' + params.toString())
            .then(function (response) { return response.json(); })
            .then(function (data) {
                if (!data.success) {
                    tbody.innerHTML = '<tr><td colspan="9" class="empty-state">Unable to load accounts.</td></tr>';
                    return;
                }
                renderRows(data.accounts);
                renderPagination(controlsEl, summaryEl, data.total, data.page, data.per_page, load);
            })
            .catch(function () {
                tbody.innerHTML = '<tr><td colspan="9" class="empty-state">Network error while loading accounts.</td></tr>';
            });
    }

    function renderRows(accounts) {
        if (!accounts || accounts.length === 0) {
            tbody.innerHTML = '<tr><td colspan="9" class="empty-state">No accounts found.</td></tr>';
            return;
        }

        tbody.innerHTML = accounts.map(function (a) {
            const created = a.created_at ? new Date(a.created_at.replace(' ', 'T')).toLocaleDateString() : '—';
            return '<tr>'
                + '<td><a href="index.php?route=accounts/view&id=' + encodeURIComponent(a.id) + '">' + escapeHtml(a.company_name) + '</a></td>'
                + '<td>' + escapeHtml(a.industry || '—') + '</td>'
                + '<td>' + escapeHtml(a.phone || '—') + '</td>'
                + '<td>' + escapeHtml(a.email || '—') + '</td>'
                + '<td>' + (a.website ? '<a href="' + escapeHtml(a.website) + '" target="_blank" rel="noopener noreferrer">' + escapeHtml(a.website) + '</a>' : '—') + '</td>'
                + '<td>' + statusBadge(a.status) + '</td>'
                + '<td>' + (typeof a.contacts_count === 'number' ? a.contacts_count : 0) + '</td>'
                + '<td>' + created + '</td>'
                + '<td class="action-links">'
                +   '<a href="index.php?route=accounts/view&id=' + encodeURIComponent(a.id) + '">View</a>'
                +   '<a href="index.php?route=accounts/edit&id=' + encodeURIComponent(a.id) + '">Edit</a>'
                +   '<button type="button" class="action-danger" data-type="account" data-id="' + encodeURIComponent(a.id) + '" data-name="' + escapeHtml(a.company_name) + '">Delete</button>'
                + '</td>'
                + '</tr>';
        }).join('');
    }

    tbody.addEventListener('click', function (event) {
        const btn = event.target.closest('button[data-type="account"]');
        if (!btn) return;
        openDeleteModal('account', btn.getAttribute('data-id'), btn.getAttribute('data-name'), function () {
            load(currentPage);
        });
    });

    searchInput.addEventListener('input', debounce(function () { load(1); }, 350));
    statusFilter.addEventListener('change', function () { load(1); });

    hideAlert(alertBox);
    load(1);
}

/* -----------------------------------------------------------------------
   Contact List page
   ----------------------------------------------------------------------- */
function initContactsList() {
    const tbody = document.getElementById('contactsTableBody');
    if (!tbody) return;

    const searchInput = document.getElementById('contactSearchInput');
    const statusFilter = document.getElementById('contactStatusFilter');
    const controlsEl = document.getElementById('contactsPaginationControls');
    const summaryEl = document.getElementById('contactsPaginationSummary');
    const alertBox = document.getElementById('formAlert');

    let currentPage = 1;
    const perPage = 10;

    function load(page) {
        currentPage = page || 1;
        tbody.innerHTML = '<tr><td colspan="8" class="empty-state">Loading contacts&hellip;</td></tr>';

        const params = new URLSearchParams({
            page: String(currentPage),
            per_page: String(perPage),
        });
        if (searchInput.value.trim()) params.set('search', searchInput.value.trim());
        if (statusFilter.value) params.set('status', statusFilter.value);

        fetch('routes/crm.php?action=list-contacts&' + params.toString())
            .then(function (response) { return response.json(); })
            .then(function (data) {
                if (!data.success) {
                    tbody.innerHTML = '<tr><td colspan="8" class="empty-state">Unable to load contacts.</td></tr>';
                    return;
                }
                renderRows(data.contacts);
                renderPagination(controlsEl, summaryEl, data.total, data.page, data.per_page, load);
            })
            .catch(function () {
                tbody.innerHTML = '<tr><td colspan="8" class="empty-state">Network error while loading contacts.</td></tr>';
            });
    }

    function renderRows(contacts) {
        if (!contacts || contacts.length === 0) {
            tbody.innerHTML = '<tr><td colspan="8" class="empty-state">No contacts found.</td></tr>';
            return;
        }

        tbody.innerHTML = contacts.map(function (c) {
            const fullName = (c.first_name + ' ' + c.last_name).trim();
            return '<tr>'
                + '<td><a href="index.php?route=contacts/view&id=' + encodeURIComponent(c.id) + '">' + escapeHtml(fullName) + '</a></td>'
                + '<td>' + escapeHtml(c.account_name || '—') + '</td>'
                + '<td>' + escapeHtml(c.email || '—') + '</td>'
                + '<td>' + escapeHtml(c.phone || '—') + '</td>'
                + '<td>' + escapeHtml(c.mobile || '—') + '</td>'
                + '<td>' + escapeHtml(c.job_title || '—') + '</td>'
                + '<td>' + statusBadge(c.status) + '</td>'
                + '<td class="action-links">'
                +   '<a href="index.php?route=contacts/view&id=' + encodeURIComponent(c.id) + '">View</a>'
                +   '<a href="index.php?route=contacts/edit&id=' + encodeURIComponent(c.id) + '">Edit</a>'
                +   '<button type="button" class="action-danger" data-type="contact" data-id="' + encodeURIComponent(c.id) + '" data-name="' + escapeHtml(fullName) + '">Delete</button>'
                + '</td>'
                + '</tr>';
        }).join('');
    }

    tbody.addEventListener('click', function (event) {
        const btn = event.target.closest('button[data-type="contact"]');
        if (!btn) return;
        openDeleteModal('contact', btn.getAttribute('data-id'), btn.getAttribute('data-name'), function () {
            load(currentPage);
        });
    });

    searchInput.addEventListener('input', debounce(function () { load(1); }, 350));
    statusFilter.addEventListener('change', function () { load(1); });

    hideAlert(alertBox);
    load(1);
}

/* -----------------------------------------------------------------------
   Account create/edit form
   ----------------------------------------------------------------------- */
function initAccountForm() {
    const form = document.getElementById('accountForm');
    if (!form) return;

    const submitBtn = document.getElementById('accountSubmitBtn');
    const alertBox = document.getElementById('formAlert');
    const mode = form.getAttribute('data-mode');

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        clearErrors(form);
        hideAlert(alertBox);

        const values = {
            company_name: form.company_name.value.trim(),
            industry: form.industry.value.trim(),
            website: form.website.value.trim(),
            phone: form.phone.value.trim(),
            email: form.email.value.trim(),
            billing_address: form.billing_address.value.trim(),
            shipping_address: form.shipping_address.value.trim(),
            city: form.city.value.trim(),
            state: form.state.value.trim(),
            country: form.country.value.trim(),
            postal_code: form.postal_code.value.trim(),
            notes: form.notes.value.trim(),
            status: form.status.value,
        };

        const clientErrors = {};
        if (!values.company_name || values.company_name.length < 2) {
            clientErrors.company_name = 'Company name is required (min 2 characters).';
        }
        if (Object.keys(clientErrors).length > 0) {
            showErrors(clientErrors);
            return;
        }

        const isEdit = mode === 'edit';
        const action = isEdit ? 'update-account' : 'create-account';
        if (isEdit) {
            values.id = form.getAttribute('data-account-id');
        }

        submitEntityForm({
            action: action,
            values: values,
            submitBtn: submitBtn,
            alertBox: alertBox,
            busyText: isEdit ? 'Saving...' : 'Creating...',
            idleText: isEdit ? 'Save Changes' : 'Create Account',
            entityLabel: 'account',
            onSuccess: function (body) {
                window.location.href = 'index.php?route=accounts/view&id=' + encodeURIComponent(body.account.id);
            },
        });
    });
}

/* -----------------------------------------------------------------------
   Contact create/edit form (with searchable Linked Account field)
   ----------------------------------------------------------------------- */
function initContactForm() {
    const form = document.getElementById('contactForm');
    if (!form) return;

    initAccountAutocomplete();

    const submitBtn = document.getElementById('contactSubmitBtn');
    const alertBox = document.getElementById('formAlert');
    const mode = form.getAttribute('data-mode');

    // "+ Add Contact for this Account" quick action (Account Details page)
    // pre-fills the Linked Account field from ?account_id= on create.
    if (mode === 'create') {
        const params = new URLSearchParams(window.location.search);
        const presetAccountId = params.get('account_id');
        if (presetAccountId) {
            fetch('routes/crm.php?action=get-account&id=' + encodeURIComponent(presetAccountId))
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (data.success) {
                        document.getElementById('account_id').value = data.account.id;
                        document.getElementById('account_search').value = data.account.company_name;
                    }
                })
                .catch(function () { /* ignore — form still works without a preset */ });
        }
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        clearErrors(form);
        hideAlert(alertBox);

        const accountIdRaw = document.getElementById('account_id').value.trim();

        const values = {
            first_name: form.first_name.value.trim(),
            last_name: form.last_name.value.trim(),
            email: form.email.value.trim(),
            phone: form.phone.value.trim(),
            mobile: form.mobile.value.trim(),
            job_title: form.job_title.value.trim(),
            notes: form.notes.value.trim(),
            status: form.status.value,
            account_id: accountIdRaw === '' ? null : accountIdRaw,
        };

        const clientErrors = {};
        if (!values.first_name || values.first_name.length < 2) {
            clientErrors.first_name = 'First name is required (min 2 characters).';
        }
        if (!values.last_name || values.last_name.length < 2) {
            clientErrors.last_name = 'Last name is required (min 2 characters).';
        }
        if (Object.keys(clientErrors).length > 0) {
            showErrors(clientErrors);
            return;
        }

        const isEdit = mode === 'edit';
        const action = isEdit ? 'update-contact' : 'create-contact';
        if (isEdit) {
            values.id = form.getAttribute('data-contact-id');
        }

        submitEntityForm({
            action: action,
            values: values,
            submitBtn: submitBtn,
            alertBox: alertBox,
            busyText: isEdit ? 'Saving...' : 'Creating...',
            idleText: isEdit ? 'Save Changes' : 'Create Contact',
            entityLabel: 'contact',
            onSuccess: function (body) {
                window.location.href = 'index.php?route=contacts/view&id=' + encodeURIComponent(body.contact.id);
            },
        });
    });
}

/**
 * Searchable "Linked Account" field. Reuses the existing, already tenant-
 * scoped list-accounts endpoint (GET routes/crm.php?action=list-accounts)
 * as the autocomplete source — no new backend endpoint, and results can
 * never include another tenant's accounts because that endpoint always
 * resolves tenant_id from Session::tenantId() server-side.
 */
function initAccountAutocomplete() {
    const searchInput = document.getElementById('account_search');
    const hiddenInput = document.getElementById('account_id');
    const resultsEl = document.getElementById('accountAutocompleteResults');
    if (!searchInput || !hiddenInput || !resultsEl) return;

    function closeResults() {
        resultsEl.classList.remove('open');
        resultsEl.innerHTML = '';
    }

    function search(term) {
        const params = new URLSearchParams({ page: '1', per_page: '8' });
        if (term) params.set('search', term);

        fetch('routes/crm.php?action=list-accounts&' + params.toString())
            .then(function (response) { return response.json(); })
            .then(function (data) {
                if (!data.success) { closeResults(); return; }
                renderResults(data.accounts || []);
            })
            .catch(function () { closeResults(); });
    }

    function renderResults(accounts) {
        if (accounts.length === 0) {
            resultsEl.innerHTML = '<div class="no-results">No matching accounts.</div>';
            resultsEl.classList.add('open');
            return;
        }

        resultsEl.innerHTML = accounts.map(function (a) {
            return '<div data-id="' + escapeHtml(String(a.id)) + '" data-name="' + escapeHtml(a.company_name) + '">' + escapeHtml(a.company_name) + '</div>';
        }).join('') + '<div data-id="" data-name="">— Clear selection —</div>';

        resultsEl.classList.add('open');
    }

    searchInput.addEventListener('input', debounce(function () {
        hiddenInput.value = '';
        search(searchInput.value.trim());
    }, 300));

    searchInput.addEventListener('focus', function () {
        search(searchInput.value.trim());
    });

    resultsEl.addEventListener('click', function (event) {
        const row = event.target.closest('div[data-id]');
        if (!row) return;
        hiddenInput.value = row.getAttribute('data-id');
        searchInput.value = row.getAttribute('data-name');
        closeResults();
    });

    document.addEventListener('click', function (event) {
        if (event.target !== searchInput && !resultsEl.contains(event.target)) {
            closeResults();
        }
    });
}

/* -----------------------------------------------------------------------
   Shared delete-confirmation modal (Account List, Contact List, Account
   Details, Contact Details).
   ----------------------------------------------------------------------- */
let deleteModalContext = null;

function initDeleteModal() {
    const modal = document.getElementById('deleteConfirmModal');
    if (!modal) return;

    const confirmBtn = document.getElementById('deleteModalConfirmBtn');
    const cancelBtn = document.getElementById('deleteModalCancelBtn');

    // Detail-page delete buttons (Account/Contact view pages) redirect to
    // the list on success instead of reloading a table.
    const detailDeleteBtn = document.getElementById('deleteAccountBtn') || document.getElementById('deleteContactBtn');
    if (detailDeleteBtn) {
        detailDeleteBtn.addEventListener('click', function () {
            const redirect = detailDeleteBtn.getAttribute('data-redirect');
            openDeleteModal(
                detailDeleteBtn.getAttribute('data-type'),
                detailDeleteBtn.getAttribute('data-id'),
                detailDeleteBtn.getAttribute('data-name'),
                function () { window.location.href = redirect; }
            );
        });
    }

    confirmBtn.addEventListener('click', function () {
        if (!deleteModalContext) return;

        const { type, id, onSuccess } = deleteModalContext;
        const action = type === 'account' ? 'delete-account' : 'delete-contact';

        confirmBtn.disabled = true;
        confirmBtn.textContent = 'Deleting...';

        fetch('routes/crm.php?action=' + action, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({ id: id }),
        })
            .then(function (response) { return response.json().then(function (data) { return { status: response.status, body: data }; }); })
            .then(function (result) {
                modal.style.display = 'none';
                if (result.body.success) {
                    onSuccess();
                    return;
                }
                const alertBox = document.getElementById('formAlert');
                if (alertBox) {
                    showAlert(alertBox, result.body.message || 'Unable to delete this record.', 'error');
                }
            })
            .catch(function () {
                modal.style.display = 'none';
                const alertBox = document.getElementById('formAlert');
                if (alertBox) {
                    showAlert(alertBox, 'Network error. Please try again.', 'error');
                }
            })
            .finally(function () {
                confirmBtn.disabled = false;
                confirmBtn.textContent = 'Delete';
            });
    });

    cancelBtn.addEventListener('click', function () {
        modal.style.display = 'none';
        deleteModalContext = null;
    });
}

function openDeleteModal(type, id, name, onSuccess) {
    const modal = document.getElementById('deleteConfirmModal');
    const title = document.getElementById('deleteModalTitle');
    const body = document.getElementById('deleteModalBody');
    if (!modal) return;

    deleteModalContext = { type: type, id: id, onSuccess: onSuccess };
    title.textContent = 'Delete ' + (type === 'account' ? 'Account' : 'Contact') + '?';
    body.innerHTML = '<p>Are you sure you want to delete <strong>' + escapeHtml(name || '') + '</strong>? This action cannot be undone.</p>';
    modal.style.display = 'flex';
}

/* -----------------------------------------------------------------------
   Shared duplicate-warning modal (Account form, Contact form).
   ----------------------------------------------------------------------- */
let duplicateModalContext = null;

function initDuplicateModal() {
    const modal = document.getElementById('duplicateWarningModal');
    if (!modal) return;

    const continueBtn = document.getElementById('duplicateModalContinueBtn');
    const cancelBtn = document.getElementById('duplicateModalCancelBtn');

    continueBtn.addEventListener('click', function () {
        modal.style.display = 'none';
        const context = duplicateModalContext;
        duplicateModalContext = null;
        if (context && context.onContinue) {
            context.onContinue();
        }
    });

    cancelBtn.addEventListener('click', function () {
        modal.style.display = 'none';
        duplicateModalContext = null;
    });
}

/**
 * @param {'account'|'contact'} entityLabel
 * @param {Array} duplicates Rows shaped like AccountService::findDuplicates()
 *                            / ContactService::findDuplicates() (id,
 *                            company_name or first_name/last_name,
 *                            matched_on: string[]).
 * @param {() => void} onContinue Called if the user picks "Continue Anyway".
 */
function openDuplicateModal(entityLabel, duplicates, onContinue) {
    const modal = document.getElementById('duplicateWarningModal');
    const body = document.getElementById('duplicateModalBody');
    if (!modal) return;

    duplicateModalContext = { onContinue: onContinue };

    const fieldLabels = { company_name: 'Company Name', website: 'Website', email: 'Email', phone: 'Phone' };

    const rows = duplicates.map(function (d) {
        const label = entityLabel === 'account'
            ? (d.company_name || ('Account #' + d.id))
            : ((d.first_name || '') + ' ' + (d.last_name || '')).trim() || ('Contact #' + d.id);
        const matched = (d.matched_on || []).map(function (f) { return fieldLabels[f] || f; }).join(', ');
        return '<li><strong>' + escapeHtml(label) + '</strong> — matches on ' + escapeHtml(matched) + '</li>';
    }).join('');

    body.innerHTML = '<p>An existing ' + entityLabel + ' looks like a match for what you entered:</p>'
        + '<ul style="margin:8px 0 12px 20px; padding:0;">' + rows + '</ul>'
        + '<p>You can save this anyway as a new, separate record, or cancel and review your entry — nothing you typed will be lost.</p>';

    modal.style.display = 'flex';
}
