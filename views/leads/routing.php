<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Lead Auto-Routing - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Lead Auto-Routing</p>
        <?php $activeNav = 'leads'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div class="card-toolbar">
            <h2>Public Capture Key</h2>
            <a href="index.php?route=leads" class="btn-secondary">&larr; Back to Leads</a>
        </div>
        <p class="subtitle">Use this key to submit leads from your public website form or a webhook — no login required. Keep it out of public source code where possible; regenerate it any time it may have leaked.</p>

        <div id="formAlert" class="alert" style="display:none;"></div>

        <div class="form-group">
            <label for="lead_api_key">tenant_key</label>
            <input type="text" id="lead_api_key" readonly>
        </div>
        <button type="button" class="btn-secondary" id="regenerateKeyBtn">Regenerate Key</button>

        <hr class="divider">
        <h3>Example request</h3>
        <pre id="captureExample" style="background:#f4f6f8; padding:14px 16px; border-radius:8px; font-size:13px; overflow-x:auto;"></pre>
    </main>

    <main class="card" style="margin-top:24px;">
        <div class="card-toolbar">
            <h2>Auto-Routing Rules</h2>
        </div>
        <p class="subtitle">Rules are evaluated in priority order (lowest number first). The first matching rule assigns the lead. If no rule matches, the lead is assigned by round-robin across your active Sales Agents.</p>

        <table class="data-table">
            <thead>
                <tr>
                    <th>Priority</th>
                    <th>Rule Name</th>
                    <th>Condition</th>
                    <th>Assign To</th>
                    <th>Active</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody id="rulesTableBody">
                <tr><td colspan="6" class="empty-state">Loading rules&hellip;</td></tr>
            </tbody>
        </table>

        <hr class="divider">

        <h3>Add a Rule</h3>
        <form id="ruleForm" novalidate>
            <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" id="rule_id" value="">

            <div class="form-grid">
                <div class="form-group">
                    <label for="rule_name">Rule Name *</label>
                    <input type="text" id="rule_name" placeholder="e.g. Website leads to Sara">
                    <span class="field-error" id="err_rule_name"></span>
                </div>

                <div class="form-group">
                    <label for="match_field">If</label>
                    <select id="match_field">
                        <option value="source">Source</option>
                        <option value="company">Company contains</option>
                        <option value="email_domain">Email domain</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="match_value">Equals / Contains *</label>
                    <input type="text" id="match_value" placeholder="e.g. website">
                    <span class="field-error" id="err_match_value"></span>
                </div>

                <div class="form-group">
                    <label for="assign_to_user_id">Assign To *</label>
                    <select id="assign_to_user_id"></select>
                    <span class="field-error" id="err_assign_to_user_id"></span>
                </div>

                <div class="form-group">
                    <label for="priority">Priority</label>
                    <input type="number" id="priority" min="0" value="0">
                </div>

                <div class="form-group">
                    <label><input type="checkbox" id="is_active" checked> Active</label>
                </div>
            </div>

            <button type="submit" class="btn-primary" id="ruleSubmitBtn">Add Rule</button>
            <button type="button" class="btn-secondary" id="ruleCancelEditBtn" style="display:none;">Cancel</button>
        </form>
    </main>
</div>

<div id="deleteConfirmModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3 id="deleteModalTitle">Confirm Delete</h3>
        <div id="deleteModalBody"><p>Are you sure you want to delete this rule?</p></div>
        <div class="modal-actions">
            <button class="btn-secondary" id="deleteModalCancelBtn" type="button">Cancel</button>
            <button class="btn-danger" id="deleteModalConfirmBtn" type="button">Delete</button>
        </div>
    </div>
</div>

<script src="assets/js/app.js"></script>
<script src="assets/js/leads.js"></script>
</body>
</html>
