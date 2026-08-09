<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Edit Deal - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Edit Deal</p>
        <?php $activeNav = 'deals'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div class="card-toolbar">
            <h2>Edit Deal</h2>
            <a href="index.php?route=deals/view&id=<?= (int) $deal['id'] ?>" class="btn-secondary">&larr; Back to Deal</a>
        </div>

        <div id="formAlert" class="alert" style="display:none;"></div>

        <form id="dealForm" data-mode="edit" data-deal-id="<?= (int) $deal['id'] ?>" novalidate>
            <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

            <div class="form-grid">
                <div class="form-group full-width">
                    <label for="title">Deal Title *</label>
                    <input type="text" id="title" name="title" value="<?= htmlspecialchars($deal['title'], ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_title"></span>
                </div>

                <div class="form-group autocomplete-wrap">
                    <label for="account_search">Linked Account</label>
                    <input type="text" id="account_search" value="<?= htmlspecialchars($deal['account_name'] ?? '', ENT_QUOTES, 'UTF-8') ?>" autocomplete="off">
                    <input type="hidden" id="account_id" name="account_id" value="<?= htmlspecialchars((string) ($deal['account_id'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    <div class="autocomplete-results" id="accountAutocompleteResults"></div>
                    <span class="field-error" id="err_account_id"></span>
                </div>

                <div class="form-group autocomplete-wrap">
                    <label for="contact_search">Linked Contact</label>
                    <input type="text" id="contact_search" value="<?= htmlspecialchars(trim((string) ($deal['contact_name'] ?? '')), ENT_QUOTES, 'UTF-8') ?>" autocomplete="off">
                    <input type="hidden" id="contact_id" name="contact_id" value="<?= htmlspecialchars((string) ($deal['contact_id'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    <div class="autocomplete-results" id="contactAutocompleteResults"></div>
                    <span class="field-error" id="err_contact_id"></span>
                </div>

                <div class="form-group">
                    <label for="owner_id">Owner</label>
                    <select id="owner_id" name="owner_id" data-selected="<?= htmlspecialchars((string) ($deal['owner_id'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                        <option value="">Unassigned</option>
                    </select>
                    <span class="field-error" id="err_owner_id"></span>
                </div>

                <div class="form-group">
                    <label for="value">Deal Value</label>
                    <input type="number" id="value" name="value" min="0" step="0.01" value="<?= htmlspecialchars((string) $deal['value'], ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_value"></span>
                </div>

                <div class="form-group">
                    <label for="currency">Currency</label>
                    <input type="text" id="currency" name="currency" maxlength="3" value="<?= htmlspecialchars($deal['currency'], ENT_QUOTES, 'UTF-8') ?>" style="text-transform:uppercase;">
                    <span class="field-error" id="err_currency"></span>
                </div>

                <div class="form-group">
                    <label for="expected_close_date">Expected Close Date</label>
                    <input type="date" id="expected_close_date" name="expected_close_date" value="<?= htmlspecialchars((string) ($deal['expected_close_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_expected_close_date"></span>
                </div>

                <div class="form-group full-width">
                    <label for="notes">Notes</label>
                    <textarea id="notes" name="notes" class="form-textarea"><?= htmlspecialchars((string) ($deal['notes'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                    <span class="field-error" id="err_notes"></span>
                </div>
            </div>

            <p class="subtitle">To move this deal to a different pipeline stage, use the <a href="index.php?route=deals">Deals board</a> — drag the card, or open it and use "Move to...".</p>

            <div class="card-toolbar">
                <a href="index.php?route=deals/view&id=<?= (int) $deal['id'] ?>" class="btn-secondary">Cancel</a>
                <button type="submit" class="btn-primary" id="dealSubmitBtn">Save Changes</button>
            </div>
        </form>
    </main>
</div>

<script src="assets/js/app.js"></script>
<script src="assets/js/deals.js"></script>
</body>
</html>
