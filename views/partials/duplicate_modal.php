<?php
/**
 * views/partials/duplicate_modal.php
 *
 * Sprint 02, Module 3 (CRM-2.1) Part 3 — shared duplicate-warning
 * dialog for the Account and Contact create/edit forms. Reuses the
 * existing .modal-overlay/.modal-box styling (same pattern as
 * views/partials/delete_modal.php and views/billing/plans.php's plan
 * change modal) — no new modal framework. assets/js/crm.js wires up
 * "Continue Anyway" (resubmits the form with override_duplicate=true)
 * and "Cancel" (closes the dialog; the form and its entered values
 * are untouched, since this is the same page).
 */
?>
<div id="duplicateWarningModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3>Possible Duplicate Found</h3>
        <div id="duplicateModalBody"></div>
        <div class="modal-actions">
            <button class="btn-secondary" id="duplicateModalCancelBtn" type="button">Cancel</button>
            <button class="btn-primary" id="duplicateModalContinueBtn" type="button">Continue Anyway</button>
        </div>
    </div>
</div>
