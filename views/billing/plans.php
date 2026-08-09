<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Plans - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Upgrade or Downgrade Your Plan</p>
        <?php $activeNav = 'plans'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div id="formAlert" class="alert" style="display:none;"></div>

        <div class="plan-card-grid">
            <?php foreach ($plans as $plan): ?>
                <?php
                    $modules = json_decode((string) $plan['enabled_modules'], true);
                    $modules = is_array($modules) ? $modules : [];
                ?>
                <div class="plan-card <?= $plan['is_current'] ? 'current' : '' ?>">
                    <h3><?= htmlspecialchars($plan['plan_name'], ENT_QUOTES, 'UTF-8') ?></h3>
                    <div class="billing-price">
                        $<?= number_format((float) $plan['price'], 2) ?>
                        <span>/ month</span>
                    </div>
                    <ul class="plan-feature-list">
                        <li>Up to <?= (int) $plan['max_agents'] ?> agents</li>
                        <?php foreach ($modules as $module): ?>
                            <li>&#10003; <?= htmlspecialchars(ucfirst($module), ENT_QUOTES, 'UTF-8') ?> module</li>
                        <?php endforeach; ?>
                        <?php if (!empty($plan['feature_limits'])): ?>
                            <li style="color:var(--color-muted);"><?= htmlspecialchars($plan['feature_limits'], ENT_QUOTES, 'UTF-8') ?></li>
                        <?php endif; ?>
                    </ul>

                    <?php if ($plan['is_current']): ?>
                        <button class="btn-secondary" disabled>Current Plan</button>
                    <?php else: ?>
                        <button
                            class="btn-primary plan-select-btn"
                            data-plan-id="<?= (int) $plan['id'] ?>"
                            data-plan-name="<?= htmlspecialchars($plan['plan_name'], ENT_QUOTES, 'UTF-8') ?>"
                        >Select Plan</button>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </main>
</div>

<div id="planChangeModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3 id="modalTitle">Confirm Plan Change</h3>
        <div id="modalBody"><p class="empty-state">Loading&hellip;</p></div>
        <div class="modal-actions">
            <button class="btn-secondary" id="modalCancelBtn" type="button">Cancel</button>
            <button class="btn-primary" id="modalConfirmBtn" type="button" disabled>Confirm</button>
        </div>
    </div>
</div>

<script src="assets/js/app.js"></script>
<script src="assets/js/billing.js"></script>
</body>
</html>
