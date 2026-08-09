<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Accounts - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Accounts</p>
        <?php $activeNav = 'accounts'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div id="formAlert" class="alert" style="display:none;"></div>

        <div class="list-toolbar">
            <div class="search-bar">
                <input type="text" id="accountSearchInput" placeholder="Search by company, industry, phone, or email">
                <select id="accountStatusFilter">
                    <option value="">All statuses</option>
                    <option value="active">Active</option>
                    <option value="inactive">Inactive</option>
                </select>
            </div>
            <a href="index.php?route=accounts/create" class="btn-primary">+ New Account</a>
        </div>

        <table class="data-table">
            <thead>
                <tr>
                    <th>Company Name</th>
                    <th>Industry</th>
                    <th>Phone</th>
                    <th>Email</th>
                    <th>Website</th>
                    <th>Status</th>
                    <th>Contacts</th>
                    <th>Created</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody id="accountsTableBody">
                <tr><td colspan="9" class="empty-state">Loading accounts&hellip;</td></tr>
            </tbody>
        </table>

        <div class="pagination-bar">
            <span id="accountsPaginationSummary"></span>
            <div class="pagination-controls" id="accountsPaginationControls"></div>
        </div>
    </main>
</div>

<?php require __DIR__ . '/../partials/delete_modal.php'; ?>

<script src="assets/js/app.js"></script>
<script src="assets/js/crm.js"></script>
</body>
</html>
