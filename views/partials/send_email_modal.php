<?php
/**
 * views/partials/send_email_modal.php
 *
 * Sprint 06, Module 1, Part 1 — Outbound Email Logging Foundation.
 *
 * Shared compose dialog for the Contact View and Deal View pages.
 * Reuses the existing .modal-overlay/.modal-box/.modal-actions
 * styling already established by views/partials/delete_modal.php and
 * the Deal View page's own "Mark Deal as Lost" modal — no new modal
 * framework introduced. Field ids match app.js's showErrors()/
 * clearErrors() convention (id="receiver" + id="err_receiver", etc.)
 * so this reuses those helpers exactly like every other CRM form.
 *
 * assets/js/crm.js (Contact View) and assets/js/deals.js (Deal View)
 * each wire up their own open/submit behavior against the same
 * shared routes/*.php?action=send-email endpoint (see
 * controllers/EmailLogController.php); which contact_id / deal_id is
 * sent is decided by which page opened the modal.
 *
 * Sprint 06, Module 1, Part 2 — Email Template System. The "Use
 * Template" dropdown below is purely a pre-fill convenience: selecting
 * one calls the new read-only ?action=render-email-template endpoint
 * (see controllers/EmailTemplateController.php) and copies the
 * rendered subject/body into the same fields below, which the user can
 * still edit before sending. The Send button still posts to the exact
 * same, unmodified ?action=send-email endpoint either way — starting
 * from a template or starting blank end up submitting identically.
 */
?>
<div id="sendEmailModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3>Send Email</h3>
        <div id="sendEmailAlert" class="alert" style="display:none;"></div>
        <div class="form-group">
            <label for="emailTemplateSelect">Use Template (optional)</label>
            <select id="emailTemplateSelect">
                <option value="">Start with a blank email</option>
            </select>
            <span class="field-error" id="err_emailTemplateSelect"></span>
        </div>
        <div class="form-group">
            <label for="receiver">To</label>
            <input type="email" id="receiver" placeholder="recipient@example.com">
            <span class="field-error" id="err_receiver"></span>
        </div>
        <div class="form-group">
            <label for="subject">Subject</label>
            <input type="text" id="subject" maxlength="200">
            <span class="field-error" id="err_subject"></span>
        </div>
        <div class="form-group">
            <label for="body">Message</label>
            <textarea id="body" class="form-textarea" rows="6"></textarea>
            <span class="field-error" id="err_body"></span>
        </div>
        <div class="modal-actions">
            <button class="btn-secondary" id="sendEmailCancelBtn" type="button">Cancel</button>
            <button class="btn-primary" id="sendEmailConfirmBtn" type="button">Send</button>
        </div>
    </div>
</div>
