/**
 * assets/js/deals.js
 *
 * Sprint 03, Module 3 — Configurable Pipeline Stages & Deal Movement.
 *
 * Vanilla JS, same conventions as assets/js/crm.js: fetch() against
 * routes/deals.php (and routes/crm.php for account/contact search),
 * CSRF token read from #csrf_token. Relies on csrfToken(), showAlert(),
 * hideAlert(), showErrors(), clearErrors(), escapeHtml() from
 * assets/js/app.js. Self-contained — does not depend on crm.js so
 * these pages don't need to load it.
 */

document.addEventListener('DOMContentLoaded', function () {
    initKanbanBoard();
    initDealForm();
    initDealViewPage();
    initDeleteModal();
    initSendEmailModal();
});

function debounce(fn, wait) {
    let timer = null;
    return function () {
        const args = arguments;
        clearTimeout(timer);
        timer = setTimeout(function () { fn.apply(null, args); }, wait);
    };
}

function money(value, currency) {
    const n = parseFloat(value) || 0;
    return (currency || 'USD') + ' ' + n.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

/* -----------------------------------------------------------------------
   Kanban board (Deal Movement)
   ----------------------------------------------------------------------- */
function initKanbanBoard() {
    const board = document.getElementById('kanbanBoard');
    if (!board) return;

    const alertBox = document.getElementById('formAlert');
    const lostModal = document.getElementById('lostReasonModal');
    const lostReasonInput = document.getElementById('lost_reason');
    const lostCancelBtn = document.getElementById('lostReasonCancelBtn');
    const lostConfirmBtn = document.getElementById('lostReasonConfirmBtn');

    let pendingMove = null; // { dealId, stageId }
    let draggedDealId = null;
    let stagesById = {};

    function load() {
        fetch('routes/deals.php?action=get-board')
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    board.innerHTML = '<div class="empty-state">Unable to load the pipeline.</div>';
                    return;
                }
                render(data.board);
            })
            .catch(function () {
                board.innerHTML = '<div class="empty-state">Network error while loading the pipeline.</div>';
            });
    }

    function render(columns) {
        stagesById = {};
        columns.forEach(function (col) { stagesById[col.stage.id] = col.stage; });

        board.innerHTML = columns.map(function (col) {
            const stage = col.stage;
            return '<div class="kanban-column" data-stage-id="' + stage.id + '">'
                + '<div class="kanban-column-header" style="border-top-color:' + escapeHtml(stage.color) + ';">'
                +   '<span>' + escapeHtml(stage.stage_name) + '</span>'
                +   '<span class="kanban-count">' + col.total_count + '</span>'
                + '</div>'
                + '<div class="kanban-column-total">' + money(col.total_value, 'USD') + '</div>'
                + '<div class="kanban-cards" data-stage-id="' + stage.id + '">'
                +   (col.deals.length === 0
                        ? '<div class="kanban-empty">No deals</div>'
                        : col.deals.map(renderCard).join(''))
                + '</div>'
                + '</div>';
        }).join('');

        wireDragAndDrop();
    }

    function renderCard(deal) {
        return '<div class="kanban-card" draggable="true" data-deal-id="' + deal.id + '">'
            + '<a href="index.php?route=deals/view&id=' + deal.id + '" class="kanban-card-title">' + escapeHtml(deal.title) + '</a>'
            + '<div class="kanban-card-value">' + money(deal.value, deal.currency) + '</div>'
            + (deal.account_name ? '<div class="kanban-card-meta">' + escapeHtml(deal.account_name) + '</div>' : '')
            + (deal.owner_name ? '<div class="kanban-card-owner">' + escapeHtml(deal.owner_name) + '</div>' : '')
            + '</div>';
    }

    function wireDragAndDrop() {
        board.querySelectorAll('.kanban-card').forEach(function (card) {
            card.addEventListener('dragstart', function () {
                draggedDealId = card.getAttribute('data-deal-id');
                card.classList.add('dragging');
            });
            card.addEventListener('dragend', function () {
                card.classList.remove('dragging');
            });
        });

        board.querySelectorAll('.kanban-cards').forEach(function (column) {
            column.addEventListener('dragover', function (event) {
                event.preventDefault();
                column.classList.add('drag-over');
            });
            column.addEventListener('dragleave', function () {
                column.classList.remove('drag-over');
            });
            column.addEventListener('drop', function (event) {
                event.preventDefault();
                column.classList.remove('drag-over');
                if (!draggedDealId) return;

                const stageId = parseInt(column.getAttribute('data-stage-id'), 10);
                const stage = stagesById[stageId];

                if (stage && stage.is_lost == 1) {
                    pendingMove = { dealId: draggedDealId, stageId: stageId };
                    lostReasonInput.value = '';
                    lostModal.style.display = 'flex';
                    return;
                }

                moveDeal(draggedDealId, stageId, null);
            });
        });
    }

    function moveDeal(dealId, stageId, lostReason) {
        fetch('routes/deals.php?action=move-deal', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({ id: dealId, stage_id: stageId, lost_reason: lostReason }),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    showAlert(alertBox, data.message || 'Unable to move this deal.', 'error');
                }
                load();
            })
            .catch(function () {
                showAlert(alertBox, 'Network error while moving the deal.', 'error');
                load();
            });
    }

    lostCancelBtn.addEventListener('click', function () {
        lostModal.style.display = 'none';
        pendingMove = null;
        load();
    });

    lostConfirmBtn.addEventListener('click', function () {
        if (!pendingMove) return;
        lostModal.style.display = 'none';
        moveDeal(pendingMove.dealId, pendingMove.stageId, lostReasonInput.value.trim());
        pendingMove = null;
    });

    load();
}

