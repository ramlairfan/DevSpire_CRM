<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Deals - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Deals Pipeline</p>
        <?php $activeNav = 'deals'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div class="card-toolbar">
            <h2>Deals</h2>
            <div style="display:flex; gap:8px;">
                <a href="index.php?route=pipeline" class="btn-secondary">Pipeline Settings</a>
                <a href="index.php?route=deals/create" class="btn-primary">+ New Deal</a>
            </div>
        </div>

        <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <div id="formAlert" class="alert" style="display:none;"></div>

        <div id="kanbanBoard" class="kanban-board">
            <div class="empty-state">Loading pipeline&hellip;</div>
        </div>
    </main>
</div>

<!-- Lost reason modal (shown when a deal is dropped onto a "lost" stage) -->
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

<script src="assets/js/app.js"></script>
<script src="assets/js/deals.js"></script>
</body>
</html>
