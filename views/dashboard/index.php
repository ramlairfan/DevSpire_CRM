<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<?php
    // Sprint 02, Module 2 (CRM-1.4) Part 2 — browser title reflects the
    // tenant's branded workspace name once set, falling back to the
    // app default otherwise.
    $brandedWorkspaceName = trim((string) ($branding['workspace_name'] ?? ''));
    $pageTitle = $brandedWorkspaceName !== '' ? $brandedWorkspaceName . ' - Dashboard' : 'Dashboard - DevSpire CRM';
?>
<title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p><?= htmlspecialchars($tenant['organization_name'] ?? '', ENT_QUOTES, 'UTF-8') ?> &mdash; Dashboard</p>
        <?php $activeNav = 'dashboard'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div class="card-toolbar">
            <h2>Welcome, <?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') ?></h2>
            <form id="logoutForm">
                <button type="submit" class="btn-primary">Log Out</button>
            </form>
        </div>

        <?php if (!empty($branding['logo']) || $brandedWorkspaceName !== '' || !empty($branding['support_email'])): ?>
        <div class="branding-banner">
            <?php if (!empty($branding['logo'])): ?>
                <img src="<?= htmlspecialchars($branding['logo'], ENT_QUOTES, 'UTF-8') ?>" alt="Workspace logo" class="branding-banner-logo">
            <?php endif; ?>
            <div>
                <?php if ($brandedWorkspaceName !== ''): ?>
                    <div class="branding-banner-name"><?= htmlspecialchars($brandedWorkspaceName, ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>
                <?php if (!empty($branding['support_email'])): ?>
                    <div class="branding-banner-email">Support: <?= htmlspecialchars($branding['support_email'], ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <ul class="summary-list">
            <li><strong>Organization:</strong> <?= htmlspecialchars($tenant['organization_name'] ?? '', ENT_QUOTES, 'UTF-8') ?></li>
            <li><strong>Industry:</strong> <?= htmlspecialchars($tenant['industry'] ?? '', ENT_QUOTES, 'UTF-8') ?></li>
            <li><strong>Workspace:</strong> <?= htmlspecialchars($workspace['workspace_name'] ?? '', ENT_QUOTES, 'UTF-8') ?></li>
            <li><strong>Your roles:</strong> <?= htmlspecialchars(implode(', ', $roles), ENT_QUOTES, 'UTF-8') ?></li>
        </ul>

        <?php if ($overdueSummary['count'] > 0): ?>
        <hr class="divider">

        <div class="card-toolbar">
            <h2>Overdue Tasks
                <span class="status-badge status-suspended"><?= (int) $overdueSummary['count'] ?></span>
            </h2>
            <a href="index.php?route=tasks" class="btn-secondary">View Tasks</a>
        </div>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Title</th>
                    <th>Due Date</th>
                    <th>Assigned To</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach (array_slice($overdueSummary['tasks'], 0, 10) as $overdueTask): ?>
                    <tr>
                        <td><a href="index.php?route=tasks/edit&id=<?= (int) $overdueTask['id'] ?>"><?= htmlspecialchars($overdueTask['title'], ENT_QUOTES, 'UTF-8') ?></a></td>
                        <td><?= htmlspecialchars((string) $overdueTask['due_date'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($overdueTask['assigned_to_name'] ?? 'Unassigned', ENT_QUOTES, 'UTF-8') ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>

        <hr class="divider">

        <h2>Recent Activity</h2>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Action</th>
                    <th>Details</th>
                    <th>When</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($auditLog)): ?>
                    <tr><td colspan="3">No activity yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($auditLog as $entry): ?>
                        <tr>
                            <td><?= htmlspecialchars($entry['action'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($entry['description'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($entry['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </main>
</div>

<script src="assets/js/app.js"></script>
</body>
</html>
