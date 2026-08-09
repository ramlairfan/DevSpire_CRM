/**
 * assets/js/email_templates.js
 *
 * Sprint 06, Module 1, Part 2 — Email Template System (Admin UI).
 *
 * Vanilla JS, same conventions as assets/js/crm.js: fetch() against
 * routes/crm.php's JSON API, CSRF token read from the page's
 * #csrf_token field, PHP/services/EmailTemplateService.php remains
 * the real source of truth for validation and business rules (this
 * only drives the UI). Relies on csrfToken(), showAlert(), hideAlert(),
 * showErrors(), clearErrors(), and escapeHtml() from app.js, which
 * every page that loads this file also loads.
 *
 * No client-side pagination: the list page always re-fetches
 * routes/crm.php?action=list-email-templates for the requested
 * page/search/status from the server, same as Account/Contact lists.
 */

document.addEventListener('DOMContentLoaded', function () {
    initTemplatesList();
    initTemplateForm();
    initTemplateDeleteModal();
});

/* -----------------------------------------------------------------------
   Shared: debounce + pagination (same shape as crm.js's; kept local so
   this file has no load-order dependency on crm.js, which most pages
   loading this file never include).
   ----------------------------------------------------------------------- */
function debounce(fn, wait) {
    let timer = null;
    return function () {
        const args = arguments;
        clearTimeout(timer);
        timer = setTimeout(function () { fn.apply(null, args); }, wait);
    };
}

function renderPagination(controlsEl, summaryEl, total, page, perPage, onPage) {
    const totalPages = Math.max(1, Math.ceil(total / perPage));
    const start = total === 0 ? 0 : (page - 1) * perPage + 1;
    const end = Math.min(total, page * perPage);

    summaryEl.textContent = total === 0 ? 'No results' : ('Showing ' + start + '-' + end + ' of ' + total);

    controlsEl.innerHTML = '';
    if (totalPages <= 1) return;

    const prevBtn = document.createElement('button');
    prevBtn.type = 'button';
    prevBtn.textContent = 'Prev';
    prevBtn.disabled = page <= 1;
    prevBtn.addEventListener('click', function () { onPage(page - 1); });
    controlsEl.appendChild(prevBtn);

    const pageLabel = document.createElement('span');
    pageLabel.textContent = ' Page ' + page + ' of ' + totalPages + ' ';
    controlsEl.appendChild(pageLabel);

    const nextBtn = document.createElement('button');
    nextBtn.type = 'button';
    nextBtn.textContent = 'Next';
    nextBtn.disabled = page >= totalPages;
    nextBtn.addEventListener('click', function () { onPage(page + 1); });
    controlsEl.appendChild(nextBtn);
}

function statusBadge(isActive) {
    const active = Number(isActive) === 1;
    return '<span class="status-badge status-' + (active ? 'active' : 'inactive') + '">' + (active ? 'Active' : 'Inactive') + '</span>';
}

/* -----------------------------------------------------------------------
   Template List page
   ----------------------------------------------------------------------- */
function initTemplatesList() {
    const tbody = document.getElementById('templatesTableBody');
    if (!tbody) return;

    const searchInput = document.getElementById('templateSearchInput');
    const statusFilter = document.getElementById('templateStatusFilter');
    const controlsEl = document.getElementById('templatesPaginationControls');
    const summaryEl = document.getElementById('templatesPaginationSummary');
    const alertBox = document.getElementById('formAlert');

    let currentPage = 1;
    const perPage = 10;

    function load(page) {
        currentPage = page || 1;
        tbody.innerHTML = '<tr><td colspan="5" class="empty-state">Loading templates&hellip;</td></tr>';

        const params = new URLSearchParams({
            page: String(currentPage),
            per_page: String(perPage),
        });
        if (searchInput.value.trim()) params.set('search', searchInput.value.trim());
        if (statusFilter.value) params.set('status', statusFilter.value);

        fetch('routes/crm.php?action=list-email-templates&' + params.toString())
            .then(function (response) { return response.json(); })
            .then(function (data) {
                if (!data.success) {
                    tbody.innerHTML = '<tr><td colspan="5" class="empty-state">Unable to load templates.</td></tr>';
                    return;
                }
                renderRows(data.templates);
                renderPagination(controlsEl, summaryEl, data.total, data.page, data.per_page, load);
            })
            .catch(function () {
                tbody.innerHTML = '<tr><td colspan="5" class="empty-state">Network error while loading templates.</td></tr>';
            });
    }

    function renderRows(templates) {
        if (!templates || templates.length === 0) {
            tbody.innerHTML = '<tr><td colspan="5" class="empty-state">No email templates found.</td></tr>';
            return;
        }

        tbody.innerHTML = templates.map(function (t) {
            const created = t.created_at ? new Date(t.created_at.replace(' ', 'T')).toLocaleDateString() : '—';
            const toggleAction = Number(t.is_active) === 1 ? 'deactivate' : 'activate';
            const toggleLabel = Number(t.is_active) === 1 ? 'Deactivate' : 'Activate';
            return '<tr>'
                + '<td>' + escapeHtml(t.template_name) + '</td>'
                + '<td>' + escapeHtml(t.email_subject) + '</td>'
                + '<td>' + statusBadge(t.is_active) + '</td>'
                + '<td>' + created + '</td>'
                + '<td class="action-links">'
                +   '<a href="index.php?route=email-templates/edit&id=' + encodeURIComponent(t.id) + '">Edit</a>'
                +   '<button type="button" class="action-toggle" data-toggle-action="' + toggleAction + '" data-id="' + encodeURIComponent(t.id) + '">' + toggleLabel + '</button>'
                +   '<button type="button" class="action-danger" data-type="email-template" data-id="' + encodeURIComponent(t.id) + '" data-name="' + escapeHtml(t.template_name) + '">Delete</button>'
                + '</td>'
                + '</tr>';
        }).join('');
    }

    tbody.addEventListener('click', function (event) {
        const deleteBtn = event.target.closest('button[data-type="email-template"]');
        if (deleteBtn) {
            openTemplateDeleteModal(deleteBtn.getAttribute('data-id'), deleteBtn.getAttribute('data-name'), function () {
                load(currentPage);
            });
            return;
        }

        const toggleBtn = event.target.closest('button.action-toggle');
        if (toggleBtn) {
            const action = toggleBtn.getAttribute('data-toggle-action');
            const id = toggleBtn.getAttribute('data-id');
            toggleBtn.disabled = true;

            fetch('routes/crm.php?action=' + action + '-email-template', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
                body: JSON.stringify({ id: id }),
            })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (!data.success) {
                        showAlert(alertBox, data.message || 'Unable to update this template.', 'error');
                        return;
                    }
                    load(currentPage);
                })
                .catch(function () {
                    showAlert(alertBox, 'Network error. Please try again.', 'error');
                })
                .finally(function () {
                    toggleBtn.disabled = false;
                });
        }
    });

    searchInput.addEventListener('input', debounce(function () { load(1); }, 350));
    statusFilter.addEventListener('change', function () { load(1); });

    hideAlert(alertBox);
    load(1);
}

