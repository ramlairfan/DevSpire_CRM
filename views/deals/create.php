<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>New Deal - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>New Deal</p>
        <?php $activeNav = 'deals'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div class="card-toolbar">
            <h2>New Deal</h2>
            <a href="index.php?route=deals" class="btn-secondary">&larr; Back to Deals</a>
        </div>

        <div id="formAlert" class="alert" style="display:none;"></div>

        <form id="dealForm" data-mode="create" novalidate>
            <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

            <div class="form-grid">
                <div class="form-group full-width">
                    <label for="title">Deal Title *</label>
                    <input type="text" id="title" name="title" placeholder="e.g. Acme Corp — Annual Contract">
                    <span class="field-error" id="err_title"></span>
                </div>

                <div class="form-group autocomplete-wrap">
                    <label for="account_search">Linked Account</label>
                    <input type="text" id="account_search" placeholder="Search accounts&hellip;" autocomplete="off">
                    <input type="hidden" id="account_id" name="account_id">
                    <div class="autocomplete-results" id="accountAutocompleteResults"></div>
                    <span class="field-error" id="err_account_id"></span>
                </div>

                <div class="form-group autocomplete-wrap">
                    <label for="contact_search">Linked Contact</label>
                    <input type="text" id="contact_search" placeholder="Search contacts&hellip;" autocomplete="off">
                    <input type="hidden" id="contact_id" name="contact_id">
                    <div class="autocomplete-results" id="contactAutocompleteResults"></div>
                    <span class="field-error" id="err_contact_id"></span>
                </div>

                <div class="form-group">
                    <label for="stage_id">Pipeline Stage</label>
                    <select id="stage_id" name="stage_id"></select>
                    <span class="field-error" id="err_stage_id"></span>
                </div>

                <div class="form-group">
                    <label for="owner_id">Owner</label>
                    <select id="owner_id" name="owner_id">
                        <option value="">Unassigned</option>
                    </select>
                    <span class="field-error" id="err_owner_id"></span>
                </div>

                <div class="form-group">
                    <label for="value">Deal Value</label>
                    <input type="number" id="value" name="value" min="0" step="0.01" placeholder="0.00">
                    <span class="field-error" id="err_value"></span>
                </div>

                <div class="form-group">
                    <label for="currency">Currency</label>
                    <input type="text" id="currency" name="currency" maxlength="3" value="USD" style="text-transform:uppercase;">
                    <span class="field-error" id="err_currency"></span>
                </div>

                <div class="form-group">
                    <label for="expected_close_date">Expected Close Date</label>
                    <input type="date" id="expected_close_date" name="expected_close_date">
                    <span class="field-error" id="err_expected_close_date"></span>
                </div>

                <div class="form-group full-width">
                    <label for="notes">Notes</label>
                    <textarea id="notes" name="notes" class="form-textarea"></textarea>
                    <span class="field-error" id="err_notes"></span>
                </div>
            </div>

            <div class="card-toolbar">
                <a href="index.php?route=deals" class="btn-secondary">Cancel</a>
                <button type="submit" class="btn-primary" id="dealSubmitBtn">Create Deal</button>
            </div>
        </form>
    </main>
</div>

<script src="assets/js/app.js"></script>
<script src="assets/js/deals.js"></script>
</body>
</html>
