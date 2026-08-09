<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Edit Lead - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Edit Lead</p>
        <?php $activeNav = 'leads'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div class="card-toolbar">
            <h2>Edit Lead</h2>
            <a href="index.php?route=leads/view&id=<?= (int) $lead['id'] ?>" class="btn-secondary">&larr; Back to Lead</a>
        </div>

        <div id="formAlert" class="alert" style="display:none;"></div>

        <form id="leadForm" data-mode="edit" data-lead-id="<?= (int) $lead['id'] ?>" novalidate>
            <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

            <div class="form-grid">
                <div class="form-group">
                    <label for="first_name">First Name *</label>
                    <input type="text" id="first_name" name="first_name" value="<?= htmlspecialchars($lead['first_name'], ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_first_name"></span>
                </div>

                <div class="form-group">
                    <label for="last_name">Last Name</label>
                    <input type="text" id="last_name" name="last_name" value="<?= htmlspecialchars((string) ($lead['last_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_last_name"></span>
                </div>

                <div class="form-group">
                    <label for="email">Email</label>
                    <input type="text" id="email" name="email" value="<?= htmlspecialchars((string) ($lead['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_email"></span>
                </div>

                <div class="form-group">
                    <label for="phone">Phone</label>
                    <input type="text" id="phone" name="phone" value="<?= htmlspecialchars((string) ($lead['phone'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_phone"></span>
                </div>

                <div class="form-group">
                    <label for="company">Company</label>
                    <input type="text" id="company" name="company" value="<?= htmlspecialchars((string) ($lead['company'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_company"></span>
                </div>

                <div class="form-group">
                    <label for="status">Status</label>
                    <select id="status" name="status">
                        <?php foreach (['new', 'contacted', 'qualified', 'disqualified', 'converted'] as $statusOption): ?>
                            <option value="<?= $statusOption ?>" <?= $lead['status'] === $statusOption ? 'selected' : '' ?>><?= ucfirst($statusOption) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="field-error" id="err_status"></span>
                </div>

                <div class="form-group">
                    <label for="assigned_to">Assigned To</label>
                    <select id="assigned_to" name="assigned_to" data-selected="<?= htmlspecialchars((string) ($lead['assigned_to'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                        <option value="">Unassigned</option>
                    </select>
                    <span class="field-error" id="err_assigned_to"></span>
                </div>

                <div class="form-group full-width">
                    <label for="message">Message / Notes</label>
                    <textarea id="message" name="message" class="form-textarea"><?= htmlspecialchars((string) ($lead['message'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                    <span class="field-error" id="err_message"></span>
                </div>
            </div>

            <div class="card-toolbar">
                <a href="index.php?route=leads/view&id=<?= (int) $lead['id'] ?>" class="btn-secondary">Cancel</a>
                <button type="submit" class="btn-primary" id="leadSubmitBtn">Save Changes</button>
            </div>
        </form>
    </main>
</div>

<script src="assets/js/app.js"></script>
<script src="assets/js/leads.js"></script>
</body>
</html>
