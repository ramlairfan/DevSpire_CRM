<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Contacts - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Contacts</p>
        <?php $activeNav = 'contacts'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div id="formAlert" class="alert" style="display:none;"></div>

        <div class="list-toolbar">
            <div class="search-bar">
                <input type="text" id="contactSearchInput" placeholder="Search by name, email, phone, or company">
                <select id="contactStatusFilter">
                    <option value="">All statuses</option>
                    <option value="active">Active</option>
                    <option value="inactive">Inactive</option>
                </select>
                <select id="contactIndustryFilter">
                    <option value="">All industries</option>
                </select>
                <select id="contactRegionFilter">
                    <option value="">All regions</option>
                </select>
                <div class="tag-filter" id="tagFilterWrap">
                    <button type="button" class="tag-filter-toggle" id="tagFilterToggle" aria-haspopup="true" aria-expanded="false">
                        Tags<span class="tag-filter-count" id="tagFilterCount" style="display:none;"></span>
                    </button>
                    <div class="tag-filter-panel" id="tagFilterPanel" style="display:none;">
                        <div class="tag-checklist" id="tagFilterChecklist">
                            <span class="empty-state">Loading tags&hellip;</span>
                        </div>
                    </div>
                </div>
                <button type="button" class="btn-secondary" id="clearContactFiltersBtn">Clear Filters</button>
            </div>
            <div class="action-links">
                <a href="index.php?route=contacts/import" class="btn-secondary">Import CSV</a>
                <a href="index.php?route=contacts/create" class="btn-primary">+ New Contact</a>
            </div>
        </div>

        <div class="active-filters" id="activeContactFilters" style="display:none;"></div>

        <table class="data-table">
            <thead>
                <tr>
                    <th>Full Name</th>
                    <th>Company</th>
                    <th>Email</th>
                    <th>Phone</th>
                    <th>Mobile</th>
                    <th>Job Title</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody id="contactsTableBody">
                <tr><td colspan="8" class="empty-state">Loading contacts&hellip;</td></tr>
            </tbody>
        </table>

        <div class="pagination-bar">
            <span id="contactsPaginationSummary"></span>
            <div class="pagination-controls" id="contactsPaginationControls"></div>
        </div>
    </main>
</div>

<?php require __DIR__ . '/../partials/delete_modal.php'; ?>

<script src="assets/js/app.js"></script>
<script src="assets/js/crm.js"></script>
</body>
</html>
