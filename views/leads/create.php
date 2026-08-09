<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>New Lead - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>New Lead</p>
        <?php $activeNav = 'leads'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div class="card-toolbar">
            <h2>New Lead</h2>
            <a href="index.php?route=leads" class="btn-secondary">&larr; Back to Leads</a>
        </div>
        <p class="subtitle">Leads added here go through the same auto-routing engine as leads captured from your public form.</p>

        <div id="formAlert" class="alert" style="display:none;"></div>

        <form id="leadForm" data-mode="create" novalidate>
            <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

            <div class="form-grid">
                <div class="form-group">
                    <label for="first_name">First Name *</label>
                    <input type="text" id="first_name" name="first_name" placeholder="e.g. Sara">
                    <span class="field-error" id="err_first_name"></span>
                </div>

                <div class="form-group">
                    <label for="last_name">Last Name</label>
                    <input type="text" id="last_name" name="last_name" placeholder="e.g. Khan">
                    <span class="field-error" id="err_last_name"></span>
                </div>

                <div class="form-group">
                    <label for="email">Email</label>
                    <input type="text" id="email" name="email" placeholder="e.g. sara@acme.com">
                    <span class="field-error" id="err_email"></span>
                </div>

                <div class="form-group">
                    <label for="phone">Phone</label>
                    <input type="text" id="phone" name="phone" placeholder="e.g. +1 555 123 4567">
                    <span class="field-error" id="err_phone"></span>
                </div>

                <div class="form-group">
                    <label for="company">Company</label>
                    <input type="text" id="company" name="company" placeholder="e.g. Acme Corp">
                    <span class="field-error" id="err_company"></span>
                </div>

                <div class="form-group">
                    <label for="source">Source</label>
                    <select id="source" name="source">
                        <option value="manual">Manual</option>
                        <option value="website">Website</option>
                        <option value="referral">Referral</option>
                        <option value="campaign">Campaign</option>
                        <option value="event">Event</option>
                        <option value="other">Other</option>
                    </select>
                    <span class="field-error" id="err_source"></span>
                </div>

                <div class="form-group full-width">
                    <label for="message">Message / Notes</label>
                    <textarea id="message" name="message" class="form-textarea"></textarea>
                    <span class="field-error" id="err_message"></span>
                </div>
            </div>

            <div class="card-toolbar">
                <a href="index.php?route=leads" class="btn-secondary">Cancel</a>
                <button type="submit" class="btn-primary" id="leadSubmitBtn">Create Lead</button>
            </div>
        </form>
    </main>
</div>

<script src="assets/js/app.js"></script>
<script src="assets/js/leads.js"></script>
</body>
</html>
