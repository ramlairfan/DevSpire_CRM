<?php
/**
 * views/contacts/import.php
 *
 * Sprint 03, Module 2 — Contact CSV Import. Reuses the project's
 * existing layout (.page/.card/.form-group), shared nav partial, and
 * CSRF/alert conventions from views/tenant/branding.php (the other
 * file-upload page in the app).
 *
 * Expects (set by ContactController::importPage()):
 *   $csrfToken string
 */
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Import Contacts - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Import Contacts</p>
        <?php $activeNav = 'contacts'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div class="card-toolbar">
            <h2>Import Contacts from CSV</h2>
            <div class="action-links">
                <a href="index.php?route=contacts" class="btn-secondary">&larr; Back to Contacts</a>
            </div>
        </div>

        <div id="formAlert" class="alert" hidden></div>

        <div class="detail-card">
            <h3>CSV Format</h3>
            <p class="subtitle">
                First row must be a header row. Required columns: <strong>first_name</strong>, <strong>last_name</strong>.
                Optional columns: <strong>email</strong>, <strong>phone</strong>, <strong>mobile</strong>, <strong>job_title</strong>, <strong>status</strong> (active/inactive, defaults to active).
                Rows that fail validation or match an existing contact by email/phone are skipped and reported below &mdash; everything else in the file still gets imported.
                Max file size 2&nbsp;MB, max 500 rows.
            </p>
        </div>

        <div class="form-group">
            <label for="csv_file">CSV File</label>
            <input type="file" id="csv_file" name="csv_file" accept=".csv,text/csv">
            <span class="field-error" id="err_csv_file"></span>
        </div>

        <button type="button" id="importContactsBtn" class="btn-primary">Upload &amp; Import</button>

        <div id="importResults" class="import-results" hidden>
            <h3>Results</h3>
            <div class="import-summary" id="importSummary"></div>

            <div id="importDuplicatesBlock" hidden>
                <h4>Skipped (already exists)</h4>
                <ul class="import-issue-list" id="importDuplicatesList"></ul>
            </div>

            <div id="importErrorsBlock" hidden>
                <h4>Skipped (validation errors)</h4>
                <ul class="import-issue-list" id="importErrorsList"></ul>
            </div>
        </div>
    </main>
</div>

<script src="assets/js/app.js"></script>
<script src="assets/js/crm.js"></script>
</body>
</html>