/* -----------------------------------------------------------------------
   Deal Create / Edit form
   ----------------------------------------------------------------------- */
function initDealForm() {
    const form = document.getElementById('dealForm');
    if (!form) return;

    const alertBox = document.getElementById('formAlert');
    const submitBtn = document.getElementById('dealSubmitBtn');
    const mode = form.getAttribute('data-mode');

    initRelatedAutocomplete('account_search', 'account_id', 'accountAutocompleteResults', 'routes/crm.php?action=list-accounts', 'company_name');
    initRelatedAutocomplete('contact_search', 'contact_id', 'contactAutocompleteResults', 'routes/crm.php?action=list-contacts', function (c) { return (c.first_name + ' ' + c.last_name).trim(); });

    const stageSelect = document.getElementById('stage_id');
    const ownerSelect = document.getElementById('owner_id');

    fetch('routes/deals.php?action=list-stages')
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.success) return;
            stageSelect.innerHTML = data.stages.map(function (s) {
                return '<option value="' + s.id + '">' + escapeHtml(s.stage_name) + '</option>';
            }).join('');
        });

    fetch('routes/deals.php?action=list-users')
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.success) return;
            const selected = ownerSelect.getAttribute('data-selected');
            ownerSelect.innerHTML = '<option value="">Unassigned</option>' + data.users.map(function (u) {
                return '<option value="' + u.id + '"' + (String(u.id) === selected ? ' selected' : '') + '>' + escapeHtml(u.name) + '</option>';
            }).join('');
        });

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        clearErrors(form);
        hideAlert(alertBox);

        const values = {
            title: document.getElementById('title').value.trim(),
            account_id: document.getElementById('account_id').value || null,
            contact_id: document.getElementById('contact_id').value || null,
            owner_id: document.getElementById('owner_id').value || null,
            value: document.getElementById('value').value,
            currency: document.getElementById('currency').value.trim().toUpperCase() || 'USD',
            expected_close_date: document.getElementById('expected_close_date').value || null,
            notes: document.getElementById('notes').value.trim(),
        };

        if (mode === 'create') {
            values.stage_id = stageSelect.value || null;
        } else {
            values.id = form.getAttribute('data-deal-id');
        }

        if (!values.title || values.title.length < 2) {
            showErrors({ title: 'Deal title is required (min 2 characters).' });
            return;
        }

        submitBtn.disabled = true;
        submitBtn.textContent = mode === 'edit' ? 'Saving...' : 'Creating...';

        fetch('routes/deals.php?action=' + (mode === 'edit' ? 'update-deal' : 'create-deal'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify(values),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    if (data.errors) showErrors(data.errors);
                    showAlert(alertBox, data.message || 'Unable to save this deal.', 'error');
                    return;
                }
                window.location.href = 'index.php?route=deals/view&id=' + encodeURIComponent(data.deal.id);
            })
            .catch(function () { showAlert(alertBox, 'Network error. Please try again.', 'error'); })
            .finally(function () {
                submitBtn.disabled = false;
                submitBtn.textContent = mode === 'edit' ? 'Save Changes' : 'Create Deal';
            });
    });
}

