<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Edit Contact - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Edit Contact</p>
        <?php $activeNav = 'contacts'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div class="card-toolbar">
            <h2><?= htmlspecialchars(trim($contact['first_name'] . ' ' . $contact['last_name']), ENT_QUOTES, 'UTF-8') ?></h2>
            <a href="index.php?route=contacts/view&id=<?= (int) $contact['id'] ?>" class="btn-secondary">&larr; Back to Contact</a>
        </div>

        <div id="formAlert" class="alert" style="display:none;"></div>

        <form id="contactForm" data-mode="edit" data-contact-id="<?= (int) $contact['id'] ?>" novalidate>
            <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

            <div class="form-grid">
                <div class="form-group">
                    <label for="first_name">First Name *</label>
                    <input type="text" id="first_name" name="first_name" value="<?= htmlspecialchars($contact['first_name'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_first_name"></span>
                </div>

                <div class="form-group">
                    <label for="last_name">Last Name *</label>
                    <input type="text" id="last_name" name="last_name" value="<?= htmlspecialchars($contact['last_name'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_last_name"></span>
                </div>

                <div class="form-group">
                    <label for="email">Email</label>
                    <input type="text" id="email" name="email" value="<?= htmlspecialchars($contact['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_email"></span>
                </div>

                <div class="form-group">
                    <label for="phone">Phone</label>
                    <input type="text" id="phone" name="phone" value="<?= htmlspecialchars($contact['phone'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_phone"></span>
                </div>

                <div class="form-group">
                    <label for="mobile">Mobile</label>
                    <input type="text" id="mobile" name="mobile" value="<?= htmlspecialchars($contact['mobile'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_mobile"></span>
                </div>

                <div class="form-group">
                    <label for="job_title">Job Title</label>
                    <input type="text" id="job_title" name="job_title" value="<?= htmlspecialchars($contact['job_title'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_job_title"></span>
                </div>

                <div class="form-group full-width autocomplete-wrap">
                    <label for="account_search">Linked Account</label>
                    <input type="text" id="account_search" placeholder="Search accounts in your organization&hellip;" autocomplete="off"
                        value="<?= htmlspecialchars($contact['account']['company_name'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" id="account_id" name="account_id" value="<?= htmlspecialchars((string) ($contact['account_id'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    <div class="autocomplete-results" id="accountAutocompleteResults"></div>
                    <span class="field-error" id="err_account_id"></span>
                </div>

                <div class="form-group">
                    <label for="status">Status</label>
                    <select id="status" name="status">
                        <option value="active" <?= ($contact['status'] ?? 'active') === 'active' ? 'selected' : '' ?>>Active</option>
                        <option value="inactive" <?= ($contact['status'] ?? '') === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                    </select>
                    <span class="field-error" id="err_status"></span>
                </div>

                <div class="form-group full-width">
                    <label for="notes">Notes</label>
                    <textarea id="notes" name="notes" class="form-textarea"><?= htmlspecialchars($contact['notes'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
                    <span class="field-error" id="err_notes"></span>
                </div>
            </div>

            <div class="card-toolbar">
                <a href="index.php?route=contacts/view&id=<?= (int) $contact['id'] ?>" class="btn-secondary">Cancel</a>
                <button type="submit" class="btn-primary" id="contactSubmitBtn">Save Changes</button>
            </div>
        </form>
    </main>
</div>

<?php require __DIR__ . '/../partials/duplicate_modal.php'; ?>

<script src="assets/js/app.js"></script>
<script src="assets/js/crm.js"></script>
</body>
</html>
