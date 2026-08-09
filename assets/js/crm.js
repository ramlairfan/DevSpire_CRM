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
    initContactImportForm();
    initSendEmailModal();
    initLogActivityModal();
    initContactTags();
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
        'Email Sent': '✉',
        // Sprint 06, Module 1, Part 3 — Email Open/Click Tracking.
        'Email Opened': '👁',
        'Email Clicked': '🖱',
        // Sprint 06, Module 3, Part 2 — Manual Call & Meeting Logging.
        'Call Logged': '📞',
        'Meeting Logged': '📅',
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

/**
 * Sprint 03, Module 1 (CRM-2.4) Part 2 — Contact Tagging UI & Contact
 * Integration.
 *
 * Contact View page's tag chip list + "Manage Tags" modal. Reuses
 * the Part 1 backend as-is (list-tags, create-tag, assign-tag,
 * remove-tag, get-contact-tags in routes/crm.php) — no new API, no
 * new database access. contact_id always comes from the page's
 * #contactTagsSection data attribute (set server-side from
 * Session::tenantId()-scoped data in ContactController::viewPage()),
 * never from client input; tenant_id itself is never sent by the
 * client at all — every one of these endpoints resolves it from
 * Session::tenantId() same as every other CRM action.
 *
 * Removing a chip is a direct one-tag remove-tag call (no modal
 * needed). The modal is for the bulk case: check/uncheck any number
 * of existing tags and/or create a new one, then Save diffs the
 * checked set against what was assigned when the modal opened and
 * issues exactly the assign-tag/remove-tag calls needed.
 */
