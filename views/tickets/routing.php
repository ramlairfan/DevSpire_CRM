<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Ticket Categorization &amp; Routing - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Ticket Categorization &amp; Routing</p>
        <?php $activeNav = 'tickets'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div class="card-toolbar">
            <h2>Inbound Email Webhook Key</h2>
            <a href="index.php?route=tickets" class="btn-secondary">&larr; Back to Tickets</a>
        </div>
        <p class="subtitle">Set this URL as the inbound-parse webhook target in Postmark, Mailgun, or SendGrid. Every inbound email becomes a ticket, run through the categorization rules below.</p>

        <div id="formAlert" class="alert" style="display:none;"></div>

        <div class="form-group">
            <label for="ticket_api_key">tenant_key</label>
            <input type="text" id="ticket_api_key" readonly>
        </div>
        <button type="button" class="btn-secondary" id="regenerateKeyBtn">Regenerate Key</button>

        <hr class="divider">
        <h3>Webhook URL</h3>
        <pre id="webhookUrlExample" style="background:#f4f6f8; padding:14px 16px; border-radius:8px; font-size:13px; overflow-x:auto;"></pre>
    </main>

    <main class="card" style="margin-top:24px;">
        <div class="card-toolbar">
            <h2>Categories</h2>
        </div>
        <table class="data-table" id="categoriesTable">
            <thead><tr><th>Name</th><th>Color</th><th>Actions</th></tr></thead>
            <tbody id="categoriesTableBody"><tr><td colspan="3" class="empty-state">Loading categories&hellip;</td></tr></tbody>
        </table>

        <h3>Add a Category</h3>
        <form id="categoryForm" novalidate>
            <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" id="category_id" value="">
            <div class="form-grid">
                <div class="form-group">
                    <label for="category_name">Category Name *</label>
                    <input type="text" id="category_name" placeholder="e.g. Billing">
                    <span class="field-error" id="err_category_name"></span>
                </div>
                <div class="form-group">
                    <label for="category_color">Color</label>
                    <input type="color" id="category_color" value="#0e7c86">
                </div>
            </div>
            <button type="submit" class="btn-primary" id="categorySubmitBtn">Add Category</button>
            <button type="button" class="btn-secondary" id="categoryCancelEditBtn" style="display:none;">Cancel</button>
        </form>
    </main>

    <main class="card" style="margin-top:24px;">
        <div class="card-toolbar">
            <h2>SLA Policies</h2>
        </div>
        <p class="subtitle">Set First Response and Resolution time targets (in minutes) per ticket priority, optionally scoped to a category. Leave category blank to apply a priority's target across every category.</p>

        <table class="data-table" id="slaPoliciesTable">
            <thead><tr><th>Priority</th><th>Category</th><th>First Response (min)</th><th>Resolution (min)</th><th>Active</th><th>Actions</th></tr></thead>
            <tbody id="slaPoliciesTableBody"><tr><td colspan="6" class="empty-state">Loading SLA policies&hellip;</td></tr></tbody>
        </table>

        <hr class="divider">
        <h3>Add an SLA Policy</h3>
        <form id="slaPolicyForm" novalidate>
            <input type="hidden" id="sla_policy_id" value="">
            <div class="form-grid">
                <div class="form-group">
                    <label for="sla_priority">Ticket Priority *</label>
                    <select id="sla_priority">
                        <option value="low">Low</option>
                        <option value="medium" selected>Medium</option>
                        <option value="high">High</option>
                        <option value="urgent">Urgent</option>
                    </select>
                    <span class="field-error" id="err_sla_priority"></span>
                </div>
                <div class="form-group">
                    <label for="sla_category_id">Ticket Category</label>
                    <select id="sla_category_id"><option value="">&mdash; all categories &mdash;</option></select>
                    <span class="field-error" id="err_sla_category_id"></span>
                </div>
                <div class="form-group">
                    <label for="sla_first_response_time_minutes">First Response Time Target (min) *</label>
                    <input type="number" id="sla_first_response_time_minutes" min="0" placeholder="e.g. 60">
                    <span class="field-error" id="err_sla_first_response_time_minutes"></span>
                </div>
                <div class="form-group">
                    <label for="sla_resolution_time_minutes">Resolution Time Target (min) *</label>
                    <input type="number" id="sla_resolution_time_minutes" min="0" placeholder="e.g. 480">
                    <span class="field-error" id="err_sla_resolution_time_minutes"></span>
                </div>
                <div class="form-group">
                    <label><input type="checkbox" id="sla_is_active" checked> Active</label>
                </div>
            </div>
            <span class="field-error" id="err_sla_general"></span>
            <button type="submit" class="btn-primary" id="slaPolicySubmitBtn">Add SLA Policy</button>
            <button type="button" class="btn-secondary" id="slaPolicyCancelEditBtn" style="display:none;">Cancel</button>
        </form>
    </main>

    <main class="card" style="margin-top:24px;">
        <div class="card-toolbar">
            <h2>Business Hours</h2>
        </div>
        <p class="subtitle">SLA deadlines are calculated using these business hours instead of calendar time. Times are interpreted in this organization's timezone.</p>

        <div id="businessHoursAlert" class="alert" style="display:none;"></div>

        <form id="businessHoursForm" novalidate>
            <div class="form-group">
                <label><input type="checkbox" id="bh_is_enabled" checked> Enable business hours for SLA calculation</label>
                <p class="subtitle" style="margin-top:4px;">When disabled, SLA deadlines are calculated using plain calendar time (24/7) instead.</p>
            </div>

            <div class="form-grid">
                <div class="form-group">
                    <label for="bh_opening_time">Opening Time *</label>
                    <input type="time" id="bh_opening_time" value="09:00">
                    <span class="field-error" id="err_bh_opening_time"></span>
                </div>
                <div class="form-group">
                    <label for="bh_closing_time">Closing Time *</label>
                    <input type="time" id="bh_closing_time" value="18:00">
                    <span class="field-error" id="err_bh_closing_time"></span>
                </div>
            </div>

            <div class="form-group">
                <label>Working Days *</label>
                <div class="checkbox-row" id="bh_working_days">
                    <label><input type="checkbox" value="1" checked> Mon</label>
                    <label><input type="checkbox" value="2" checked> Tue</label>
                    <label><input type="checkbox" value="3" checked> Wed</label>
                    <label><input type="checkbox" value="4" checked> Thu</label>
                    <label><input type="checkbox" value="5" checked> Fri</label>
                    <label><input type="checkbox" value="6"> Sat</label>
                    <label><input type="checkbox" value="0"> Sun</label>
                </div>
                <span class="field-error" id="err_bh_working_days"></span>
            </div>

            <div class="form-group">
                <label><input type="checkbox" id="bh_lunch_break_enabled"> Enable a lunch break</label>
            </div>
            <div class="form-grid" id="bh_lunch_fields" style="display:none;">
                <div class="form-group">
                    <label for="bh_lunch_start_time">Lunch Start</label>
                    <input type="time" id="bh_lunch_start_time" value="13:00">
                    <span class="field-error" id="err_bh_lunch_start_time"></span>
                </div>
                <div class="form-group">
                    <label for="bh_lunch_end_time">Lunch End</label>
                    <input type="time" id="bh_lunch_end_time" value="14:00">
                    <span class="field-error" id="err_bh_lunch_end_time"></span>
                </div>
            </div>

            <span class="field-error" id="err_bh_general"></span>
            <button type="submit" class="btn-primary" id="businessHoursSubmitBtn">Save Business Hours</button>
        </form>
    </main>

    <main class="card" style="margin-top:24px;">
        <div class="card-toolbar">
            <h2>Holidays</h2>
        </div>
        <p class="subtitle">Holiday dates are excluded from SLA calculations, the same as non-working days.</p>

        <table class="data-table" id="holidaysTable">
            <thead><tr><th>Name</th><th>Date</th><th>Description</th><th>Actions</th></tr></thead>
            <tbody id="holidaysTableBody"><tr><td colspan="4" class="empty-state">Loading holidays&hellip;</td></tr></tbody>
        </table>

        <hr class="divider">
        <h3>Add a Holiday</h3>
        <form id="holidayForm" novalidate>
            <input type="hidden" id="holiday_id" value="">
            <div class="form-grid">
                <div class="form-group">
                    <label for="holiday_name">Holiday Name *</label>
                    <input type="text" id="holiday_name" placeholder="e.g. Independence Day">
                    <span class="field-error" id="err_holiday_name"></span>
                </div>
                <div class="form-group">
                    <label for="holiday_date">Date *</label>
                    <input type="date" id="holiday_date">
                    <span class="field-error" id="err_holiday_date"></span>
                </div>
                <div class="form-group">
                    <label for="holiday_description">Description</label>
                    <input type="text" id="holiday_description" placeholder="Optional">
                </div>
            </div>
            <span class="field-error" id="err_holiday_general"></span>
            <button type="submit" class="btn-primary" id="holidaySubmitBtn">Add Holiday</button>
            <button type="button" class="btn-secondary" id="holidayCancelEditBtn" style="display:none;">Cancel</button>
        </form>
    </main>

    <main class="card" style="margin-top:24px;">
        <div class="card-toolbar">
            <h2>Routing Rules</h2>
        </div>
        <p class="subtitle">Rules run in priority order (lowest number first). The first matching rule sets category/priority/assignee for the new ticket. A rule can set just one of those fields — leave the others blank. Unmatched tickets fall back to round-robin across active Support Agents.</p>

        <table class="data-table">
            <thead>
                <tr><th>Priority</th><th>Rule Name</th><th>Condition</th><th>Sets</th><th>Active</th><th>Actions</th></tr>
            </thead>
            <tbody id="ticketRulesTableBody"><tr><td colspan="6" class="empty-state">Loading rules&hellip;</td></tr></tbody>
        </table>

        <hr class="divider">
        <h3>Add a Rule</h3>
        <form id="ticketRuleForm" novalidate>
            <input type="hidden" id="rule_id" value="">
            <div class="form-grid">
                <div class="form-group">
                    <label for="rule_name">Rule Name *</label>
                    <input type="text" id="rule_name" placeholder="e.g. Billing emails">
                    <span class="field-error" id="err_rule_name"></span>
                </div>
                <div class="form-group">
                    <label for="match_field">If</label>
                    <select id="match_field">
                        <option value="sender_email">Sender email</option>
                        <option value="sender_domain">Sender domain</option>
                        <option value="subject_keyword">Subject contains</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="match_value">Equals / Contains *</label>
                    <input type="text" id="match_value" placeholder="e.g. billing">
                    <span class="field-error" id="err_match_value"></span>
                </div>
                <div class="form-group">
                    <label for="set_category_id">Set Category</label>
                    <select id="set_category_id"><option value="">&mdash; leave unchanged &mdash;</option></select>
                </div>
                <div class="form-group">
                    <label for="set_priority">Set Priority</label>
                    <select id="set_priority">
                        <option value="">&mdash; leave unchanged &mdash;</option>
                        <option value="low">Low</option>
                        <option value="medium">Medium</option>
                        <option value="high">High</option>
                        <option value="urgent">Urgent</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="assign_to_user_id">Assign To</label>
                    <select id="assign_to_user_id"><option value="">&mdash; round-robin &mdash;</option></select>
                </div>
                <div class="form-group">
                    <label for="rule_priority">Priority Order</label>
                    <input type="number" id="rule_priority" min="0" value="0">
                </div>
                <div class="form-group">
                    <label><input type="checkbox" id="rule_is_active" checked> Active</label>
                </div>
            </div>
            <span class="field-error" id="err_rule_general"></span>
            <button type="submit" class="btn-primary" id="ticketRuleSubmitBtn">Add Rule</button>
            <button type="button" class="btn-secondary" id="ticketRuleCancelEditBtn" style="display:none;">Cancel</button>
        </form>
    </main>

    <!-- Sprint 05, Module 3, Part 3 — Ticket Resolution Workflow
         (Auto-Close & Customer Reopen Window). Same settings-card
         shape as the Business Hours section above. -->
    <main class="card" style="margin-top:24px;">
        <div class="card-toolbar">
            <h2>Resolution Workflow</h2>
        </div>
        <p class="subtitle">Configure how long a resolved ticket stays open for the customer to reopen it, and when it auto-closes.</p>

        <div id="resolutionSettingsAlert" class="alert" style="display:none;"></div>

        <form id="resolutionSettingsForm" novalidate>
            <div class="form-group">
                <label><input type="checkbox" id="rs_auto_close_enabled" checked> Automatically close resolved tickets</label>
            </div>
            <div class="form-grid">
                <div class="form-group">
                    <label for="rs_auto_close_days">Auto-Close After (days)</label>
                    <input type="number" id="rs_auto_close_days" min="1" value="3">
                    <span class="field-error" id="err_rs_auto_close_days"></span>
                </div>
                <div class="form-group">
                    <label for="rs_reopen_window_days">Customer Reopen Window (days)</label>
                    <input type="number" id="rs_reopen_window_days" min="0" value="7">
                    <span class="field-error" id="err_rs_reopen_window_days"></span>
                </div>
            </div>
            <span class="field-error" id="err_rs_general"></span>
            <button type="submit" class="btn-primary" id="resolutionSettingsSubmitBtn">Save Resolution Settings</button>
        </form>
    </main>
</div>

<div id="deleteConfirmModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3 id="deleteModalTitle">Confirm Delete</h3>
        <div id="deleteModalBody"><p>Are you sure?</p></div>
        <div class="modal-actions">
            <button class="btn-secondary" id="deleteModalCancelBtn" type="button">Cancel</button>
            <button class="btn-danger" id="deleteModalConfirmBtn" type="button">Delete</button>
        </div>
    </div>
</div>

<script src="assets/js/app.js"></script>
<script src="assets/js/tickets.js"></script>
</body>
</html>
