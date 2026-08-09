<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Billing - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p><?= htmlspecialchars($tenant['organization_name'] ?? '', ENT_QUOTES, 'UTF-8') ?> &mdash; Billing</p>
        <?php $activeNav = 'billing'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <?php if ($data === null): ?>
            <p class="empty-state">No subscription found for this tenant.</p>
        <?php else: ?>
            <?php
                $subscription = $data['subscription'];
                $plan = $data['plan'];
                $status = $subscription['status'];
            ?>

            <?php if ($status === 'grace'): ?>
                <div class="grace-banner">
                    <strong>Your subscription expired on <?= htmlspecialchars(date('d F Y', strtotime($subscription['renewal_date'])), ENT_QUOTES, 'UTF-8') ?>.</strong>
                    You're in a grace period until <?= htmlspecialchars(date('d F Y', strtotime((string) $subscription['grace_until'])), ENT_QUOTES, 'UTF-8') ?>
                    with limited (CRM-only) access. Renew or change your plan below to avoid suspension.
                </div>
            <?php elseif ($status === 'suspended'): ?>
                <div class="suspended-banner">
                    <strong>Your subscription is suspended.</strong>
                    Paid modules are disabled. Renew your plan below to restore access.
                </div>
            <?php endif; ?>

            <div class="card-toolbar">
                <h2>Billing Overview</h2>
                <a href="index.php?route=billing/plans" class="btn-primary">Upgrade / Downgrade Plan</a>
            </div>

            <div class="billing-grid">
                <div class="billing-card">
                    <h3>Current Subscription</h3>
                    <div class="billing-price">
                        <?= htmlspecialchars($plan['plan_name'], ENT_QUOTES, 'UTF-8') ?>
                        <span>$<?= number_format((float) $plan['price'], 2) ?> / month</span>
                    </div>
                    <div class="billing-stat-row">
                        <span class="label">Status</span>
                        <span class="status-badge status-<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                    <div class="billing-stat-row">
                        <span class="label">Subscription start</span>
                        <span><?= htmlspecialchars(date('d F Y', strtotime($subscription['created_at'])), ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                    <div class="billing-stat-row">
                        <span class="label">Renewal date</span>
                        <span><?= htmlspecialchars(date('d F Y', strtotime($subscription['renewal_date'])), ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                    <div class="billing-stat-row">
                        <span class="label">Enabled modules</span>
                        <span></span>
                    </div>
                    <ul class="module-tag-list">
                        <?php foreach ($data['enabled_modules'] as $module): ?>
                            <li class="module-tag"><?= htmlspecialchars(ucfirst($module), ENT_QUOTES, 'UTF-8') ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>

                <div class="billing-card">
                    <h3>Usage</h3>
                    <div class="billing-stat-row">
                        <span class="label">Agents</span>
                        <span><?= (int) $data['current_agents'] ?> / <?= (int) $data['max_agents'] ?> used</span>
                    </div>
                    <div class="usage-bar-track">
                        <?php
                            $pct = $data['usage_percent'];
                            $fillClass = $pct >= 90 ? 'danger' : ($pct >= 70 ? 'warn' : '');
                        ?>
                        <div class="usage-bar-fill <?= $fillClass ?>" style="width: <?= (int) $pct ?>%;"></div>
                    </div>
                    <p style="font-size:13px;color:var(--color-muted);margin:0 0 14px;"><?= (int) $pct ?>% of agent limit used</p>

                    <div class="billing-stat-row">
                        <span class="label">Remaining agent seats</span>
                        <span><?= (int) $data['remaining_agents'] ?></span>
                    </div>
                    <div class="billing-stat-row">
                        <span class="label">Max agents (plan limit)</span>
                        <span><?= (int) $data['max_agents'] ?></span>
                    </div>
                </div>
            </div>

            <div class="card-toolbar">
                <a href="index.php?route=billing/invoices" class="btn-secondary">View Invoices</a>
                <a href="index.php?route=billing/payments" class="btn-secondary">View Payment History</a>
            </div>
        <?php endif; ?>
    </main>
</div>

<script src="assets/js/app.js"></script>
</body>
</html>