function initContactTags() {
    const section = document.getElementById('contactTagsSection');
    if (!section) return;

    const contactId = section.getAttribute('data-contact-id');
    const chipList = document.getElementById('contactTagList');
    const alertBox = document.getElementById('contactTagAlert');
    const manageBtn = document.getElementById('manageTagsBtn');

    const modal = document.getElementById('manageTagsModal');
    const modalAlert = document.getElementById('manageTagsAlert');
    const checklist = document.getElementById('tagChecklist');
    const newTagInput = document.getElementById('newTagInput');
    const newTagError = document.getElementById('err_newTagInput');
    const createTagBtn = document.getElementById('createTagBtn');
    const cancelBtn = document.getElementById('manageTagsCancelBtn');
    const saveBtn = document.getElementById('manageTagsSaveBtn');

    let assignedTagIds = [];  // ids currently assigned to this contact (server truth)
    let allTags = [];         // every tenant tag {id, name}, loaded when the modal opens

    function tagName(id) {
        const tag = allTags.find(function (t) { return String(t.id) === String(id); });
        return tag ? tag.name : ('Tag #' + id);
    }

    function renderChips() {
        if (assignedTagIds.length === 0) {
            chipList.innerHTML = '<span class="empty-state">No tags assigned yet.</span>';
            return;
        }
        chipList.innerHTML = assignedTagIds.map(function (id) {
            return '<span class="tag-chip" data-tag-id="' + id + '">' + escapeHtml(tagName(id))
                + '<button type="button" class="tag-chip-remove" data-tag-id="' + id + '" aria-label="Remove tag">&times;</button></span>';
        }).join('');
    }

    function loadContactTags() {
        return fetch('routes/crm.php?action=get-contact-tags&contact_id=' + encodeURIComponent(contactId))
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    chipList.innerHTML = '<span class="empty-state">Unable to load tags.</span>';
                    return;
                }
                assignedTagIds = data.tags.map(function (t) { return t.id; });
                // Seed the name cache from whatever we have so far so
                // renderChips() works even before the modal (and its
                // full tenant tag list) has ever been opened.
                data.tags.forEach(function (t) {
                    if (!allTags.some(function (existing) { return String(existing.id) === String(t.id); })) {
                        allTags.push(t);
                    }
                });
                renderChips();
            })
            .catch(function () {
                chipList.innerHTML = '<span class="empty-state">Network error while loading tags.</span>';
            });
    }

    function renderChecklist() {
        if (allTags.length === 0) {
            checklist.innerHTML = '<span class="empty-state">No tags yet &mdash; create one above.</span>';
            return;
        }
        checklist.innerHTML = allTags.map(function (t) {
            const checked = assignedTagIds.some(function (id) { return String(id) === String(t.id); }) ? ' checked' : '';
            return '<label class="tag-checklist-item">'
                + '<input type="checkbox" class="tag-checkbox" value="' + t.id + '"' + checked + '> '
                + escapeHtml(t.name)
                + '</label>';
        }).join('');
    }

    // Remove a tag directly from a chip — no modal round-trip needed.
    chipList.addEventListener('click', function (event) {
        const btn = event.target.closest('.tag-chip-remove');
        if (!btn || btn.disabled) return;

        const tagId = btn.getAttribute('data-tag-id');
        btn.disabled = true;
        hideAlert(alertBox);

        fetch('routes/crm.php?action=remove-tag', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({ contact_id: contactId, tag_id: tagId }),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.success) {
                    assignedTagIds = assignedTagIds.filter(function (id) { return String(id) !== String(tagId); });
                    renderChips();
                    showAlert(alertBox, 'Tags updated successfully.', 'success');
                } else {
                    btn.disabled = false;
                    showAlert(alertBox, data.message || 'Unable to remove this tag.', 'error');
                }
            })
            .catch(function () {
                btn.disabled = false;
                showAlert(alertBox, 'Network error while removing this tag.', 'error');
            });
    });

    manageBtn.addEventListener('click', function () {
        hideAlert(modalAlert);
        newTagError.textContent = '';
        newTagInput.value = '';
        createTagBtn.disabled = false;
        saveBtn.disabled = false;
        saveBtn.textContent = 'Save';
        checklist.innerHTML = '<span class="empty-state">Loading tags&hellip;</span>';
        modal.style.display = 'flex';

        fetch('routes/crm.php?action=list-tags')
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.success) {
                    allTags = data.tags;
                }
                renderChecklist();
            })
            .catch(function () {
                checklist.innerHTML = '<span class="empty-state">Network error while loading tags.</span>';
            });
    });

    cancelBtn.addEventListener('click', function () { modal.style.display = 'none'; });

    createTagBtn.addEventListener('click', function () {
        if (createTagBtn.disabled) return; // prevent double submission

        const name = newTagInput.value.trim();
        newTagError.textContent = '';
        hideAlert(modalAlert);

        if (!name) {
            newTagError.textContent = 'Tag name is required.';
            return;
        }
        if (allTags.some(function (t) { return t.name.toLowerCase() === name.toLowerCase(); })) {
            newTagError.textContent = 'A tag with this name already exists.';
            return;
        }

        createTagBtn.disabled = true;

        fetch('routes/crm.php?action=create-tag', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({ name: name }),
        })
            .then(function (r) { return r.json().then(function (data) { return { status: r.status, body: data }; }); })
            .then(function (result) {
                createTagBtn.disabled = false;
                const data = result.body;
                if (data.success) {
                    allTags.push(data.tag);
                    newTagInput.value = '';
                    renderChecklist();
                    // Newly created tag becomes immediately selectable
                    // and pre-checked, so Save assigns it right away.
                    const cb = checklist.querySelector('.tag-checkbox[value="' + data.tag.id + '"]');
                    if (cb) cb.checked = true;
                } else if (data.errors && data.errors.name) {
                    newTagError.textContent = data.errors.name;
                } else {
                    newTagError.textContent = data.message || 'Unable to create this tag.';
                }
            })
            .catch(function () {
                createTagBtn.disabled = false;
                showAlert(modalAlert, 'Network error while creating this tag.', 'error');
            });
    });

    saveBtn.addEventListener('click', function () {
        if (saveBtn.disabled) return; // prevent double submission

        const selectedIds = Array.from(checklist.querySelectorAll('.tag-checkbox:checked'))
            .map(function (cb) { return cb.value; });
        const toAdd = selectedIds.filter(function (id) {
            return !assignedTagIds.some(function (aid) { return String(aid) === String(id); });
        });
        const toRemove = assignedTagIds.filter(function (id) {
            return !selectedIds.some(function (sid) { return String(sid) === String(id); });
        });

        if (toAdd.length === 0 && toRemove.length === 0) {
            modal.style.display = 'none';
            return;
        }

        saveBtn.disabled = true;
        createTagBtn.disabled = true;
        saveBtn.textContent = 'Saving...';
        hideAlert(modalAlert);

        const requests = toAdd.map(function (tagId) {
            return fetch('routes/crm.php?action=assign-tag', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
                body: JSON.stringify({ contact_id: contactId, tag_id: tagId }),
            }).then(function (r) { return r.json(); });
        }).concat(toRemove.map(function (tagId) {
            return fetch('routes/crm.php?action=remove-tag', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
                body: JSON.stringify({ contact_id: contactId, tag_id: tagId }),
            }).then(function (r) { return r.json(); });
        }));

        Promise.all(requests)
            .then(function (results) {
                saveBtn.disabled = false;
                createTagBtn.disabled = false;
                saveBtn.textContent = 'Save';

                const failed = results.filter(function (r) { return !r.success; });

                return loadContactTags().then(function () {
                    if (failed.length > 0) {
                        showAlert(modalAlert, failed[0].message || 'Some tag changes could not be saved.', 'error');
                        renderChecklist();
                        return;
                    }
                    modal.style.display = 'none';
                    showAlert(alertBox, 'Tags updated successfully.', 'success');
                });
            })
            .catch(function () {
                saveBtn.disabled = false;
                createTagBtn.disabled = false;
                saveBtn.textContent = 'Save';
                showAlert(modalAlert, 'Network error while saving tags.', 'error');
            });
    });

    loadContactTags();
}