/* -----------------------------------------------------------------------
   Template Create/Edit form
   ----------------------------------------------------------------------- */
function initTemplateForm() {
    const form = document.getElementById('emailTemplateForm');
    if (!form) return;

    const submitBtn = document.getElementById('emailTemplateSubmitBtn');
    const alertBox = document.getElementById('formAlert');
    const mode = form.getAttribute('data-mode');

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        clearErrors(form);
        hideAlert(alertBox);

        const values = {
            template_name: form.template_name.value.trim(),
            email_subject: form.email_subject.value.trim(),
            email_body: form.email_body.value.trim(),
            is_active: form.is_active.value === '1',
        };

        const clientErrors = {};
        if (!values.template_name) {
            clientErrors.template_name = 'Template name is required.';
        }
        if (!values.email_subject) {
            clientErrors.email_subject = 'Subject is required.';
        }
        if (!values.email_body) {
            clientErrors.email_body = 'Email body is required.';
        }
        if (Object.keys(clientErrors).length > 0) {
            showErrors(clientErrors);
            return;
        }

        const isEdit = mode === 'edit';
        const action = isEdit ? 'update-email-template' : 'create-email-template';
        if (isEdit) {
            values.id = form.getAttribute('data-template-id');
        }

        submitBtn.disabled = true;
        submitBtn.textContent = isEdit ? 'Saving...' : 'Creating...';

        fetch('routes/crm.php?action=' + action, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify(values),
        })
            .then(function (response) { return response.json().then(function (data) { return { status: response.status, body: data }; }); })
            .then(function (result) {
                if (result.body.success) {
                    window.location.href = 'index.php?route=email-templates';
                    return;
                }
                if (result.body.errors) {
                    showErrors(result.body.errors);
                }
                showAlert(alertBox, result.body.message || 'Unable to save this template.', 'error');
            })
            .catch(function () {
                showAlert(alertBox, 'Network error. Please try again.', 'error');
            })
            .finally(function () {
                submitBtn.disabled = false;
                submitBtn.textContent = isEdit ? 'Save Changes' : 'Create Template';
            });
    });
}

/* -----------------------------------------------------------------------
   Delete-confirmation modal (self-contained: this page never loads
   crm.js, so it wires the shared #deleteConfirmModal markup itself).
   ----------------------------------------------------------------------- */
let templateDeleteContext = null;

function initTemplateDeleteModal() {
    const modal = document.getElementById('deleteConfirmModal');
    if (!modal) return;

    const confirmBtn = document.getElementById('deleteModalConfirmBtn');
    const cancelBtn = document.getElementById('deleteModalCancelBtn');

    confirmBtn.addEventListener('click', function () {
        if (!templateDeleteContext) return;

        const { id, onSuccess } = templateDeleteContext;
        confirmBtn.disabled = true;
        confirmBtn.textContent = 'Deleting...';

        fetch('routes/crm.php?action=delete-email-template', {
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
                    showAlert(alertBox, result.body.message || 'Unable to delete this template.', 'error');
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
        templateDeleteContext = null;
    });
}

function openTemplateDeleteModal(id, name, onSuccess) {
    const modal = document.getElementById('deleteConfirmModal');
    const title = document.getElementById('deleteModalTitle');
    const body = document.getElementById('deleteModalBody');
    if (!modal) return;

    templateDeleteContext = { id: id, onSuccess: onSuccess };
    title.textContent = 'Delete Email Template?';
    body.innerHTML = '<p>Are you sure you want to delete <strong>' + escapeHtml(name || '') + '</strong>? This action cannot be undone.</p>';
    modal.style.display = 'flex';
}