/**
 * Generic searchable-select autocomplete, reused for Linked Account
 * and Linked Contact. $labelField is either a column name or a
 * function(record) -> label string.
 */
function initRelatedAutocomplete(searchInputId, hiddenInputId, resultsId, endpoint, labelField) {
    const searchInput = document.getElementById(searchInputId);
    const hiddenInput = document.getElementById(hiddenInputId);
    const resultsEl = document.getElementById(resultsId);
    if (!searchInput || !hiddenInput || !resultsEl) return;

    function label(record) {
        return typeof labelField === 'function' ? labelField(record) : record[labelField];
    }

    function closeResults() {
        resultsEl.classList.remove('open');
        resultsEl.innerHTML = '';
    }

    function search(term) {
        const params = new URLSearchParams({ page: '1', per_page: '8' });
        if (term) params.set('search', term);

        fetch(endpoint + '&' + params.toString())
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) { closeResults(); return; }
                const records = data.accounts || data.contacts || [];
                renderResults(records);
            })
            .catch(function () { closeResults(); });
    }

    function renderResults(records) {
        if (records.length === 0) {
            resultsEl.innerHTML = '<div class="no-results">No matches.</div>';
            resultsEl.classList.add('open');
            return;
        }
        resultsEl.innerHTML = records.map(function (r) {
            return '<div data-id="' + escapeHtml(String(r.id)) + '" data-name="' + escapeHtml(label(r)) + '">' + escapeHtml(label(r)) + '</div>';
        }).join('') + '<div data-id="" data-name="">&mdash; Clear selection &mdash;</div>';
        resultsEl.classList.add('open');
    }

    searchInput.addEventListener('input', debounce(function () {
        hiddenInput.value = '';
        search(searchInput.value.trim());
    }, 300));

    searchInput.addEventListener('focus', function () { search(searchInput.value.trim()); });

    resultsEl.addEventListener('click', function (event) {
        const row = event.target.closest('div[data-id]');
        if (!row) return;
        hiddenInput.value = row.getAttribute('data-id');
        searchInput.value = row.getAttribute('data-name');
        closeResults();
    });

    document.addEventListener('click', function (event) {
        if (event.target !== searchInput && !resultsEl.contains(event.target)) closeResults();
    });
}

/* -----------------------------------------------------------------------
   Deal View page: Move-to-stage + Timeline
   ----------------------------------------------------------------------- */
function initDealViewPage() {
    const moveSelect = document.getElementById('moveStageSelect');
    if (!moveSelect) return;

    const alertBox = document.getElementById('formAlert');
    const moveBtn = document.getElementById('moveStageBtn');
    const lostModal = document.getElementById('lostReasonModal');
    const lostReasonInput = document.getElementById('lost_reason');
    const lostCancelBtn = document.getElementById('lostReasonCancelBtn');
    const lostConfirmBtn = document.getElementById('lostReasonConfirmBtn');

    let stagesById = {};

    fetch('routes/deals.php?action=list-stages')
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.success) return;
            const current = moveSelect.getAttribute('data-current-stage');
            data.stages.forEach(function (s) { stagesById[s.id] = s; });
            moveSelect.innerHTML = data.stages.map(function (s) {
                return '<option value="' + s.id + '"' + (String(s.id) === current ? ' selected' : '') + '>' + escapeHtml(s.stage_name) + '</option>';
            }).join('');
        });

    moveBtn.addEventListener('click', function () {
        const dealId = moveBtn.getAttribute('data-deal-id');
        const stageId = parseInt(moveSelect.value, 10);
        const stage = stagesById[stageId];

        if (stage && stage.is_lost == 1) {
            lostReasonInput.value = '';
            lostModal.style.display = 'flex';
            return;
        }
        doMove(dealId, stageId, null);
    });

    lostCancelBtn.addEventListener('click', function () { lostModal.style.display = 'none'; });
    lostConfirmBtn.addEventListener('click', function () {
        lostModal.style.display = 'none';
        doMove(moveBtn.getAttribute('data-deal-id'), parseInt(moveSelect.value, 10), lostReasonInput.value.trim());
    });

    function doMove(dealId, stageId, lostReason) {
        fetch('routes/deals.php?action=move-deal', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({ id: dealId, stage_id: stageId, lost_reason: lostReason }),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.success) {
                    window.location.reload();
                } else {
                    showAlert(alertBox, data.message || 'Unable to move this deal.', 'error');
                }
            })
            .catch(function () { showAlert(alertBox, 'Network error while moving the deal.', 'error'); });
    }

    initDealTimeline();
}