/**
 * Sprint 06, Module 1, Part 1 — Outbound Email Logging Foundation.
 *
 * Contact View page's "Send Email" button/modal. Same
 * open/cancel/confirm shape as the Deal View page's "Mark Deal as
 * Lost" modal (assets/js/deals.js), posting to the shared
 * routes/crm.php?action=send-email endpoint (also used, with
 * deal_id instead, by the Deal View page — see initSendEmailModal()
 * in assets/js/deals.js). On success the page reloads so the
 * Activity Timeline picks up the new "Email Sent" event, the same
 * way Deal Movement already reloads the page after a successful move.
 */
/**
 * Sprint 06, Module 1, Part 2 — Email Template System. Populates the
 * "Use Template" dropdown in the shared send_email_modal partial from
 * ?action=list-active-email-templates. Shared verbatim by
 * assets/js/deals.js's initSendEmailModal().
 */
function loadEmailTemplateOptions(selectEl) {
    fetch('routes/crm.php?action=list-active-email-templates')
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.success || !data.templates) return;
            data.templates.forEach(function (t) {
                const option = document.createElement('option');
                option.value = t.id;
                option.textContent = t.template_name;
                selectEl.appendChild(option);
            });
        })
        .catch(function () { /* dropdown just stays at "blank email" */ });
}

