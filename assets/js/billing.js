/**
 * assets/js/billing.js
 *
 * Plan upgrade/downgrade flow for views/billing/plans.php. Vanilla JS,
 * same pattern as assets/js/app.js: fetch() + CSRF header, PHP is the
 * real source of truth (this only drives the confirmation modal UX).
 * Relies on csrfToken() being defined in app.js, loaded first.
 */

document.addEventListener('DOMContentLoaded', function () {
    const modal = document.getElementById('planChangeModal');
    if (!modal) {
        return;
    }

    const modalBody = document.getElementById('modalBody');
    const modalTitle = document.getElementById('modalTitle');
    const confirmBtn = document.getElementById('modalConfirmBtn');
    const cancelBtn = document.getElementById('modalCancelBtn');
    const alertBox = document.getElementById('formAlert');

    let selectedPlanId = null;
    let selectedChangeType = null;

    document.querySelectorAll('.plan-select-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            selectedPlanId = btn.getAttribute('data-plan-id');
            modalTitle.textContent = 'Switch to ' + btn.getAttribute('data-plan-name') + '?';
            modalBody.innerHTML = '<p class="empty-state">Calculating proration&hellip;</p>';
            confirmBtn.disabled = true;
            modal.style.display = 'flex';

            fetch('routes/billing.php?action=preview-change', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
                body: JSON.stringify({ plan_id: selectedPlanId }),
            })
                .then(function (response) { return response.json(); })
                .then(function (result) {
                    if (!result.success) {
                        modalBody.innerHTML = '<p class="field-error">' + escapeHtml(result.message || 'Could not calculate this change.') + '</p>';
                        return;
                    }
                    renderPreview(result.preview);
                })
                .catch(function () {
                    modalBody.innerHTML = '<p class="field-error">Network error. Please try again.</p>';
                });
        });
    });

    function renderPreview(preview) {
        selectedChangeType = preview.change_type;
        const p = preview.proration;
        const isUpgrade = preview.change_type === 'upgrade';

        let html = '<div class="billing-stat-row"><span class="label">Change</span><span>'
            + escapeHtml(preview.current_plan.plan_name) + ' &rarr; ' + escapeHtml(preview.new_plan.plan_name) + '</span></div>';
        html += '<div class="billing-stat-row"><span class="label">Remaining days in cycle</span><span>' + p.remaining_days + ' / ' + p.cycle_days + '</span></div>';
        html += '<div class="billing-stat-row"><span class="label">Unused credit</span><span>-$' + p.unused_credit.toFixed(2) + '</span></div>';
        html += '<div class="billing-stat-row"><span class="label">New plan charge (prorated)</span><span>$' + p.new_plan_charge.toFixed(2) + '</span></div>';
        html += '<div class="billing-stat-row"><span class="label"><strong>Amount due now</strong></span><span><strong>$' + Math.max(0, p.net_amount).toFixed(2) + '</strong></span></div>';

        if (!isUpgrade) {
            html += '<div class="billing-stat-row"><span class="label">Current agents</span><span>' + preview.current_agents + ' / ' + preview.new_plan.max_agents + ' (new limit)</span></div>';
        }

        if (preview.downgrade_blocked) {
            html += '<p class="field-error" style="margin-top:12px;">You have too many agents for this plan. Remove agents before downgrading.</p>';
            confirmBtn.disabled = true;
        } else {
            confirmBtn.disabled = false;
        }

        modalBody.innerHTML = html;
    }

    confirmBtn.addEventListener('click', function () {
        if (!selectedPlanId || !selectedChangeType) {
            return;
        }

        confirmBtn.disabled = true;
        confirmBtn.textContent = 'Applying...';

        const action = selectedChangeType === 'upgrade' ? 'upgrade' : 'downgrade';

        fetch('routes/billing.php?action=' + action, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({ plan_id: selectedPlanId }),
        })
            .then(function (response) { return response.json().then(function (data) { return { status: response.status, body: data }; }); })
            .then(function (result) {
                if (result.body.success) {
                    window.location.href = 'index.php?route=billing';
                    return;
                }
                modal.style.display = 'none';
                showAlert(alertBox, result.body.message || 'Plan change failed.', 'error');
            })
            .catch(function () {
                modal.style.display = 'none';
                showAlert(alertBox, 'Network error. Please try again.', 'error');
            })
            .finally(function () {
                confirmBtn.disabled = false;
                confirmBtn.textContent = 'Confirm';
            });
    });

    cancelBtn.addEventListener('click', function () {
        modal.style.display = 'none';
    });

    function escapeHtml(str) {
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }
});