function initDealTimeline() {
    const container = document.getElementById('dealActivityTimeline');
    if (!container) return;

    const dealId = container.getAttribute('data-deal-id');
    const list = document.getElementById('dealTimelineList');

    const ACTION_ICONS = {
        'Deal Created': '\u2735',
        'Deal Updated': '\u270E',
        'Deal Stage Changed': '\u2192',
        'Deal Deleted': '\u2716',
        'Email Sent': '\u2709',
        // Sprint 06, Module 1, Part 3 — Email Open/Click Tracking.
        'Email Opened': '\u{1F441}',
        'Email Clicked': '\u{1F5B1}',
    };

    function iconFor(action) { return ACTION_ICONS[action] || '\u2022'; }

    function formatDate(value) {
        const d = new Date(value.replace(' ', 'T'));
        if (isNaN(d.getTime())) return escapeHtml(value);
        return d.toLocaleDateString(undefined, { day: '2-digit', month: 'short', year: 'numeric' })
            + ' at ' + d.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });
    }

    fetch('routes/deals.php?action=get-deal-timeline&id=' + encodeURIComponent(dealId))
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.success) {
                list.innerHTML = '<li class="empty-state">Unable to load activity for this deal.</li>';
                return;
            }
            if (!data.timeline || data.timeline.length === 0) {
                list.innerHTML = '<li class="empty-state">No activity recorded for this deal yet.</li>';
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

/**
 * Sprint 06, Module 1, Part 1 — Outbound Email Logging Foundation.
 *
 * Deal View page's "Send Email" button/modal. Same shape as
 * initSendEmailModal() in assets/js/crm.js (Contact View), posting
 * deal_id instead of contact_id to the same shared
 * routes/deals.php?action=send-email endpoint. On success the page
 * reloads so the Deal Timeline picks up the new "Email Sent" event.
 */
/**
 * Sprint 06, Module 1, Part 2 — Email Template System. Populates the
 * "Use Template" dropdown in the shared send_email_modal partial.
 * Same helper as assets/js/crm.js's loadEmailTemplateOptions() — both
 * pages call the same tenant-scoped routes/crm.php endpoints (the
 * Email Template System has no deal-specific vs. contact-specific
 * data of its own, so there's nothing to gain by duplicating this
 * wiring into routes/deals.php).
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

            const params = new URLSearchParams({ id: templateId, deal_id: btn.getAttribute('data-deal-id') || '' });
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

        fetch('routes/deals.php?action=send-email', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({
                deal_id: btn.getAttribute('data-deal-id'),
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

/* -----------------------------------------------------------------------
   Delete confirmation (Deal View page)
   ----------------------------------------------------------------------- */
function initDeleteModal() {
    const deleteBtn = document.getElementById('deleteDealBtn');
    if (!deleteBtn) return;

    const modal = document.getElementById('deleteConfirmModal');
    const body = document.getElementById('deleteModalBody');
    const cancelBtn = document.getElementById('deleteModalCancelBtn');
    const confirmBtn = document.getElementById('deleteModalConfirmBtn');
    const alertBox = document.getElementById('formAlert');

    deleteBtn.addEventListener('click', function () {
        body.innerHTML = '<p>Are you sure you want to delete deal "' + escapeHtml(deleteBtn.getAttribute('data-name')) + '"? This action cannot be undone.</p>';
        modal.style.display = 'flex';
    });

    cancelBtn.addEventListener('click', function () { modal.style.display = 'none'; });

    confirmBtn.addEventListener('click', function () {
        fetch('routes/deals.php?action=delete-deal', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({ id: deleteBtn.getAttribute('data-id') }),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                modal.style.display = 'none';
                if (data.success) {
                    window.location.href = 'index.php?route=deals';
                } else {
                    showAlert(alertBox, data.message || 'Unable to delete this deal.', 'error');
                }
            })
            .catch(function () {
                modal.style.display = 'none';
                showAlert(alertBox, 'Network error while deleting.', 'error');
            });
    });
}