function initSendEmailModal() {
    const btn = document.getElementById('sendEmailBtn');
    if (!btn) return;

    const modal = document.getElementById('sendEmailModal');
    const alertBox = document.getElementById('sendEmailAlert');
    const templateSelect = document.getElementById('emailTemplateSelect');
    const receiverInput = document.getElementById('receiver');
    const subjectInput = document.getElementById('subject');
    const bodyInput = document.getElementById('body');
    const cancelBtn = document.getElementById('sendEmailCancelBtn');
    const confirmBtn = document.getElementById('sendEmailConfirmBtn');
    const form = modal.querySelector('.modal-box');
    let templatesLoaded = false;

    btn.addEventListener('click', function () {
        clearErrors(form);
        hideAlert(alertBox);
        confirmBtn.disabled = false;
        receiverInput.value = btn.getAttribute('data-default-receiver') || '';
        subjectInput.value = '';
        bodyInput.value = '';
        if (templateSelect) {
            templateSelect.value = '';
            if (!templatesLoaded) {
                loadEmailTemplateOptions(templateSelect);
                templatesLoaded = true;
            }
        }
        modal.style.display = 'flex';
    });

    if (templateSelect) {
        templateSelect.addEventListener('change', function () {
            const templateId = templateSelect.value;
            if (!templateId) {
                subjectInput.value = '';
                bodyInput.value = '';
                return;
            }

            const params = new URLSearchParams({ id: templateId, contact_id: btn.getAttribute('data-contact-id') || '' });
            fetch('routes/crm.php?action=render-email-template&' + params.toString())
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (!data.success) {
                        showAlert(alertBox, data.message || 'Unable to load this template.', 'error');
                        return;
                    }
                    subjectInput.value = data.subject;
                    bodyInput.value = data.body;
                })
                .catch(function () {
                    showAlert(alertBox, 'Network error while loading the template.', 'error');
                });
        });
    }

    cancelBtn.addEventListener('click', function () { modal.style.display = 'none'; });

    confirmBtn.addEventListener('click', function () {
        clearErrors(form);
        hideAlert(alertBox);
        confirmBtn.disabled = true;

        fetch('routes/crm.php?action=send-email', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({
                contact_id: btn.getAttribute('data-contact-id'),
                receiver: receiverInput.value.trim(),
                subject: subjectInput.value.trim(),
                body: bodyInput.value.trim(),
            }),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.success) {
                    window.location.reload();
                    return;
                }
                confirmBtn.disabled = false;
                if (data.errors) {
                    showErrors(data.errors);
                } else {
                    showAlert(alertBox, data.message || 'Unable to send this email.', 'error');
                }
            })
            .catch(function () {
                confirmBtn.disabled = false;
                showAlert(alertBox, 'Network error while sending the email.', 'error');
            });
    });
}

/**
 * Sprint 06, Module 3, Part 2 — Manual Call & Meeting Logging.
 *
 * Contact View page's "Log Activity" button/modal. Same open/reset/
 * submit shape as initSendEmailModal() above: posts JSON with the
 * page's CSRF token to routes/crm.php?action=create-activity (see
 * controllers/ActivityController.php), and — on success — reloads the
 * page the same way "Send Email" already does, so the merged Activity
 * Timeline (ContactService::getActivityTimeline()) picks up the new
 * Call/Meeting row without a second, bespoke refresh mechanism.
 */
function initLogActivityModal() {
    const btn = document.getElementById('logActivityBtn');
    if (!btn) return;

    const modal = document.getElementById('logActivityModal');
    const alertBox = document.getElementById('logActivityAlert');
    const typeSelect = document.getElementById('activity_type');
    const notesInput = document.getElementById('notes');
    const outcomeInput = document.getElementById('outcome');
    const cancelBtn = document.getElementById('logActivityCancelBtn');
    const confirmBtn = document.getElementById('logActivityConfirmBtn');
    const form = modal.querySelector('.modal-box');

    btn.addEventListener('click', function () {
        clearErrors(form);
        hideAlert(alertBox);
        confirmBtn.disabled = false;
        typeSelect.value = 'call';
        notesInput.value = '';
        outcomeInput.value = '';
        modal.style.display = 'flex';
    });

    cancelBtn.addEventListener('click', function () { modal.style.display = 'none'; });

    confirmBtn.addEventListener('click', function () {
        clearErrors(form);
        hideAlert(alertBox);
        confirmBtn.disabled = true;

        fetch('routes/crm.php?action=create-activity', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({
                contact_id: btn.getAttribute('data-contact-id'),
                activity_type: typeSelect.value,
                notes: notesInput.value.trim(),
                outcome: outcomeInput.value.trim(),
            }),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.success) {
                    window.location.reload();
                    return;
                }
                confirmBtn.disabled = false;
                if (data.errors) {
                    showErrors(data.errors);
                } else {
                    showAlert(alertBox, data.message || 'Unable to log this activity.', 'error');
                }
            })
            .catch(function () {
                confirmBtn.disabled = false;
                showAlert(alertBox, 'Network error while logging this activity.', 'error');
            });
    });
}

