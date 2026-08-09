<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Edit Account - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Edit Account</p>
        <?php $activeNav = 'accounts'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div class="card-toolbar">
            <h2><?= htmlspecialchars($account['company_name'], ENT_QUOTES, 'UTF-8') ?></h2>
            <div class="action-links">
                <a href="index.php?route=accounts/view&id=<?= (int) $account['id'] ?>" class="btn-secondary">&larr; Back to Account</a>
            </div>
        </div>

        <div id="formAlert" class="alert" style="display:none;"></div>

        <form id="accountForm" data-mode="edit" data-account-id="<?= (int) $account['id'] ?>" novalidate>
            <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

            <div class="form-grid">
                <div class="form-group full-width">
                    <label for="company_name">Company Name *</label>
                    <input type="text" id="company_name" name="company_name" value="<?= htmlspecialchars($account['company_name'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_company_name"></span>
                </div>

                <div class="form-group">
                    <label for="industry">Industry</label>
                    <input type="text" id="industry" name="industry" value="<?= htmlspecialchars($account['industry'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_industry"></span>
                </div>

                <div class="form-group">
                    <label for="website">Website</label>
                    <input type="text" id="website" name="website" value="<?= htmlspecialchars($account['website'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_website"></span>
                </div>

                <div class="form-group">
                    <label for="phone">Phone</label>
                    <input type="text" id="phone" name="phone" value="<?= htmlspecialchars($account['phone'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_phone"></span>
                </div>

                <div class="form-group">
                    <label for="email">Email</label>
                    <input type="text" id="email" name="email" value="<?= htmlspecialchars($account['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_email"></span>
                </div>

                <div class="form-group">
                    <label for="billing_address">Billing Address</label>
                    <input type="text" id="billing_address" name="billing_address" value="<?= htmlspecialchars($account['billing_address'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_billing_address"></span>
                </div>

                <div class="form-group">
                    <label for="shipping_address">Shipping Address</label>
                    <input type="text" id="shipping_address" name="shipping_address" value="<?= htmlspecialchars($account['shipping_address'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_shipping_address"></span>
                </div>

                <div class="form-group">
                    <label for="city">City</label>
                    <input type="text" id="city" name="city" value="<?= htmlspecialchars($account['city'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_city"></span>
                </div>

                <div class="form-group">
                    <label for="state">State</label>
                    <input type="text" id="state" name="state" value="<?= htmlspecialchars($account['state'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_state"></span>
                </div>

                <div class="form-group">
                    <label for="country">Country</label>
                    <input type="text" id="country" name="country" value="<?= htmlspecialchars($account['country'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_country"></span>
                </div>

                <div class="form-group">
                    <label for="postal_code">Postal Code</label>
                    <input type="text" id="postal_code" name="postal_code" value="<?= htmlspecialchars($account['postal_code'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_postal_code"></span>
                </div>

                <div class="form-group">
                    <label for="status">Status</label>
                    <select id="status" name="status">
                        <option value="active" <?= ($account['status'] ?? 'active') === 'active' ? 'selected' : '' ?>>Active</option>
                        <option value="inactive" <?= ($account['status'] ?? '') === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                    </select>
                    <span class="field-error" id="err_status"></span>
                </div>

                <div class="form-group full-width">
                    <label for="notes">Notes</label>
                    <textarea id="notes" name="notes" class="form-textarea"><?= htmlspecialchars($account['notes'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
                    <span class="field-error" id="err_notes"></span>
                </div>
            </div>

            <div class="card-toolbar">
                <a href="index.php?route=accounts/view&id=<?= (int) $account['id'] ?>" class="btn-secondary">Cancel</a>
                <button type="submit" class="btn-primary" id="accountSubmitBtn">Save Changes</button>
            </div>
        </form>
    </main>
</div>

<?php require __DIR__ . '/../partials/duplicate_modal.php'; ?>

<script src="assets/js/app.js"></script>
<script src="assets/js/crm.js"></script>
</body>
</html>
