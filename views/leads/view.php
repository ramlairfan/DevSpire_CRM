<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars(trim($lead['first_name'] . ' ' . ($lead['last_name'] ?? '')), ENT_QUOTES, 'UTF-8') ?> - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Lead Details</p>
        <?php $activeNav = 'leads'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div id="formAlert" class="alert" style="display:none;"></div>

        <div class="card-toolbar">
            <h2><?= htmlspecialchars(trim($lead['first_name'] . ' ' . ($lead['last_name'] ?? '')), ENT_QUOTES, 'UTF-8') ?>
                <span class="status-badge status-<?= $lead['status'] === 'converted' ? 'active' : ($lead['status'] === 'disqualified' ? 'suspended' : 'pending') ?>">
                    <?= htmlspecialchars(ucfirst($lead['status']), ENT_QUOTES, 'UTF-8') ?>
                </span>
            </h2>
            <div class="action-links">
                <a href="index.php?route=leads" class="btn-secondary">&larr; Back to Leads</a>
                <a href="index.php?route=leads/edit&id=<?= (int) $lead['id'] ?>" class="btn-primary">Edit</a>
                <?php if ($lead['status'] !== 'converted'): ?>
                <button type="button" class="btn-primary" id="convertLeadBtn" data-lead-id="<?= (int) $lead['id'] ?>">Convert</button>
                <?php endif; ?>
                <button type="button" class="btn-danger" id="deleteLeadBtn" data-id="<?= (int) $lead['id'] ?>" data-name="<?= htmlspecialchars($lead['first_name'], ENT_QUOTES, 'UTF-8') ?>">Delete</button>
            </div>
        </div>

        <div class="detail-grid">
            <div class="detail-card">
                <h3>Lead Information</h3>
                <div class="detail-row"><span class="label">Email</span><span class="value"><?= htmlspecialchars($lead['email'] ?? '—', ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Phone</span><span class="value"><?= htmlspecialchars($lead['phone'] ?? '—', ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Company</span><span class="value"><?= htmlspecialchars($lead['company'] ?? '—', ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Source</span><span class="value"><?= htmlspecialchars(ucfirst($lead['source']), ENT_QUOTES, 'UTF-8') ?></span></div>
                <?php if (!empty($lead['message'])): ?>
                <div class="detail-row"><span class="label">Message</span><span class="value"><?= nl2br(htmlspecialchars($lead['message'], ENT_QUOTES, 'UTF-8')) ?></span></div>
                <?php endif; ?>
            </div>

            <div class="detail-card">
                <h3>Routing &amp; Ownership</h3>
                <div class="detail-row"><span class="label">Assigned To</span><span class="value"><?= htmlspecialchars($lead['assigned_to_name'] ?? 'Unassigned', ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Routed By</span><span class="value"><?= $lead['routed_by_rule_id'] ? 'Routing rule #' . (int) $lead['routed_by_rule_id'] : ($lead['assigned_to'] ? 'Round-robin' : '—') ?></span></div>

                <?php if ($lead['status'] === 'converted'): ?>
                <hr class="divider">
                <h3>Converted Records</h3>
                <?php if (!empty($lead['converted_account_id'])): ?>
                <div class="detail-row"><span class="label">Account</span><span class="value"><a href="index.php?route=accounts/view&id=<?= (int) $lead['converted_account_id'] ?>">View Account</a></span></div>
                <?php endif; ?>
                <?php if (!empty($lead['converted_contact_id'])): ?>
                <div class="detail-row"><span class="label">Contact</span><span class="value"><a href="index.php?route=contacts/view&id=<?= (int) $lead['converted_contact_id'] ?>">View Contact</a></span></div>
                <?php endif; ?>
                <?php if (!empty($lead['converted_deal_id'])): ?>
                <div class="detail-row"><span class="label">Deal</span><span class="value"><a href="index.php?route=deals/view&id=<?= (int) $lead['converted_deal_id'] ?>">View Deal</a></span></div>
                <?php endif; ?>
                <?php endif; ?>

                <hr class="divider">
                <h3>Record Info</h3>
                <div class="detail-row"><span class="label">Captured</span><span class="value"><?= htmlspecialchars(date('d M Y, H:i', strtotime($lead['created_at'])), ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Updated</span><span class="value"><?= htmlspecialchars(date('d M Y, H:i', strtotime($lead['updated_at'])), ENT_QUOTES, 'UTF-8') ?></span></div>
            </div>
        </div>

        <hr class="divider">

        <h2>Lead Timeline</h2>
        <div id="leadActivityTimeline" data-lead-id="<?= (int) $lead['id'] ?>">
            <ul class="timeline" id="leadTimelineList">
                <li class="empty-state">Loading activity&hellip;</li>
            </ul>
        </div>
    </main>
</div>

<div id="deleteConfirmModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3 id="deleteModalTitle">Confirm Delete</h3>
        <div id="deleteModalBody"><p>Are you sure you want to delete this lead? This action cannot be undone.</p></div>
        <div class="modal-actions">
            <button class="btn-secondary" id="deleteModalCancelBtn" type="button">Cancel</button>
            <button class="btn-danger" id="deleteModalConfirmBtn" type="button">Delete</button>
        </div>
    </div>
</div>

<div class="modal-overlay" id="convertLeadModal" style="display:none;">
    <div class="modal-box">
        <h3>Convert Lead</h3>
        <p>This creates (or links to an existing) Account and a new Contact from this lead's details.</p>
        <div class="form-group">
            <label><input type="checkbox" id="convert_create_deal"> Also create a Deal</label>
        </div>
        <div class="form-group" id="convertDealFields" style="display:none;">
            <label for="convert_deal_value">Deal Value</label>
            <input type="number" id="convert_deal_value" min="0" step="0.01" placeholder="0.00">
        </div>
        <div class="modal-actions">
            <button type="button" class="btn-secondary" id="convertCancelBtn">Cancel</button>
            <button type="button" class="btn-primary" id="convertConfirmBtn">Convert</button>
        </div>
    </div>
</div>

<script src="assets/js/app.js"></script>
<script src="assets/js/leads.js"></script>
</body>
</html>
