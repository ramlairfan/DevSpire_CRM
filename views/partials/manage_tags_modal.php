<?php
/**
 * views/partials/manage_tags_modal.php
 *
 * Sprint 03, Module 1 (CRM-2.4) Part 2 — Contact Tagging UI & Contact
 * Integration.
 *
 * Reuses the exact same .modal-overlay/.modal-box/.modal-actions
 * styling as views/partials/log_activity_modal.php and
 * views/partials/delete_modal.php — no new modal framework. Field
 * ids follow the same "err_<field>" convention as every other CRM
 * form (see app.js's showErrors()/clearErrors()), though this modal
 * sets its own inline error text directly since tag creation/
 * assignment isn't a single form submit — see
 * assets/js/crm.js::initContactTags().
 *
 * Wired up entirely by initContactTags() in assets/js/crm.js against
 * the existing Part 1 endpoints (list-tags, create-tag, assign-tag,
 * remove-tag, get-contact-tags) — no new backend here.
 */
?>
<div id="manageTagsModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3>Manage Tags</h3>
        <div id="manageTagsAlert" class="alert" style="display:none;"></div>

        <div class="form-group">
            <label for="newTagInput">Create a new tag</label>
            <div class="tag-create-row">
                <input type="text" id="newTagInput" maxlength="50" placeholder="e.g. Enterprise">
                <button type="button" class="btn-secondary" id="createTagBtn">Add</button>
            </div>
            <span class="field-error" id="err_newTagInput"></span>
        </div>

        <div class="form-group">
            <label>Available Tags</label>
            <div class="tag-checklist" id="tagChecklist">
                <span class="empty-state">Loading tags&hellip;</span>
            </div>
        </div>

        <div class="modal-actions">
            <button class="btn-secondary" id="manageTagsCancelBtn" type="button">Cancel</button>
            <button class="btn-primary" id="manageTagsSaveBtn" type="button">Save</button>
        </div>
    </div>
</div>
