<?php
/**
 * views/partials/delete_modal.php
 *
 * Sprint 02, Module 3 (CRM-2.1) Part 2 — shared delete-confirmation
 * dialog for the Account List and Contact List pages. Reuses the
 * existing .modal-overlay/.modal-box/.modal-actions styling and
 * pattern already established by views/billing/plans.php's plan
 * change modal — no new modal framework introduced. assets/js/crm.js
 * wires up the actual confirm/cancel behavior and the delete-account /
 * delete-contact fetch() call.
 */
?>
<div id="deleteConfirmModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3 id="deleteModalTitle">Confirm Delete</h3>
        <div id="deleteModalBody"><p>Are you sure you want to delete this record? This action cannot be undone.</p></div>
        <div class="modal-actions">
            <button class="btn-secondary" id="deleteModalCancelBtn" type="button">Cancel</button>
            <button class="btn-danger" id="deleteModalConfirmBtn" type="button">Delete</button>
        </div>
    </div>
</div>
