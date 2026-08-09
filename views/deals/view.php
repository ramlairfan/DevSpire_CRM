<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars($deal['title'], ENT_QUOTES, 'UTF-8') ?> - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Deal Details</p>
        <?php $activeNav = 'deals'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div id="formAlert" class="alert" style="display:none;"></div>

        <div class="card-toolbar">
            <h2><?= htmlspecialchars($deal['title'], ENT_QUOTES, 'UTF-8') ?>
                <span class="status-badge status-<?= $deal['status'] === 'won' ? 'active' : ($deal['status'] === 'lost' ? 'suspended' : 'pending') ?>">
                    <?= htmlspecialchars(ucfirst($deal['status']), ENT_QUOTES, 'UTF-8') ?>
                </span>
            </h2>
            <div class="action-links">
                <a href="index.php?route=deals" class="btn-secondary">&larr; Back to Deals</a>
                <button type="button" class="btn-primary"
                    id="sendEmailBtn"
                    data-deal-id="<?= (int) $deal['id'] ?>"
                >Send Email</button>
                <a href="index.php?route=deals/edit&id=<?= (int) $deal['id'] ?>" class="btn-primary">Edit</a>
                <button type="button" class="btn-danger"
                    id="deleteDealBtn"
                    data-id="<?= (int) $deal['id'] ?>"
                    data-name="<?= htmlspecialchars($deal['title'], ENT_QUOTES, 'UTF-8') ?>"
                >Delete</button>
            </div>
        </div>

        <div class="detail-grid">
            <div class="detail-card">
                <h3>Deal Information</h3>
                <div class="detail-row"><span class="label">Stage</span><span class="value"><?= htmlspecialchars($deal['stage_name'] ?? '—', ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Value</span><span class="value"><?= htmlspecialchars($deal['currency'], ENT_QUOTES, 'UTF-8') ?> <?= number_format((float) $deal['value'], 2) ?></span></div>
                <div class="detail-row"><span class="label">Expected Close</span><span class="value"><?= htmlspecialchars($deal['expected_close_date'] ?? '—', ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Account</span><span class="value">
                    <?php if (!empty($deal['account_id'])): ?>
                        <a href="index.php?route=accounts/view&id=<?= (int) $deal['account_id'] ?>"><?= htmlspecialchars($deal['account_name'] ?? '—', ENT_QUOTES, 'UTF-8') ?></a>
                    <?php else: ?>—<?php endif; ?>
                </span></div>
                <div class="detail-row"><span class="label">Contact</span><span class="value">
                    <?php if (!empty($deal['contact_id'])): ?>
                        <a href="index.php?route=contacts/view&id=<?= (int) $deal['contact_id'] ?>"><?= htmlspecialchars(trim((string) ($deal['contact_name'] ?? '')), ENT_QUOTES, 'UTF-8') ?></a>
                    <?php else: ?>—<?php endif; ?>
                </span></div>
                <?php if (!empty($deal['lost_reason'])): ?>
                <div class="detail-row"><span class="label">Lost Reason</span><span class="value"><?= htmlspecialchars($deal['lost_reason'], ENT_QUOTES, 'UTF-8') ?></span></div>
                <?php endif; ?>
                <?php if (!empty($deal['notes'])): ?>
                <div class="detail-row"><span class="label">Notes</span><span class="value"><?= nl2br(htmlspecialchars($deal['notes'], ENT_QUOTES, 'UTF-8')) ?></span></div>
                <?php endif; ?>
            </div>

            <div class="detail-card">
                <h3>Move Deal</h3>
                <div class="form-group">
                    <label for="moveStageSelect">Move to stage</label>
                    <select id="moveStageSelect" data-current-stage="<?= (int) $deal['stage_id'] ?>"></select>
                </div>
                <button type="button" class="btn-primary" id="moveStageBtn" data-deal-id="<?= (int) $deal['id'] ?>">Move Deal</button>

                <hr class="divider">
                <h3>Record Info</h3>
                <div class="detail-row"><span class="label">Created</span><span class="value"><?= htmlspecialchars(date('d M Y, H:i', strtotime($deal['created_at'])), ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Updated</span><span class="value"><?= htmlspecialchars(date('d M Y, H:i', strtotime($deal['updated_at'])), ENT_QUOTES, 'UTF-8') ?></span></div>
            </div>
        </div>

        <hr class="divider">

        <h2>Deal Timeline</h2>
        <div id="dealActivityTimeline" data-deal-id="<?= (int) $deal['id'] ?>">
            <ul class="timeline" id="dealTimelineList">
                <li class="empty-state">Loading activity&hellip;</li>
            </ul>
        </div>
    </main>
</div>

<div id="deleteConfirmModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3 id="deleteModalTitle">Confirm Delete</h3>
        <div id="deleteModalBody"><p>Are you sure you want to delete this deal? This action cannot be undone.</p></div>
        <div class="modal-actions">
            <button class="btn-secondary" id="deleteModalCancelBtn" type="button">Cancel</button>
            <button class="btn-danger" id="deleteModalConfirmBtn" type="button">Delete</button>
        </div>
    </div>
</div>

<div class="modal-overlay" id="lostReasonModal" style="display:none;">
    <div class="modal-box">
        <h3>Mark Deal as Lost</h3>
        <div class="form-group">
            <label for="lost_reason">Reason (optional)</label>
            <input type="text" id="lost_reason" placeholder="e.g. Went with a competitor">
        </div>
        <div class="modal-actions">
            <button type="button" class="btn-secondary" id="lostReasonCancelBtn">Cancel</button>
            <button type="button" class="btn-danger" id="lostReasonConfirmBtn">Confirm</button>
        </div>
    </div>
</div>

<?php require __DIR__ . '/../partials/send_email_modal.php'; ?>

<script src="assets/js/app.js"></script>
<script src="assets/js/deals.js"></script>
</body>
</html>
