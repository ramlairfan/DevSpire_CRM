<?php
/**
 * views/partials/log_activity_modal.php
 *
 * Sprint 06, Module 3, Part 2 — Manual Call & Meeting Logging.
 *
 * Reuses the exact same .modal-overlay/.modal-box/.modal-actions
 * styling as views/partials/send_email_modal.php and
 * views/partials/delete_modal.php — no new modal framework. Field
 * ids match app.js's showErrors()/clearErrors() convention
 * (id="activity_notes" + id="err_activity_notes", etc.), same as
 * every other CRM form.
 *
 * assets/js/crm.js's initLogActivityModal() wires up open/submit
 * against routes/crm.php?action=create-activity (see
 * controllers/ActivityController.php), which contact_id is sent is
 * read off the "Log Activity" button's data-contact-id attribute
 * (set by views/contacts/view.php), same pattern the Send Email
 * button already uses.
 */
?>
<div id="logActivityModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3>Log Call / Meeting</h3>
        <div id="logActivityAlert" class="alert" style="display:none;"></div>
        <div class="form-group">
            <label for="activity_type">Activity Type</label>
            <select id="activity_type">
                <option value="call">Call</option>
                <option value="meeting">Meeting</option>
            </select>
            <span class="field-error" id="err_activity_type"></span>
        </div>
        <div class="form-group">
            <label for="notes">Notes</label>
            <textarea id="notes" class="form-textarea" rows="4"></textarea>
            <span class="field-error" id="err_notes"></span>
        </div>
        <div class="form-group">
            <label for="outcome">Outcome</label>
            <input type="text" id="outcome" maxlength="100">
            <span class="field-error" id="err_outcome"></span>
        </div>
        <div class="modal-actions">
            <button class="btn-secondary" id="logActivityCancelBtn" type="button">Cancel</button>
            <button class="btn-primary" id="logActivityConfirmBtn" type="button">Save</button>
        </div>
    </div>
</div>
