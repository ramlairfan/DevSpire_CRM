<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Email Templates - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Email Templates</p>
        <?php $activeNav = 'email-templates'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div id="formAlert" class="alert" style="display:none;"></div>

        <!-- Sprint 06, Module 1, Part 3 — Email Open/Click Tracking
             settings. Reuses this page's existing .card/.checkbox-row
             styling and CSRF/fetch conventions (assets/js/app.js)
             rather than a new settings page; restricted to Tenant
             Admin/Manager the same way this whole page already is
             (see index.php's 'email-templates' route guard). -->
        <section class="tracking-settings" id="trackingSettingsSection">
            <h2>Email Tracking</h2>
            <p class="subtitle">Optionally track when outbound CRM emails are opened or their links are clicked.</p>
            <div class="checkbox-row">
                <label><input type="checkbox" id="trackEmailOpens"> Track email opens</label>
                <label><input type="checkbox" id="trackEmailClicks"> Track link clicks</label>
            </div>
            <button type="button" id="saveTrackingSettingsBtn" class="btn-secondary">Save Tracking Settings</button>
        </section>

        <hr class="divider">

        <div class="list-toolbar">
            <div class="search-bar">
                <input type="text" id="templateSearchInput" placeholder="Search by template name or subject">
                <select id="templateStatusFilter">
                    <option value="">All statuses</option>
                    <option value="active">Active</option>
                    <option value="inactive">Inactive</option>
                </select>
            </div>
            <a href="index.php?route=email-templates/create" class="btn-primary">+ New Template</a>
        </div>

        <table class="data-table">
            <thead>
                <tr>
                    <th>Template Name</th>
                    <th>Subject</th>
                    <th>Status</th>
                    <th>Created</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody id="templatesTableBody">
                <tr><td colspan="5" class="empty-state">Loading templates&hellip;</td></tr>
            </tbody>
        </table>

        <div class="pagination-bar">
            <span id="templatesPaginationSummary"></span>
            <div class="pagination-controls" id="templatesPaginationControls"></div>
        </div>
    </main>
</div>

<?php require __DIR__ . '/../partials/delete_modal.php'; ?>

<script src="assets/js/app.js"></script>
<script src="assets/js/email_templates.js"></script>
<script src="assets/js/email_tracking_settings.js"></script>
</body>
</html>
