/**
 * assets/js/pipeline.js
 *
 * Sprint 03, Module 3 — Configurable Pipeline Stages & Deal Movement.
 *
 * Vanilla JS, same conventions as assets/js/crm.js: fetch() against
 * routes/deals.php, CSRF token read from #csrf_token, relies on
 * csrfToken(), showAlert(), hideAlert(), showErrors(), clearErrors(),
 * escapeHtml() from assets/js/app.js.
 */

document.addEventListener('DOMContentLoaded', function () {
    initStagesSettings();
});

function initStagesSettings() {
    const tbody = document.getElementById('stagesTableBody');
    if (!tbody) return;

    const form = document.getElementById('stageForm');
    const alertBox = document.getElementById('formAlert');
    const submitBtn = document.getElementById('stageSubmitBtn');
    const cancelEditBtn = document.getElementById('stageCancelEditBtn');

    const deleteModal = document.getElementById('deleteStageModal');
    const deleteMessage = document.getElementById('deleteStageMessage');
    const reassignGroup = document.getElementById('reassignGroup');
    const reassignSelect = document.getElementById('reassign_to_stage_id');
    const deleteCancelBtn = document.getElementById('deleteStageCancelBtn');
    const deleteConfirmBtn = document.getElementById('deleteStageConfirmBtn');

    let stages = [];
    let deleteTargetId = null;
    let draggedId = null;

    function load() {
        tbody.innerHTML = '<tr><td colspan="6" class="empty-state">Loading stages&hellip;</td></tr>';
        fetch('routes/deals.php?action=list-stages')
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) {
                    tbody.innerHTML = '<tr><td colspan="6" class="empty-state">Unable to load stages.</td></tr>';
                    return;
                }
                stages = data.stages;
                render();
            })
            .catch(function () {
                tbody.innerHTML = '<tr><td colspan="6" class="empty-state">Network error while loading stages.</td></tr>';
            });
    }

    function render() {
        if (stages.length === 0) {
            tbody.innerHTML = '<tr><td colspan="6" class="empty-state">No stages yet.</td></tr>';
            return;
        }

        tbody.innerHTML = stages.map(function (s) {
            const type = s.is_won == 1 ? 'Won' : (s.is_lost == 1 ? 'Lost' : 'Open');
            return '<tr draggable="true" data-id="' + s.id + '">'
                + '<td style="cursor:grab;">&#8942;&#8942;</td>'
                + '<td>' + escapeHtml(s.stage_name) + '</td>'
                + '<td>' + escapeHtml(String(s.probability)) + '%</td>'
                + '<td><span style="display:inline-block;width:14px;height:14px;border-radius:3px;background:' + escapeHtml(s.color) + ';vertical-align:middle;"></span></td>'
                + '<td>' + escapeHtml(type) + '</td>'
                + '<td class="action-links">'
                + '<a href="#" data-edit="' + s.id + '">Edit</a> '
                + '<a href="#" data-delete="' + s.id + '">Delete</a>'
                + '</td>'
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
            openDeleteModal(parseInt(deleteLink.getAttribute('data-delete'), 10));
        }
    });

    // Drag-to-reorder
    tbody.addEventListener('dragstart', function (event) {
        const row = event.target.closest('tr[data-id]');
        if (!row) return;
        draggedId = row.getAttribute('data-id');
        event.dataTransfer.effectAllowed = 'move';
    });
    tbody.addEventListener('dragover', function (event) {
        event.preventDefault();
        const row = event.target.closest('tr[data-id]');
        if (!row || row.getAttribute('data-id') === draggedId) return;
        const rect = row.getBoundingClientRect();
        const before = (event.clientY - rect.top) < rect.height / 2;
        row.parentNode.insertBefore(
            tbody.querySelector('tr[data-id="' + draggedId + '"]'),
            before ? row : row.nextSibling
        );
    });
    tbody.addEventListener('drop', function (event) {
        event.preventDefault();
        const ids = Array.from(tbody.querySelectorAll('tr[data-id]')).map(function (r) { return parseInt(r.getAttribute('data-id'), 10); });
        fetch('routes/deals.php?action=reorder-stages', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({ stage_ids: ids }),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.success) {
                    stages = data.stages;
                    showAlert(alertBox, 'Stage order updated.', 'success');
                } else {
                    showAlert(alertBox, data.message || 'Unable to reorder stages.', 'error');
                    load();
                }
            })
            .catch(function () { showAlert(alertBox, 'Network error while reordering.', 'error'); });
    });

    function startEdit(stageId) {
        const stage = stages.find(function (s) { return s.id === stageId; });
        if (!stage) return;

        document.getElementById('stage_id').value = stage.id;
        document.getElementById('stage_name').value = stage.stage_name;
        document.getElementById('probability').value = stage.probability;
        document.getElementById('color').value = stage.color;
        document.getElementById('stage_type').value = stage.is_won == 1 ? 'won' : (stage.is_lost == 1 ? 'lost' : 'open');
        submitBtn.textContent = 'Save Changes';
        cancelEditBtn.style.display = 'inline-block';
        form.scrollIntoView({ behavior: 'smooth' });
    }

    cancelEditBtn.addEventListener('click', function () {
        form.reset();
        document.getElementById('stage_id').value = '';
        submitBtn.textContent = 'Add Stage';
        cancelEditBtn.style.display = 'none';
        clearErrors(form);
    });

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        clearErrors(form);
        hideAlert(alertBox);

        const stageId = document.getElementById('stage_id').value;
        const stageType = document.getElementById('stage_type').value;

        const values = {
            stage_name: document.getElementById('stage_name').value.trim(),
            probability: document.getElementById('probability').value,
            color: document.getElementById('color').value,
            is_won: stageType === 'won',
            is_lost: stageType === 'lost',
        };

        const isEdit = !!stageId;
        if (isEdit) values.id = stageId;

        submitBtn.disabled = true;
        submitBtn.textContent = isEdit ? 'Saving...' : 'Adding...';

        fetch('routes/deals.php?action=' + (isEdit ? 'update-stage' : 'create-stage'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify(values),
        })
            .then(function (r) { return r.json().then(function (body) { return { status: r.status, body: body }; }); })
            .then(function (result) {
                if (!result.body.success) {
                    if (result.body.errors) showErrors(result.body.errors);
                    showAlert(alertBox, result.body.message || 'Unable to save stage.', 'error');
                    return;
                }
                form.reset();
                document.getElementById('stage_id').value = '';
                submitBtn.textContent = 'Add Stage';
                cancelEditBtn.style.display = 'none';
                showAlert(alertBox, isEdit ? 'Stage updated.' : 'Stage added.', 'success');
                load();
            })
            .catch(function () { showAlert(alertBox, 'Network error while saving.', 'error'); })
            .finally(function () {
                submitBtn.disabled = false;
                if (submitBtn.textContent.indexOf('...') !== -1) submitBtn.textContent = isEdit ? 'Save Changes' : 'Add Stage';
            });
    });

    function openDeleteModal(stageId) {
        deleteTargetId = stageId;
        const stage = stages.find(function (s) { return s.id === stageId; });
        deleteMessage.textContent = 'Delete stage "' + (stage ? stage.stage_name : '') + '"?';
        reassignGroup.style.display = 'none';
        reassignSelect.innerHTML = stages.filter(function (s) { return s.id !== stageId; })
            .map(function (s) { return '<option value="' + s.id + '">' + escapeHtml(s.stage_name) + '</option>'; }).join('');
        deleteModal.style.display = 'flex';
    }

    deleteCancelBtn.addEventListener('click', function () { deleteModal.style.display = 'none'; });

    deleteConfirmBtn.addEventListener('click', function () {
        const payload = { id: deleteTargetId };
        if (reassignGroup.style.display !== 'none') {
            payload.reassign_to_stage_id = reassignSelect.value;
        }

        fetch('routes/deals.php?action=delete-stage', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify(payload),
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.success) {
                    deleteModal.style.display = 'none';
                    showAlert(alertBox, 'Stage deleted.', 'success');
                    load();
                    return;
                }
                if (data.deal_count) {
                    reassignGroup.style.display = 'block';
                    showAlert(alertBox, data.message, 'error');
                    return;
                }
                deleteModal.style.display = 'none';
                showAlert(alertBox, data.message || 'Unable to delete stage.', 'error');
            })
            .catch(function () { showAlert(alertBox, 'Network error while deleting.', 'error'); });
    });

    load();
}