/**
 * Sprint 03, Module 2 — Contact CSV Import.
 *
 * Same FormData + X-CSRF-Token-header upload pattern as
 * assets/js/branding.js's logo upload (the only other file-upload
 * flow in the app) — CSRF goes in the header since this is a
 * multipart request, not JSON.
 */
function initContactImportForm() {
    const btn = document.getElementById('importContactsBtn');
    if (!btn) return;

    const fileInput = document.getElementById('csv_file');
    const errorEl = document.getElementById('err_csv_file');
    const alertBox = document.getElementById('formAlert');
    const resultsBox = document.getElementById('importResults');
    const summaryEl = document.getElementById('importSummary');
    const dupBlock = document.getElementById('importDuplicatesBlock');
    const dupList = document.getElementById('importDuplicatesList');
    const errBlock = document.getElementById('importErrorsBlock');
    const errList = document.getElementById('importErrorsList');

    btn.addEventListener('click', function () {
        errorEl.textContent = '';
        hideAlert(alertBox);
        resultsBox.hidden = true;

        const file = fileInput.files[0];
        if (!file) {
            errorEl.textContent = 'Please choose a CSV file to upload.';
            return;
        }

        const formData = new FormData();
        formData.append('csv_file', file);

        btn.disabled = true;
        btn.textContent = 'Importing...';

        fetch('routes/crm.php?action=import-contacts', {
            method: 'POST',
            headers: { 'X-CSRF-Token': csrfToken() },
            body: formData,
        })
            .then(function (response) { return response.json(); })
            .then(function (data) {
                btn.disabled = false;
                btn.textContent = 'Upload & Import';

                if (!data.success) {
                    showAlert(alertBox, data.message || 'Import failed.', 'error');
                    return;
                }

                showAlert(alertBox, data.message, 'success');
                fileInput.value = '';
                renderResults(data.summary, data.errors, data.duplicates);
            })
            .catch(function () {
                btn.disabled = false;
                btn.textContent = 'Upload & Import';
                showAlert(alertBox, 'Network error while importing contacts.', 'error');
            });
    });

    function renderResults(summary, errors, duplicates) {
        resultsBox.hidden = false;
        summaryEl.innerHTML = ''
            + '<div class="detail-row"><span class="label">Rows processed</span><span class="value">' + summary.total_rows + '</span></div>'
            + '<div class="detail-row"><span class="label">Imported</span><span class="value">' + summary.imported + '</span></div>'
            + '<div class="detail-row"><span class="label">Skipped (duplicates)</span><span class="value">' + summary.skipped_duplicates + '</span></div>'
            + '<div class="detail-row"><span class="label">Skipped (errors)</span><span class="value">' + summary.failed + '</span></div>';

        if (duplicates && duplicates.length > 0) {
            dupBlock.hidden = false;
            dupList.innerHTML = duplicates.map(function (d) {
                return '<li>Row ' + d.row + ': matches an existing contact by ' + escapeHtml(d.matched_on) + ' (' + escapeHtml(d.value) + ')</li>';
            }).join('');
        } else {
            dupBlock.hidden = true;
            dupList.innerHTML = '';
        }

        if (errors && errors.length > 0) {
            errBlock.hidden = false;
            errList.innerHTML = errors.map(function (e) {
                return '<li>Row ' + e.row + ': ' + escapeHtml(e.message) + '</li>';
            }).join('');
        } else {
            errBlock.hidden = true;
            errList.innerHTML = '';
        }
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

   Sprint 03, Module 1 (CRM-2.4) Part 3 — Contact Filtering &
   Segmentation adds Industry/Region selects and a multi-select Tags
   dropdown on top of the existing search/status/pagination behavior
   above. Tag ids use AND semantics server-side (see
   Contact::findByTenantId()); the UI communicates that with a
   "Tags (2)" toggle label and an active-filters summary row rather
   than pretending it's an OR.
   ----------------------------------------------------------------------- */
function initContactsList() {
    const tbody = document.getElementById('contactsTableBody');
    if (!tbody) return;

    const searchInput = document.getElementById('contactSearchInput');
    const statusFilter = document.getElementById('contactStatusFilter');
    const industryFilter = document.getElementById('contactIndustryFilter');
    const regionFilter = document.getElementById('contactRegionFilter');
    const controlsEl = document.getElementById('contactsPaginationControls');
    const summaryEl = document.getElementById('contactsPaginationSummary');
    const alertBox = document.getElementById('formAlert');
    const clearBtn = document.getElementById('clearContactFiltersBtn');
    const activeFiltersEl = document.getElementById('activeContactFilters');

    const tagFilterWrap = document.getElementById('tagFilterWrap');
    const tagFilterToggle = document.getElementById('tagFilterToggle');
    const tagFilterPanel = document.getElementById('tagFilterPanel');
    const tagFilterChecklist = document.getElementById('tagFilterChecklist');
    const tagFilterCount = document.getElementById('tagFilterCount');

    let currentPage = 1;
    const perPage = 10;
    let allTags = [];          // tenant tags {id, name}, loaded once
    let selectedTagIds = [];   // active tag filter (AND semantics)

    function load(page) {
        currentPage = page || 1;
        tbody.innerHTML = '<tr><td colspan="8" class="empty-state">Loading contacts&hellip;</td></tr>';

        const params = new URLSearchParams({
            page: String(currentPage),
            per_page: String(perPage),
        });
        if (searchInput.value.trim()) params.set('search', searchInput.value.trim());
        if (statusFilter.value) params.set('status', statusFilter.value);
        if (industryFilter.value) params.set('industry', industryFilter.value);
        if (regionFilter.value) params.set('region', regionFilter.value);
        if (selectedTagIds.length > 0) params.set('tag_ids', selectedTagIds.join(','));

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

        renderActiveFilters();
    }

    function renderRows(contacts) {
        if (!contacts || contacts.length === 0) {
            const hasFilters = searchInput.value.trim() || statusFilter.value || industryFilter.value
                || regionFilter.value || selectedTagIds.length > 0;
            tbody.innerHTML = '<tr><td colspan="8" class="empty-state">'
                + (hasFilters ? 'No contacts match the selected filters.' : 'No contacts found.')
                + '</td></tr>';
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

    /* --- Industry / Region filter dropdowns --------------------------- */
    function loadFilterOptions() {
        fetch('routes/crm.php?action=get-contact-filter-options')
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) return;
                data.industries.forEach(function (value) {
                    const opt = document.createElement('option');
                    opt.value = value;
                    opt.textContent = value;
                    industryFilter.appendChild(opt);
                });
                data.regions.forEach(function (value) {
                    const opt = document.createElement('option');
                    opt.value = value;
                    opt.textContent = value;
                    regionFilter.appendChild(opt);
                });
            })
            .catch(function () { /* dropdowns just stay unfiltered */ });
    }

    /* --- Tags filter (multi-select dropdown, AND semantics) ----------- */
    function renderTagChecklist() {
        if (allTags.length === 0) {
            tagFilterChecklist.innerHTML = '<span class="empty-state">No tags yet.</span>';
            return;
        }
        tagFilterChecklist.innerHTML = allTags.map(function (t) {
            const checked = selectedTagIds.indexOf(String(t.id)) !== -1 ? ' checked' : '';
            return '<label class="tag-checklist-item">'
                + '<input type="checkbox" class="tag-filter-checkbox" value="' + t.id + '"' + checked + '> '
                + escapeHtml(t.name)
                + '</label>';
        }).join('');
    }

    function updateTagFilterToggleLabel() {
        if (selectedTagIds.length > 0) {
            tagFilterCount.textContent = String(selectedTagIds.length);
            tagFilterCount.style.display = '';
        } else {
            tagFilterCount.style.display = 'none';
        }
    }

    function loadTagsOnce() {
        if (allTags.length > 0) return;
        fetch('routes/crm.php?action=list-tags')
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.success) allTags = data.tags;
                renderTagChecklist();
            })
            .catch(function () {
                tagFilterChecklist.innerHTML = '<span class="empty-state">Network error while loading tags.</span>';
            });
    }

    function closeTagPanel() {
        tagFilterPanel.style.display = 'none';
        tagFilterToggle.setAttribute('aria-expanded', 'false');
    }

    tagFilterToggle.addEventListener('click', function () {
        const isOpen = tagFilterPanel.style.display !== 'none';
        if (isOpen) {
            closeTagPanel();
            return;
        }
        tagFilterPanel.style.display = 'block';
        tagFilterToggle.setAttribute('aria-expanded', 'true');
        loadTagsOnce();
    });

    tagFilterChecklist.addEventListener('change', function (event) {
        const checkbox = event.target.closest('.tag-filter-checkbox');
        if (!checkbox) return;

        if (checkbox.checked) {
            if (selectedTagIds.indexOf(checkbox.value) === -1) selectedTagIds.push(checkbox.value);
        } else {
            selectedTagIds = selectedTagIds.filter(function (id) { return id !== checkbox.value; });
        }
        updateTagFilterToggleLabel();
        load(1);
    });

    document.addEventListener('click', function (event) {
        if (!tagFilterWrap.contains(event.target)) {
            closeTagPanel();
        }
    });

    /* --- Active filter summary ------------------------------------------ */
    function tagNameFor(id) {
        const tag = allTags.find(function (t) { return String(t.id) === String(id); });
        return tag ? tag.name : ('Tag #' + id);
    }

    function renderActiveFilters() {
        const chips = [];
        if (searchInput.value.trim()) chips.push('Search: "' + searchInput.value.trim() + '"');
        if (statusFilter.value) chips.push('Status: ' + statusFilter.value);
        if (industryFilter.value) chips.push('Industry: ' + industryFilter.value);
        if (regionFilter.value) chips.push('Region: ' + regionFilter.value);
        selectedTagIds.forEach(function (id) { chips.push('Tag: ' + tagNameFor(id)); });

        if (chips.length === 0) {
            activeFiltersEl.style.display = 'none';
            activeFiltersEl.innerHTML = '';
            return;
        }

        activeFiltersEl.style.display = 'flex';
        activeFiltersEl.innerHTML = '<span>Active filters:</span>'
            + chips.map(function (label) { return '<span class="tag-chip">' + escapeHtml(label) + '</span>'; }).join('');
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
    industryFilter.addEventListener('change', function () { load(1); });
    regionFilter.addEventListener('change', function () { load(1); });

    clearBtn.addEventListener('click', function () {
        searchInput.value = '';
        statusFilter.value = '';
        industryFilter.value = '';
        regionFilter.value = '';
        selectedTagIds = [];
        updateTagFilterToggleLabel();
        renderTagChecklist();
        closeTagPanel();
        load(1);
    });

    hideAlert(alertBox);
    loadFilterOptions();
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
